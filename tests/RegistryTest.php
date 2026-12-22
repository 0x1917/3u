<?php
/** RegistryTest — the registry upstream plane: tokens, config, reverse lookup. */
final class RegistryTest {
    /** A Registry over a scratch cache with a stub transport. */
    private static function reg(string $dir, callable $fetcher, ?callable $resolveHost = null): Registry {
        $cache = new Changelog(['stateDir' => $dir, 'cacheFile' => $dir . '/cache.json']);
        return new Registry($cache, $fetcher, $resolveHost);
    }

    /**
     * The blob redirect's second hop is checked before it is followed: https
     * only, no userinfo, and every address the host resolves to must be public.
     * The registry names its own object-storage host, so an allowlist cannot
     * hold; what must hold is that a redirected read cannot be aimed at the
     * box, its LAN, or a cleartext endpoint.
     */
    public static function testBlobRedirectOnlyReachesPublicHosts(): void {
        $cases = [
            ['loopback', 'https://127.0.0.1/blob?sig=x', null],
            ['an RFC1918 literal', 'https://10.1.2.3/blob?sig=x', null],
            ['the metadata address', 'https://169.254.169.254/latest/meta-data', null],
            ['a name that resolves private', 'https://cdn.example/blob?sig=x', fn () => ['10.0.0.7']],
            ['a cleartext target', 'http://cdn.example/blob?sig=x', fn () => ['93.184.216.34']],
            ['a target with userinfo', 'https://u:p@cdn.example/blob?sig=x', fn () => ['93.184.216.34']],
        ];
        foreach ($cases as [$what, $loc, $resolve]) {
            $dir = threeu_tmpdir('regredir');
            $seen = [];
            $fetch = function (string $url, array $headers, string $method) use (&$seen, $loc) {
                $seen[] = $url;
                if (str_contains($url, 'auth.docker.io/token')) return self::ok(['token' => 'tok']);
                if (str_contains($url, '/manifests/')) return self::ok(['config' => ['digest' => 'sha256:cfg']]);
                if (str_contains($url, '/blobs/')) {
                    return ['body' => '', 'code' => 307, 'headers' => ['location' => $loc]];
                }
                return self::ok(['created' => '2026-11-01T00:00:00Z',
                    'config' => ['Labels' => ['org.opencontainers.image.version' => '9.9.9']]]);
            };
            $up = self::reg($dir, $fetch, $resolve)->upstreamFor('acme/app:latest', 'sha256:idx');
            T::eq(null, $up === null ? null : ($up['version'] ?? null),
                "{$what}: no label is read through a refused redirect");
            T::ok(!in_array($loc, $seen, true),
                "{$what}: the refused target is never fetched");
            threeu_rrmdir($dir);
        }
    }

    private static function ok(array $doc, array $headers = []): array {
        return ['body' => json_encode($doc), 'code' => 200, 'headers' => $headers];
    }

    /**
     * The registry's own budget headers stop the run before the wall: a
     * remaining count at or below the floor ends registry traffic, one log
     * line says so, and no further request leaves the server.
     */
    public static function testALowBudgetStopsTheRunAndSaysSo(): void {
        $dir = threeu_tmpdir('regbudget');
        $seen = [];
        $fetch = function (string $url, array $headers, string $method) use (&$seen) {
            $seen[] = $url;
            if (str_contains($url, 'auth.docker.io/token')) return self::ok(['token' => 'tok']);
            /* the registry's own headroom, low enough to be a wall soon */
            return self::ok(['config' => ['digest' => 'sha256:cfg']],
                ['ratelimit-limit' => '100', 'ratelimit-remaining' => '12']);
        };
        $reg = self::reg($dir, $fetch);
        ob_start();
        $reg->upstreamFor('acme/app:latest', 'sha256:idx');
        $out = (string)ob_get_clean();
        $after = count($seen);
        T::ok($after > 0, 'the first read happened');
        T::ok(str_contains($out, 'requests left') && str_contains($out, 'registry-1.docker.io'),
            'the stop is logged, naming the host that reported the budget');

        $second = $reg->upstreamFor('acme/second:latest', 'sha256:idx2');
        T::eq(['version' => null, 'created' => null, 'revision' => null, 'label' => null], $second,
            'a read after the floor is answered with nothing');
        T::eq($after, count($seen), 'and no request left the server for it');

        /* a 429 stops the run the same way, and is logged once */
        $dir2 = threeu_tmpdir('reg429');
        $calls = 0;
        $fetch429 = function (string $url) use (&$calls) {
            $calls++;
            if (str_contains($url, 'auth.docker.io/token')) return self::ok(['token' => 'tok']);
            return ['body' => '', 'code' => 429, 'headers' => []];
        };
        $reg2 = self::reg($dir2, $fetch429);
        ob_start();
        $reg2->upstreamFor('acme/app:latest', 'sha256:idx');
        $out2 = (string)ob_get_clean();
        T::ok(str_contains($out2, 'rate limited (HTTP 429)'),
            'a 429 is logged with the host that refused it');
        threeu_rrmdir($dir);
        threeu_rrmdir($dir2);
    }

    /**
     * After the stop, a lookup for another repository caches no error (the
     * next run asks again) and flags that repository's rows as rate limited,
     * so they wear the warning pill instead of silently keeping old values.
     */
    public static function testLookupsAfterTheStopAreFlaggedNotCached(): void {
        $dir = threeu_tmpdir('regbudget-flag');
        $fetch = function (string $url) {
            if (str_contains($url, 'auth.docker.io/token')) return self::ok(['token' => 'tok']);
            return self::ok(['config' => ['digest' => 'sha256:cfg']],
                ['ratelimit-limit' => '100', 'ratelimit-remaining' => '12']);
        };
        $reg = self::reg($dir, $fetch);
        ob_start();
        $reg->upstreamFor('acme/app:latest', 'sha256:idx');
        ob_end_clean();
        $reg->upstreamFor('acme/second:latest', 'sha256:idx2');
        T::eq(null, $reg->manifestDigest('acme/third:latest'), 'a digest read after the stop has no answer');
        $cache = json_decode((string)@file_get_contents($dir . '/cache.json'), true) ?: [];
        $later = array_filter(array_keys($cache),
            fn ($k) => str_contains($k, 'acme/second') || str_contains($k, 'acme/third'));
        T::eq([], array_values($later), 'nothing is cached for repositories looked up after the stop');
        T::ok($reg->repoRateLimited('acme/second:latest'), 'the config lookup flags its repository');
        T::ok($reg->repoRateLimited('acme/third:latest'), 'and so does the digest lookup');
        threeu_rrmdir($dir);
    }

    /** Docker Hub writes the budget as `count;w=window` (`12;w=21600`): the
     *  count before the window still stops the run at the floor. */
    public static function testDockerHubBudgetFormStopsTheRun(): void {
        $dir = threeu_tmpdir('reghubbudget');
        $seen = 0;
        $fetch = function (string $url) use (&$seen) {
            $seen++;
            if (str_contains($url, 'auth.docker.io/token')) return self::ok(['token' => 'tok']);
            return self::ok(['config' => ['digest' => 'sha256:cfg']],
                ['ratelimit-limit' => '100;w=21600', 'ratelimit-remaining' => '12;w=21600']);
        };
        $reg = self::reg($dir, $fetch);
        ob_start();
        $reg->upstreamFor('acme/app:latest', 'sha256:idx');
        $out = (string)ob_get_clean();
        T::ok(str_contains($out, 'reports 12 requests left'), 'the windowed form is read as its count');
        $after = $seen;
        $reg->upstreamFor('acme/second:latest', 'sha256:idx2');
        T::eq($after, $seen, 'and no request leaves the server after the floor');
        threeu_rrmdir($dir);
    }

    /** The next tag-list page carries the registry token, so a Link header
     *  that points off the registry is not followed. */
    public static function testANextPageOffTheRegistryIsRefused(): void {
        $next = new ReflectionMethod(Registry::class, 'nextPageUrl');
        T::eq('https://ghcr.io/v2/acme/app/tags/list?last=b',
            $next->invoke(null, '</v2/acme/app/tags/list?last=b>; rel="next"', 'https://ghcr.io'),
            'a relative next page resolves against the registry');
        T::eq('https://ghcr.io/v2/acme/app/tags/list?last=c',
            $next->invoke(null, '<https://ghcr.io/v2/acme/app/tags/list?last=c>; rel="next"', 'https://ghcr.io'),
            'an absolute next page on the registry is followed');
        T::eq(null, $next->invoke(null, '<https://evil.example/collect>; rel="next"', 'https://ghcr.io'),
            'a next page on another host is refused');
        T::eq(null, $next->invoke(null, '<https://ghcr.io.evil.example/x>; rel="next"', 'https://ghcr.io'),
            'a host that only starts with the registry name is refused');
    }

    /**
     * One release under several spellings on one digest. By default the
     * shortest names it; the precise pass (both cells of an update would read
     * the same number) names the build with the shortest numbered spelling:
     * `0.13.0-r2 -> 0.13.0-r4`, never `-> 0.13.0` and never the `-nginx` twin
     * baikal publishes for every tag (ghcr.io/aalmenar/baikal).
     */
    public static function testPreciseModeNamesTheBuildSuffix(): void {
        $pick = new ReflectionMethod(Registry::class, 'tagForDigest');
        $on = fn (array $tags) => array_fill_keys($tags, 'sha256:d') + ['9.9.9' => 'sha256:other'];
        $cases = [
            // tags on the digest                         default        precise
            [['0.13.0', '0.13.0-r2'],                      '0.13.0',      '0.13.0-r2'],
            [['0.13.0', '0.13.0-nginx', '0.13.0-r4', '0.13.0-r4-nginx', 'latest', 'nginx'],
                                                           '0.13.0',      '0.13.0-r4'],
            [['0.13.0-r2', '0.13.0-r2-nginx'],             '0.13.0-r2',   '0.13.0-r2'],
            [['1.2.3', '1.2.3-alpine'],                    '1.2.3',       '1.2.3'],
            [['6.4.4.10685', '6.4.4.10685-ls325'],         '6.4.4.10685', '6.4.4.10685-ls325'],
            [['4.0.20.3014-ls2', 'version-4.0.20.3014'],   '4.0.20.3014-ls2', '4.0.20.3014-ls2'],
            [['1.4.3', 'v1.4.3'],                          '1.4.3',       '1.4.3'],
            [['1.2.3', '1.2.3-rc1'],                       '1.2.3',       '1.2.3'],
            [['0.60.471.0'],                               '0.60.471.0',  '0.60.471.0'],
        ];
        foreach ($cases as [$tags, $default, $precise]) {
            $list = implode(', ', $tags);
            T::eq($default, $pick->invoke(null, $on($tags), 'sha256:d', false), "default over {$list}");
            T::eq($precise, $pick->invoke(null, $on($tags), 'sha256:d', true), "precise over {$list}");
        }
    }

    /**
     * The Hub walk stops on the page that carries the digest: 200 requests for
     * a 19,475-tag repo become one, and the partial read is kept on the short
     * window TTL so the next lookup starts warmer.
     */
    public static function testTheHubWalkStopsOnTheMatch(): void {
        $dir = threeu_tmpdir('regearly');
        $pages = 0;
        $fetch = function (string $url, array $headers, string $method) use (&$pages) {
            if (!str_contains($url, 'hub.docker.com')) return false;
            $pages++;
            return self::ok([
                'results' => [
                    ['name' => '6.4.4.10685', 'digest' => 'sha256:wanted'],
                    ['name' => '6.4.3.10000', 'digest' => 'sha256:other'],
                ],
                'next' => 'https://hub.docker.com/v2/repositories/acme/app/tags?page=2&page_size=100',
            ]);
        };
        $reg = self::reg($dir, $fetch);
        T::eq('6.4.4.10685', $reg->versionForDigest('acme/app:latest', 'sha256:wanted'),
            'the version tag that shares the digest');
        T::eq(1, $pages, 'one page read, not the twenty-page cap');

        $cache = threeu_json_read($dir . '/cache.json') ?? [];
        $entry = $cache['regmap:docker.io/acme/app'] ?? null;
        T::ok(is_array($entry), 'the partial read is stored');
        T::eq(168, $entry['ttlHours'] ?? null,
            'for a week: a lookup that misses re-reads the map, so a prefix cannot hide a newer tag');

        /* a digest the walk does not meet still reads every page (up to the cap) */
        $dir2 = threeu_tmpdir('regearly2');
        $pages2 = 0;
        $fetch2 = function (string $url) use (&$pages2) {
            if (!str_contains($url, 'hub.docker.com')) return false;
            $pages2++;
            return self::ok(['results' => [['name' => '6.4.4.10685', 'digest' => 'sha256:other']], 'next' => null]);
        };
        $reg2 = self::reg($dir2, $fetch2);
        T::eq(null, $reg2->versionForDigest('acme/app:latest', 'sha256:absent'),
            'an absent digest names no tag');
        T::eq(1, $pages2, 'the walk ends when the list ends');
        threeu_rrmdir($dir);
        threeu_rrmdir($dir2);
    }

    /** The Hub walk stops at the same page cap as every registry: the newest 500 tags. */
    public static function testTheHubWalkStopsAtThePageCap(): void {
        $dir = threeu_tmpdir('regcaphub');
        $pages = 0;
        $fetch = function (string $url) use (&$pages) {
            if (!str_contains($url, 'hub.docker.com')) return false;
            $pages++;
            return self::ok(['results' => [['name' => "1.0.$pages", 'digest' => "sha256:d$pages"]],
                             'next' => 'https://hub.docker.com/v2/repositories/acme/app/tags?page=' . ($pages + 1)]);
        };
        self::reg($dir, $fetch)->versionForDigest('acme/app:latest', 'sha256:absent');
        T::eq(5, $pages, 'the Hub walk reads 5 pages, not the whole list');
        threeu_rrmdir($dir);
    }

    /**
     * Cache-only mode: the post-update reconcile names a version from the
     * stored map and never waits on a registry that has nothing cached.
     */
    public static function testCacheOnlyModeNeverFetches(): void {
        $dir = threeu_tmpdir('regcacheonly');
        $calls = 0;
        $fetch = function () use (&$calls) { $calls++; return false; };
        $reg = self::reg($dir, $fetch);
        $reg->cacheOnly(true);
        T::eq(null, $reg->versionForDigest('acme/app:latest', 'sha256:wanted'),
            'a cold cache answers nothing');
        T::eq(0, $calls, 'and no request was made');
        $cache = new Changelog(['stateDir' => $dir, 'cacheFile' => $dir . '/cache.json']);
        $cache->cachePut('regmap:docker.io/acme/app', ['fetchedAt' => threeu_now_iso(),
            'ttlHours' => 168, 'map' => ['6.4.4.10685' => 'sha256:wanted']]);
        $reg2 = self::reg($dir, $fetch);
        $reg2->cacheOnly(true);
        T::eq('6.4.4.10685', $reg2->versionForDigest('acme/app:latest', 'sha256:wanted'),
            'a stored map still names the tag');
        T::eq(0, $calls, 'still without a request');
        threeu_rrmdir($dir);
    }

    public static function testTokenFlowAndConfig(): void {
        $dir = threeu_tmpdir('reg');
        $seen = [];
        $fetch = function (string $url, array $headers, string $method) use (&$seen) {
            $seen[] = [$url, $headers];
            if (str_contains($url, 'auth.docker.io/token'))
                return self::ok(['token' => 'tok']);
            if (str_contains($url, '/v2/acme/app/manifests/sha256:idx'))
                /* an index: the amd64 child carries the config */
                return self::ok(['manifests' => [
                    ['digest' => 'sha256:att', 'platform' => ['os' => 'unknown', 'architecture' => 'unknown']],
                    ['digest' => 'sha256:m1', 'platform' => ['os' => 'linux', 'architecture' => 'amd64']],
                ]]);
            if (str_contains($url, '/v2/acme/app/manifests/sha256:m1'))
                return self::ok(['config' => ['digest' => 'sha256:cfg']]);
            if (str_contains($url, '/v2/acme/app/blobs/sha256:cfg'))
                return self::ok(['created' => '2026-10-30T12:00:00Z',
                    'config' => ['Labels' => ['org.opencontainers.image.version' => 'v1.4.3']]]);
            return false;
        };
        $reg = self::reg($dir, $fetch);
        $up = $reg->upstreamFor('acme/app:latest', 'sha256:idx');
        T::eq('v1.4.3', $up['version'], 'a rolling tag reads the remote config version label');
        T::eq('2026-10-30T12:00:00Z', $up['created'], 'the remote build date comes with it');
        /* the manifest and blob calls carried the bearer token */
        $auth = array_filter($seen, fn ($c) => str_contains($c[0], '/manifests/'));
        T::ok($auth !== [], 'a manifest call happened');
        T::ok(str_contains(implode('|', reset($auth)[1]), 'Bearer tok'),
            'the manifest call carried the pull token');
        /* second read of the same digest: the cache answers, no fetch */
        $n = count($seen);
        $reg->upstreamFor('acme/app:latest', 'sha256:idx');
        T::eq($n, count($seen), 'a repeated digest is a cache hit — no refetch');
        threeu_rrmdir($dir);
    }

    public static function testPinnedTagIsItsOwnUpstream(): void {
        $dir = threeu_tmpdir('reg2');
        /* the kvrocks shape: tag 2.17.0, remote label v2.17.0-rc2 — the tag
           outranks the label, so the two cells can never disagree in spelling */
        $fetch = function (string $url, array $headers, string $method) {
            if (str_contains($url, 'auth.docker.io/token')) return self::ok(['token' => 't']);
            if (str_contains($url, '/manifests/'))
                return self::ok(['config' => ['digest' => 'sha256:c1']]);
            if (str_contains($url, '/blobs/'))
                return self::ok(['created' => '2026-09-20T00:00:00Z',
                    'config' => ['Labels' => ['org.opencontainers.image.version' => 'v2.17.0-rc2']]]);
            return false;
        };
        $up = self::reg($dir, $fetch)->upstreamFor('apache/kvrocks:2.17.0', 'sha256:d1');
        T::eq('2.17.0', $up['version'], 'a version-shaped tag is the row\'s own upstream identity');
        T::eq('2026-09-20T00:00:00Z', $up['created'], 'the build date still comes from the remote config');
        threeu_rrmdir($dir);
    }

    public static function testFourFieldTagIsItsOwnUpstream(): void {
        $dir = threeu_tmpdir('reg4');
        /* the gbrain shape: tag 0.60.471.0 — four numeric fields. parse()
           refuses it (not X.Y.Z), so it used to leave BOTH cells blank; the
           display-shape test still says what it is. */
        $fetch = fn (string $url, array $headers, string $method) => false;
        $up = self::reg($dir, $fetch)->upstreamFor('library/gbrain:0.60.471.0', 'sha256:gg');
        T::eq('0.60.471.0', $up['version'],
            'a four-field tag is the row\'s upstream identity even when parse() cannot classify it');
        threeu_rrmdir($dir);
    }

    /**
     * A release-line tag (`:17`) is no version: the row is named by the exact
     * release sharing its digest, which also finds the right release notes.
     */
    public static function testALineTagIsNamedByTheReleaseSharingItsDigest(): void {
        $dir = threeu_tmpdir('regline');
        $fetch = function (string $url) {
            if (str_contains($url, 'hub.docker.com/v2/repositories/acme/app/tags'))
                return self::ok(['results' => [
                    ['name' => '17', 'digest' => 'sha256:new'],
                    ['name' => '17.0', 'digest' => 'sha256:new'],
                    ['name' => '17.0.2', 'digest' => 'sha256:new'],
                    ['name' => '17.0.1', 'digest' => 'sha256:old'],
                ]]);
            if (str_contains($url, 'auth.docker.io/token')) return self::ok(['token' => 'tok']);
            return false;
        };
        $reg = self::reg($dir, $fetch);
        $local = ['version' => null, 'created' => null, 'title' => null, 'refName' => null, 'revision' => null];
        T::eq('17.0.2', $reg->upstreamFor('acme/app:17', 'sha256:new', false, $local)['version'],
            'the upstream cell names 17.0.2, not the line 17');
        T::eq('17.0.1', $reg->versionForDigest('acme/app:17', 'sha256:old'),
            'and an older build on the same line keeps its own release');
        T::eq('17.0.2', $reg->upstreamFor('acme/app:17.0.2', 'sha256:new', false, $local)['version'],
            'an exact tag still names itself');
        threeu_rrmdir($dir);
    }

    public static function testVersionForDigestFillsTheCurrentCell(): void {
        $dir = threeu_tmpdir('regcur');
        /* A latest pull with no label — the registry's tag list
           says which version the LOCAL digest is (gitea shape: local == a
           version tag's digest, behind latest). */
        $fetch = function (string $url, array $headers, string $method) {
            if (str_contains($url, 'hub.docker.com/v2/repositories/gitea/gitea/tags'))
                return self::ok(['results' => [
                    ['name' => 'latest', 'digest' => 'sha256:bb'],
                    ['name' => '28.2', 'digest' => 'sha256:aa'],
                    ['name' => '28.1', 'digest' => 'sha256:zz'],
                    ['name' => 'nightly', 'digest' => 'sha256:aa'],
                ]]);
            return false;
        };
        $reg = self::reg($dir, $fetch);
        T::eq('28.2', $reg->versionForDigest('gitea/gitea:latest', 'sha256:aa'),
            'the local digest reverse lookup names the version the row currently runs');
        T::eq(null, $reg->versionForDigest('gitea/gitea:latest', 'sha256:nope'),
            'no matching tag → no invented version');
        T::eq(null, $reg->versionForDigest('gitea/gitea:latest', ''),
            'an empty digest is never looked up');
        threeu_rrmdir($dir);
    }

    public static function testManifestDigestHeadsTheTagOnce(): void {
        $dir = threeu_tmpdir('regmd');
        $heads = 0;
        $authSeen = null;
        $fetch = function (string $url, array $headers, string $method) use (&$heads, &$authSeen) {
            if (str_contains($url, 'ghcr.io/token')) return self::ok(['token' => 't']);
            if ($method === 'HEAD' && str_contains($url, '/manifests/latest')) {
                $heads++;
                $authSeen = $headers;
                return ['body' => '', 'code' => 200, 'headers' => ['docker-content-digest' => 'sha256:abc123']];
            }
            return ['body' => '', 'code' => 404, 'headers' => []];
        };
        $reg = self::reg($dir, $fetch);
        T::eq('sha256:abc123', $reg->manifestDigest('ghcr.io/acme/app:latest'),
            'the tag digest is read from the manifest HEAD');
        T::eq('sha256:abc123', $reg->manifestDigest('ghcr.io/acme/app:latest'),
            'the cached answer repeats');
        T::eq(1, $heads, 'one HEAD per run, the second call reuses it');
        self::reg($dir, $fetch)->manifestDigest('ghcr.io/acme/app:latest');
        T::eq(2, $heads, 'the next run reads the tag again: a stored digest would hide a new build');
        T::ok(in_array('Authorization: Bearer t', $authSeen ?? [], true),
            'the HEAD carries the pull token as a Bearer credential');
        threeu_rrmdir($dir);
    }

    public static function testManifestDigestNullOnUnservedHostAndFailure(): void {
        $dir = threeu_tmpdir('regmd2');
        $reg = self::reg($dir, fn () => ['body' => '', 'code' => 404, 'headers' => []]);
        T::eq(null, $reg->manifestDigest('localhost.local/app:latest'),
            'an unserved host has no digest');
        T::eq(null, self::reg($dir, fn () => false)->manifestDigest('ghcr.io/acme/app:latest'),
            'a transport failure is null, not a digest');
        threeu_rrmdir($dir);
    }

    public static function testTheHubWalkStopsBeforeAPageThatWouldFail(): void {
        $dir = threeu_tmpdir('reg5');
        /* the grafana shape: the digest match sits on page 1, and Hub answers
           403 on a deep page. The walk now stops ON the match, so the failing
           page is never requested and the partial read is kept. */
        $pages = 0;
        $fetch = function (string $url, array $headers, string $method) use (&$pages) {
            if (str_contains($url, 'hub.docker.com/v2/repositories/grafana/grafana/tags?page_size=100')) {
                $pages++;
                return self::ok(['results' => [
                    ['name' => 'latest', 'digest' => 'sha256:aa'],
                    ['name' => '13.3.0', 'digest' => 'sha256:aa'],
                    ['name' => '13.2', 'digest' => 'sha256:zz'],
                ], 'next' => 'https://hub.docker.com/v2/repositories/grafana/grafana/tags?page=2&page_size=100']);
            }
            if (str_contains($url, 'hub.docker.com/v2/repositories/grafana/grafana/tags?page=')) {
                $pages++;
                return ['body' => '', 'code' => 403, 'headers' => []];
            }
            return false;
        };
        $reg = self::reg($dir, $fetch);
        T::eq('13.3.0', $reg->versionForDigest('grafana/grafana:latest', 'sha256:aa'),
            'a page-1 match answers');
        T::eq(1, $pages, 'and the page that would have answered 403 is never read');
        $entry = self::cached($dir, 'regmap:docker.io/grafana/grafana');
        T::ok(is_array($entry), 'the partial read is stored');
        T::eq('13.3.0', self::reg($dir, $fetch)->versionForDigest('grafana/grafana:latest', 'sha256:aa'),
            'a later lookup answers from its own partial read, never an error');
        T::eq(1, $pages, 'and the stored partial read means no second walk');
        threeu_rrmdir($dir);
    }

    /**
     * The podfetch shape: ONE build published under both `latest` and `v5.2.3`
     * gives two different index digests, so no tag shares the running image's
     * digest and the reverse lookup cannot name it. The Current cell then read
     * `latest:722bb2` while its upstream cell said `v5.2.3`. The build time is
     * the evidence both cells share: the newest release tag is accepted only
     * when its config `created` matches the local image's exactly.
     */
    public static function testCurrentFallsBackToTheSameBuildTag(): void {
        $dir = threeu_tmpdir('regbuild');
        $created = '2026-11-04T21:11:38.773385632Z';
        $calls = [];
        $fetch = function (string $url, array $headers, string $method) use ($created, &$calls) {
            $calls[] = $url;
            if (str_contains($url, 'auth.docker.io/token')) return self::ok(['token' => 't']);
            if (str_contains($url, 'hub.docker.com/v2/repositories/samuel19982/podfetch/tags'))
                return self::ok(['results' => [
                    ['name' => 'latest',      'digest' => 'sha256:local'],
                    ['name' => 'v5.2.3',      'digest' => 'sha256:ver'],
                    ['name' => 'v5.2.2',      'digest' => 'sha256:old'],
                ], 'next' => null]);
            // by the digest the tag map holds, never by the tag name
            if (str_contains($url, '/v2/samuel19982/podfetch/manifests/sha256:ver'))
                return self::ok(['config' => ['digest' => 'sha256:cfg523']]);
            if (str_contains($url, '/v2/samuel19982/podfetch/blobs/sha256:cfg523'))
                return self::ok(['created' => $created, 'config' => ['Labels' => []]]);
            return false;
        };
        $reg = self::reg($dir, $fetch);
        T::eq(null, $reg->versionForDigest('samuel19982/podfetch:latest', 'sha256:local'),
            'no tag shares the running digest, so the reverse lookup cannot name it');
        T::eq('v5.2.3', $reg->versionForBuild('samuel19982/podfetch:latest', $created),
            'the build time names the release tag published from that same build');
        $before = count($calls);
        T::eq(null, $reg->versionForBuild('samuel19982/podfetch:latest', '2026-01-01T00:00:00Z'),
            'a different build time names nothing: the match must be exact');
        T::eq(0, count(preg_grep('#/manifests/|/blobs/#', array_slice($calls, $before))),
            'the second look reuses the config cached under the digest');
        T::eq(null, $reg->versionForBuild('samuel19982/podfetch:latest', null),
            'no local build time, no claim');
        threeu_rrmdir($dir);
    }

    public static function testDigestReverseLookupHub(): void {
        $dir = threeu_tmpdir('reg3');
        /* opengym shape: latest and v1.4.3 share one digest; the label is
           absent, so the reverse lookup names what latest currently IS */
        $fetch = function (string $url, array $headers, string $method) {
            if (str_contains($url, 'auth.docker.io/token')) return self::ok(['token' => 't']);
            if (str_contains($url, '/v2/acme/gym/manifests/'))
                return self::ok(['config' => ['digest' => 'sha256:c2']]);
            if (str_contains($url, '/v2/acme/gym/blobs/'))
                return self::ok(['created' => '2026-11-01T01:26:55Z', 'config' => ['Labels' => []]]);
            if (str_contains($url, 'hub.docker.com/v2/repositories/acme/gym/tags'))
                return self::ok(['results' => [
                    ['name' => 'latest', 'digest' => 'sha256:d9'],
                    ['name' => 'buildcache', 'digest' => 'sha256:xx'],
                    ['name' => 'v1.4.3', 'digest' => 'sha256:d9'],
                    ['name' => '1.4.3', 'digest' => 'sha256:d9'],
                    ['name' => 'v1.4.2', 'digest' => 'sha256:old'],
                ], 'next' => null]);
            return false;
        };
        $up = self::reg($dir, $fetch)->upstreamFor('acme/gym:latest', 'sha256:d9');
        T::ok(in_array($up['version'], ['v1.4.3', '1.4.3'], true),
            'the reverse lookup recovers the version tag that shares the digest');
        T::ok($up['version'] !== 'v1.4.2', 'a tag on another digest never answers');
        T::ok($up['version'] !== 'buildcache', 'a non-version tag never answers');
        threeu_rrmdir($dir);
    }

    public static function testReverseLookupRegistryHeads(): void {
        $dir = threeu_tmpdir('reg4');
        $fetch = function (string $url, array $headers, string $method) {
            if (str_contains($url, 'ghcr.io/token')) return self::ok(['token' => 't']);
            if (str_contains($url, '/manifests/sha256:d5'))
                return self::ok(['config' => ['digest' => 'sha256:c3']]);
            if (str_contains($url, '/blobs/'))
                return self::ok(['created' => '2026-10-01T00:00:00Z', 'config' => ['Labels' => []]]);
            if (str_contains($url, '/tags/list'))
                return self::ok(['tags' => ['latest', 'v1.1.0', 'v1.2.0']]);
            if ($method === 'HEAD' && str_contains($url, '/manifests/v1.1.0'))
                return ['body' => '', 'code' => 200, 'headers' => ['docker-content-digest' => 'sha256:d5']];
            if ($method === 'HEAD' && str_contains($url, '/manifests/v1.2.0'))
                return ['body' => '', 'code' => 200, 'headers' => ['docker-content-digest' => 'sha256:other']];
            return ['body' => '', 'code' => 404, 'headers' => []];
        };
        $up = self::reg($dir, $fetch)->upstreamFor('ghcr.io/acme/app:latest', 'sha256:d5');
        T::eq('v1.1.0', $up['version'], 'non-Hub registry: the HEAD digest match names the version tag');
        threeu_rrmdir($dir);
    }

    public static function testAFreshButStaleMapIsRefreshedOnMiss(): void {
        $dir = threeu_tmpdir('reg-stale');
        $oldDigest = 'sha256:' . str_repeat('a', 64);
        $newDigest = 'sha256:' . str_repeat('b', 64);
        /* A FRESH cache entry (1 h old, 168 h TTL) whose map predates the
           rolling tag's latest move: it names v1.0.0 at the OLD digest while
           `latest` now points at v1.1.0. The reverse lookup must refresh once
           and resolve the moved digest — not answer with the old map or a
           digest token. */
        file_put_contents($dir . '/cache.json', json_encode([
            'regmap:docker.io/acme/app' => [
                'fetchedAt' => gmdate('c', time() - 3600), 'ttlHours' => 168,
                'map' => ['v1.0.0' => $oldDigest, 'latest' => $oldDigest],
            ],
        ]));
        $walks = 0;
        $fetch = function (string $url, array $headers, string $method) use (&$walks, $oldDigest, $newDigest) {
            if (str_contains($url, 'hub.docker.com/v2/repositories/acme/app/tags')) {
                $walks++;
                return self::ok(['results' => [
                    ['name' => 'latest', 'digest' => $newDigest],
                    ['name' => 'v1.1.0', 'digest' => $newDigest],
                    ['name' => 'v1.0.0', 'digest' => $oldDigest],
                ], 'next' => null]);
            }
            return false;
        };
        T::eq('v1.1.0', self::reg($dir, $fetch)->versionForDigest('acme/app:latest', $newDigest),
            'a fresh-but-stale map is refreshed once and the moved digest resolves');
        T::eq(1, $walks, 'one forced walk, not two');
        threeu_rrmdir($dir);
    }

    public static function testARateLimitedConfigMarksTheRepo(): void {
        $dir = threeu_tmpdir('regrl');
        $fetch = function (string $url, array $headers, string $method) {
            if (str_contains($url, 'ghcr.io/token')) return self::ok(['token' => 't']);
            if (str_contains($url, '/manifests/')) return ['body' => '', 'code' => 429, 'headers' => []];
            return false;
        };
        $reg = self::reg($dir, $fetch);
        T::eq(null, $reg->configFor('ghcr.io', 'https://ghcr.io', 'acme/app', 'sha256:abc'),
            'a 429 config read yields no version');
        T::ok($reg->repoRateLimited('ghcr.io/acme/app:latest'),
            'the repo is marked rate-limited after a 429 config read');
        T::ok(!$reg->repoRateLimited('ghcr.io/other/app:latest'),
            'an unrelated repo is not marked');
        threeu_rrmdir($dir);
    }

    public static function testDegradation(): void {
        $dir = threeu_tmpdir('reg5');
        $calls = 0;
        $fetch = function (string $url, array $headers, string $method) use (&$calls) {
            $calls++;
            if (str_contains($url, '/token')) return ['body' => '{}', 'code' => 429, 'headers' => []];
            return false;
        };
        $up = self::reg($dir, $fetch)->upstreamFor('acme/app:latest', 'sha256:z9');
        T::eq(null, $up['version'], 'a rate-limited registry yields no version, never an error');
        T::eq(null, $up['created'], 'and no date either');
        /* an unknown registry host is never even called */
        $up2 = self::reg($dir, $fetch)->upstreamFor('lscr.io/linuxserver/plex:latest', 'sha256:z8');
        T::eq(null, $up2['version'], 'an unserved registry host degrades silently');
        /* the error entry blocks an immediate refetch */
        $n = $calls;
        self::reg($dir, $fetch)->upstreamFor('acme/app:latest', 'sha256:z9');
        T::eq($n, $calls, 'a rate-limit error entry holds for its TTL');
        threeu_rrmdir($dir);
    }

    public static function testReverseCap(): void {
        $dir = threeu_tmpdir('reg6');
        $heads = 0;
        /* firecrawl's shape: a repo past the scan cap with no version label.
           The reverse lookup cannot fan out over every tag, so it reads only
           the NEWEST candidates — the tag naming a rolling build is among the
           highest versions. */
        $fetch = function (string $url, array $headers, string $method) use (&$heads) {
            if (str_contains($url, 'ghcr.io/token')) return self::ok(['token' => 't']);
            if (str_contains($url, '/manifests/sha256:d7'))
                return self::ok(['config' => ['digest' => 'sha256:c4']]);
            if (str_contains($url, '/blobs/'))
                return self::ok(['created' => '2026-10-01T00:00:00Z', 'config' => ['Labels' => []]]);
            if (str_contains($url, '/tags/list')) {
                $tags = ['latest'];
                for ($i = 0; $i < 150; $i++) $tags[] = 'v1.' . $i;
                return self::ok(['tags' => $tags]);
            }
            if ($method === 'HEAD') {
                $heads++;
                $dg = str_contains($url, '/manifests/v1.149') ? 'sha256:d7' : 'sha256:other';
                return ['body' => '', 'code' => 200, 'headers' => ['docker-content-digest' => $dg]];
            }
            return false;
        };
        $up = self::reg($dir, $fetch)->upstreamFor('ghcr.io/acme/busy:latest', 'sha256:d7');
        T::eq('v1.149', $up['version'], 'a repo past the cap answers from a bounded newest-K scan');
        T::eq(100, $heads, 'only the newest 100 candidates are HEADed, never the whole list');
        T::eq('2026-10-01T00:00:00Z', $up['created'], 'the config answer still lands');
        T::eq(168, self::cached($dir, 'regmap:ghcr.io/acme/busy')['ttlHours'] ?? null,
            'a bounded window stores for the full 168 h');
        threeu_rrmdir($dir);
    }

    public static function testAPastCapRepoWithALabelNeverPaysTheWindowScan(): void {
        $dir = threeu_tmpdir('reg6b');
        $heads = 0;
        /* the LinuxServer class: past the cap, but the image carries a real
           version label — the label is the answer, and the bounded scan would
           be a request storm for nothing. */
        $fetch = function (string $url, array $headers, string $method) use (&$heads) {
            if (str_contains($url, 'ghcr.io/token')) return self::ok(['token' => 't']);
            if (str_contains($url, '/manifests/sha256:d7'))
                return self::ok(['config' => ['digest' => 'sha256:c4']]);
            if (str_contains($url, '/blobs/'))
                return self::ok(['created' => '2026-10-01T00:00:00Z',
                    'config' => ['Labels' => ['org.opencontainers.image.version' => 'v6.3.1-ls299']]]);
            if (str_contains($url, '/tags/list')) {
                $tags = ['latest'];
                for ($i = 0; $i < 150; $i++) $tags[] = 'v1.' . $i;
                return self::ok(['tags' => $tags]);
            }
            if ($method === 'HEAD') { $heads++; }
            return false;
        };
        $up = self::reg($dir, $fetch)->upstreamFor('ghcr.io/acme/busy:latest', 'sha256:d7');
        T::eq('v6.3.1-ls299', $up['version'],
            'a past-cap repo with a label answers from the label, not a scan');
        T::eq(0, $heads, 'the bounded scan is never paid for when the label answers');
        threeu_rrmdir($dir);
    }

    public static function testATransientConfigFailureDoesNotStormTheWindowScan(): void {
        $dir = threeu_tmpdir('reg6c');
        $heads = 0;
        /* the config read for the remote digest is throttled: the row is
           already degraded, and the bounded scan would be a storm on a
           throttled registry. The lookup must not fire a single HEAD. */
        $fetch = function (string $url, array $headers, string $method) use (&$heads) {
            if (str_contains($url, 'ghcr.io/token')) return self::ok(['token' => 't']);
            if (str_contains($url, '/manifests/sha256:d7'))
                return ['body' => '', 'code' => 429, 'headers' => []];
            if (str_contains($url, '/tags/list')) {
                $tags = ['latest'];
                for ($i = 0; $i < 150; $i++) $tags[] = 'v1.' . $i;
                return self::ok(['tags' => $tags]);
            }
            if ($method === 'HEAD') { $heads++; }
            return false;
        };
        $up = self::reg($dir, $fetch)->upstreamFor('ghcr.io/acme/busy:latest', 'sha256:d7');
        T::eq(null, $up['version'], 'a failed config read yields no version');
        T::eq(0, $heads, 'the window scan is never paid when the config could not be read');
        threeu_rrmdir($dir);
    }

    public static function testALabeledRepoPastTheCapStopsThePageWalkEarly(): void {
        $dir = threeu_tmpdir('reg6d');
        $lists = 0;
        $heads = 0;
        $page = 0;
        /* a LinuxServer-shaped repo: every page carries a Link, and the
           release-shaped names accumulate past the cap within two pages. A
           labeled repo must stop there, not read the remaining 38 pages. */
        $fetch = function (string $url, array $headers, string $method) use (&$lists, &$heads, &$page) {
            if (str_contains($url, 'ghcr.io/token')) return self::ok(['token' => 't']);
            if (str_contains($url, '/manifests/sha256:d7'))
                return self::ok(['config' => ['digest' => 'sha256:c4']]);
            if (str_contains($url, '/blobs/'))
                return self::ok(['created' => '2026-10-01T00:00:00Z',
                    'config' => ['Labels' => ['org.opencontainers.image.version' => 'v6.3.1-ls299']]]);
            if (str_contains($url, '/tags/list')) {
                $lists++;
                $page++;
                $tags = [];
                for ($i = 0; $i < 60; $i++) $tags[] = 'v1.' . (($page - 1) * 60 + $i);
                return self::ok(['tags' => $tags],
                    ['link' => '</v2/acme/app/tags/list?last=x&n=100>; rel="next"']);
            }
            if ($method === 'HEAD') { $heads++; }
            return false;
        };
        $up = self::reg($dir, $fetch)->upstreamFor('ghcr.io/acme/busy:latest', 'sha256:d7');
        T::eq('v6.3.1-ls299', $up['version'], 'the label answers for a past-cap labeled repo');
        T::eq(2, $lists, 'the page walk stops once the cap is exceeded, not at the list end');
        T::eq(0, $heads, 'no window HEAD is paid');
        threeu_rrmdir($dir);
    }

    public static function testBlobRedirectIsFollowedWithoutTheToken(): void {
        $dir = threeu_tmpdir('reg7');
        $seen = [];
        $fetch = function (string $url, array $headers, string $method, array $resolve = []) use (&$seen) {
            $seen[] = [$url, $headers, $resolve];
            if (str_contains($url, 'auth.docker.io/token')) return self::ok(['token' => 'tok']);
            if (str_contains($url, '/manifests/sha256:idx'))
                return self::ok(['config' => ['digest' => 'sha256:cfg']]);
            if (str_contains($url, '/blobs/sha256:cfg'))
                /* the registry redirects the blob to object storage */
                return ['body' => '', 'code' => 307,
                        'headers' => ['location' => 'https://cdn.example/blob?sig=abc']];
            if (str_starts_with($url, 'https://cdn.example/'))
                return self::ok(['created' => '2026-11-01T08:35:12.666434073Z',
                    'config' => ['Labels' => ['org.opencontainers.image.version' => '1.24.6']]]);
            return false;
        };
        $up = self::reg($dir, $fetch, fn () => ['93.184.216.34'])->upstreamFor('acme/app:latest', 'sha256:idx');
        T::eq('1.24.6', $up['version'], 'the label is read through the redirect');
        T::eq('2026-11-01T08:35:12.666434073Z', $up['created'], 'the build date rides the same body');
        $cdn = array_values(array_filter($seen, fn ($c) => str_starts_with($c[0], 'https://cdn.example/')));
        T::eq(1, count($cdn), 'exactly one CDN hop');
        T::eq([], $cdn[0][1], 'the CDN request carries NO registry token');
        T::eq(['cdn.example:443:93.184.216.34'], $cdn[0][2],
            'the CDN hop is pinned to the address that was checked (no second DNS answer)');
        threeu_rrmdir($dir);
    }

    public static function testBlobRedirectPinsOnlyIpv4(): void {
        $dir = threeu_tmpdir('reg7v4');
        $seen = [];
        $fetch = function (string $url, array $headers, string $method, array $resolve = []) use (&$seen) {
            $seen[] = [$url, $headers, $resolve];
            if (str_contains($url, 'auth.docker.io/token')) return self::ok(['token' => 'tok']);
            if (str_contains($url, '/manifests/sha256:idx'))
                return self::ok(['config' => ['digest' => 'sha256:cfg']]);
            if (str_contains($url, '/blobs/sha256:cfg'))
                return ['body' => '', 'code' => 307,
                        'headers' => ['location' => 'https://cdn.example/blob?sig=abc']];
            if (str_starts_with($url, 'https://cdn.example/'))
                return self::ok(['created' => '2026-11-01T08:35:12.666434073Z',
                    'config' => ['Labels' => ['org.opencontainers.image.version' => '1.24.6']]]);
            return false;
        };
        /* a dual-stack CDN: the AAAA address is vetted but must never be
           pinned, because a pinned IPv6 makes curl fail without falling back */
        $resolve = fn () => ['93.184.216.34', '2606:2800:220:1:248:1893:25c8:1946'];
        $up = self::reg($dir, $fetch, $resolve)->upstreamFor('acme/app:latest', 'sha256:idx');
        T::eq('1.24.6', $up['version'], 'the label is read through the redirect');
        $cdn = array_values(array_filter($seen, fn ($c) => str_starts_with($c[0], 'https://cdn.example/')));
        T::eq(['cdn.example:443:93.184.216.34'], $cdn[0][2],
            'the CDN hop is pinned to IPv4 only, never the unreachable AAAA address');
        threeu_rrmdir($dir);
    }

    public static function testLscrIoIsServedThroughGhcr(): void {
        $dir = threeu_tmpdir('reg9');
        $seen = [];
        $fetch = function (string $url, array $headers, string $method) use (&$seen) {
            $seen[] = $url;
            if (str_contains($url, 'ghcr.io/token')) return self::ok(['token' => 't']);
            if (str_contains($url, '/v2/linuxserver/librespeed/manifests/'))
                return self::ok(['config' => ['digest' => 'sha256:ls']]);
            if (str_contains($url, '/v2/linuxserver/librespeed/blobs/'))
                return self::ok(['created' => '2026-11-01T16:47:27.662637594Z',
                    'config' => ['Labels' => ['org.opencontainers.image.version' => 'v6.3.1-ls299']]]);
            return false;
        };
        $up = self::reg($dir, $fetch)->upstreamFor('lscr.io/linuxserver/librespeed:latest', 'sha256:lsdigest');
        T::eq('v6.3.1-ls299', $up['version'], 'an lscr.io ref reads the ghcr-hosted config');
        T::eq('2026-11-01T16:47:27.662637594Z', $up['created'], 'and gets its real build date');
        T::eq([], array_filter($seen, fn ($u) => str_contains($u, 'lscr.io') && str_contains($u, '/v2/')),
            'the reads go to ghcr.io, never to lscr.io');
        threeu_rrmdir($dir);
    }

    public static function testBaseStampLabelLosesToTheReverseLookup(): void {
        $dir = threeu_tmpdir('regpp');
        /* the photoprism report: the label is the Ubuntu base
           version (26.04 on every build) while Hub tags the actual builds by
           date — the reverse lookup must lead the label */
        $fetch = function (string $url, array $headers, string $method) {
            if (str_contains($url, 'auth.docker.io/token')) return self::ok(['token' => 't']);
            if (str_contains($url, '/v2/photoprism/photoprism/manifests/'))
                return self::ok(['config' => ['digest' => 'sha256:pp']]);
            if (str_contains($url, '/v2/photoprism/photoprism/blobs/'))
                return self::ok(['created' => '2026-10-29T21:40:47Z',
                    'config' => ['Labels' => ['org.opencontainers.image.version' => '26.04']]]);
            if (str_contains($url, 'hub.docker.com/v2/repositories/photoprism/photoprism/tags'))
                return self::ok(['results' => [
                    ['name' => 'latest', 'digest' => 'sha256:r1'],
                    ['name' => '261029', 'digest' => 'sha256:r1'],
                    ['name' => '261007', 'digest' => 'sha256:r0'],
                ]]);
            return false;
        };
        $up = self::reg($dir, $fetch)->upstreamFor('photoprism/photoprism:latest', 'sha256:r1');
        T::eq('261029', $up['version'],
            'the build tag that shares the digest outranks a base-image version label');
        threeu_rrmdir($dir);
    }

    public static function testRemoteLabelRefIsExtracted(): void {
        $dir = threeu_tmpdir('regvllm');
        /* the vLLM report: the remote label is the whole image ref
           'vllm/vllm-openai:v0.33.0' — the version is the part after the
           colon, and that is what the Upstream cell must show */
        $fetch = function (string $url, array $headers, string $method) {
            if (str_contains($url, 'auth.docker.io/token')) return self::ok(['token' => 't']);
            if (str_contains($url, '/manifests/'))
                return self::ok(['config' => ['digest' => 'sha256:vc']]);
            if (str_contains($url, '/blobs/'))
                return self::ok(['created' => '2026-11-01T00:00:00Z',
                    'config' => ['Labels' => ['org.opencontainers.image.version' => 'vllm/vllm-openai:v0.33.0']]]);
            return false;
        };
        $up = self::reg($dir, $fetch)->upstreamFor('vllm/vllm-openai:latest', 'sha256:v1');
        T::eq('v0.33.0', $up['version'], 'an image-ref label is read for its version part');
        threeu_rrmdir($dir);
    }

    public static function testDockerIoPrefixIsStripped(): void {
        $dir = threeu_tmpdir('reg8');
        $seen = [];
        $fetch = function (string $url, array $headers, string $method) use (&$seen) {
            $seen[] = $url;
            if (str_contains($url, 'auth.docker.io/token')) return self::ok(['token' => 't']);
            if (str_contains($url, '/v2/library/redis/manifests/'))
                return self::ok(['config' => ['digest' => 'sha256:r']]);
            if (str_contains($url, '/v2/library/redis/blobs/'))
                return self::ok(['created' => '2026-10-01T00:00:00Z',
                    'config' => ['Labels' => ['org.opencontainers.image.version' => '8.2.1']]]);
            return false;
        };
        /* a compose image carries the host explicitly; the tag is rolling, so
           the version comes from the remote config label */
        $up = self::reg($dir, $fetch)->upstreamFor('docker.io/library/redis:alpine', null);
        T::eq('8.2.1', $up['version'], 'an explicitly prefixed docker.io ref reaches the right repo');
        T::eq('2026-10-01T00:00:00Z', $up['created'], 'and takes its build date');
        T::eq([], array_filter($seen, fn ($u) => str_contains($u, '/v2/docker.io/')),
            'the host never appears twice in the API path');
        threeu_rrmdir($dir);
    }

    public static function testReverseLookupPrefersAVersionOverABuildStamp(): void {
        /* archivebox publishes 0.9.73 AND sha-6f5d2f60a01a for one digest;
           strcmp put 's' above '0' and the row displayed the stamp */
        $dir = threeu_tmpdir('reg-map-rank');
        $digest = 'sha256:' . str_repeat('a', 64);
        $fetch = function (string $url) use ($digest) {
            if (str_contains($url, '/api/v1/repositories/')) return false;
            if (str_contains($url, 'hub.docker.com')) {
                if (str_contains($url, 'repositories/archivebox/archivebox/tags')) {
                    return ['body' => json_encode(['results' => [
                        ['name' => 'sha-6f5d2f60a01a', 'digest' => $digest],
                        ['name' => '0.9.73', 'digest' => $digest],
                        ['name' => 'latest', 'digest' => 'sha256:other'],
                    ], 'next' => null]), 'code' => 200];
                }
                return false;
            }
            return false;
        };
        $reg = new Registry(new Changelog(['stateDir' => $dir, 'cacheFile' => $dir . '/cache.json']), $fetch);
        T::eq('0.9.73', $reg->versionForDigest('archivebox/archivebox:latest', $digest),
            'the dotted version wins over the sha- stamp');

        /* a cached answer of that shape is a miss, not an answer */
        $cache = json_decode(file_get_contents($dir . '/cache.json'), true);
        $key = 'regmap:docker.io/archivebox/archivebox';
        $cache[$key] = ['fetchedAt' => threeu_now_iso(), 'ttlHours' => 168,
            'map' => ['sha-6f5d2f60a01a' => $digest]];
        file_put_contents($dir . '/cache.json', json_encode($cache));
        $reg2 = new Registry(new Changelog(['stateDir' => $dir, 'cacheFile' => $dir . '/cache.json']),
            function (string $url) { return false; });
        T::eq(null, $reg2->versionForDigest('archivebox/archivebox:latest', $digest),
            'a stored build stamp reads as no answer');
        threeu_rrmdir($dir);
    }

    public static function testABaseStampLabelIsNotAnUpstreamVersion(): void {
        /* drawio's remote digest: the only tag on it is `latest` (no version
           tag), and the config labels were inherited from ubuntu */
        $dir = threeu_tmpdir('reg-basestamp');
        $digest = 'sha256:' . str_repeat('b', 64);
        $cfg = 'sha256:' . str_repeat('c', 64);
        /* 32.6.1 is a DIFFERENT build from the remote digest: every other ref
           carries its own date, so the same-build probe cannot claim it */
        $lastRef = '';
        $fetch = function (string $url, array $headers = [], string $method = 'GET') use ($digest, $cfg, &$lastRef) {
            if (str_contains($url, 'auth.docker.io/token')) return self::ok(['token' => 'tok']);
            if (str_contains($url, '/v2/jgraph/drawio/manifests/')) {
                $lastRef = substr($url, (int)strpos($url, '/manifests/') + 11);
                return self::ok(['config' => ['digest' => $cfg]]);
            }
            if (str_contains($url, '/v2/jgraph/drawio/blobs/' . $cfg))
                return self::ok(['created' => $lastRef === $digest
                    ? '2026-10-30T21:46:17Z' : '2026-10-31T00:00:00Z', 'config' => ['Labels' => [
                    'org.opencontainers.image.title' => 'ubuntu',
                    'org.opencontainers.image.version' => '26.04',
                ]]]);
            if (str_contains($url, 'hub.docker.com')) {
                return self::ok(['results' => [
                    ['name' => 'latest', 'digest' => $digest],
                    ['name' => '32.6.1', 'digest' => 'sha256:older'],
                ], 'next' => null]);
            }
            return false;
        };
        $up = self::reg($dir, $fetch)->upstreamFor('jgraph/drawio:latest', $digest);
        T::eq(null, $up['version'], 'ubuntu 26.04 is not drawio version 26.04');
        T::eq('2026-10-30T21:46:17Z', $up['created'], 'the build date still comes through');
        threeu_rrmdir($dir);
    }

    /**
     * The ghcr transport shared by the tag-list tests: the config plane for
     * `acme/app` answers, every `/tags/list` read is counted in $calls and
     * answered by $list, and a HEAD naming $matchTag answers $digest.
     */
    private static function tagListStub(string $digest, callable $list, array &$calls,
                                        ?string $matchTag = null): callable {
        return function (string $url, array $headers, string $method)
               use ($digest, $list, &$calls, $matchTag) {
            if (str_contains($url, 'ghcr.io/token')) return self::ok(['token' => 't']);
            if (str_contains($url, '/v2/acme/app/tags/list')) {
                $calls[] = $url;
                return $list($url);
            }
            if ($method === 'HEAD') {
                if ($matchTag !== null && str_contains($url, '/manifests/' . $matchTag))
                    return ['body' => '', 'code' => 200,
                            'headers' => ['docker-content-digest' => $digest]];
                return ['body' => '', 'code' => 404, 'headers' => []];
            }
            if (str_contains($url, '/manifests/')) return self::ok(['config' => ['digest' => 'sha256:cfg']]);
            if (str_contains($url, '/blobs/'))
                return self::ok(['created' => '2026-10-01T00:00:00Z', 'config' => ['Labels' => []]]);
            return false;
        };
    }

    /** One cache entry from the scratch cache, or null (no file = no entry). */
    private static function cached(string $dir, string $key): ?array {
        $raw = @file_get_contents($dir . '/cache.json');
        $c = is_string($raw) ? json_decode($raw, true) : null;
        return is_array($c) ? ($c[$key] ?? null) : null;
    }

    public static function testAPaginatedTagListIsFollowedToTheEnd(): void {
        $dir = threeu_tmpdir('reg-page');
        $digest = 'sha256:' . str_repeat('1', 64);
        $calls = [];
        /* the firecrawl shape, shrunk: page 1 is a prefix that carries a Link,
           page 2 is the remainder. The walk follows the Link and the digest's
           tag on the second page answers. */
        $fetch = function (string $url, array $headers, string $method) use ($digest, &$calls) {
            if (str_contains($url, 'ghcr.io/token')) return self::ok(['token' => 't']);
            if (str_contains($url, '/manifests/sha256:')) return self::ok(['config' => ['digest' => 'sha256:cfg']]);
            if (str_contains($url, '/blobs/'))
                return self::ok(['created' => '2026-10-01T00:00:00Z', 'config' => ['Labels' => []]]);
            if (str_contains($url, '/tags/list')) {
                $calls[] = $url;
                if (str_contains($url, 'last=v1.1.0'))
                    return self::ok(['tags' => ['v1.2.0']]);
                return self::ok(['tags' => ['latest', 'v1.1.0']],
                    ['link' => '</v2/acme/app/tags/list?last=v1.1.0&n=100>; rel="next"']);
            }
            if ($method === 'HEAD') {
                if (str_contains($url, '/manifests/v1.2.0'))
                    return ['body' => '', 'code' => 200,
                            'headers' => ['docker-content-digest' => $digest]];
                return ['body' => '', 'code' => 200,
                        'headers' => ['docker-content-digest' => 'sha256:other']];
            }
            return false;
        };
        $reg = self::reg($dir, $fetch);
        T::eq('v1.2.0', $reg->versionForDigest('ghcr.io/acme/app:latest', $digest),
            'a paginated tag list is followed to the page that names the digest');
        T::eq(2, count($calls), 'the walk reads both pages');
        T::eq(true, str_ends_with($calls[0] ?? '', '?n=100'),
            'the tag-list request asks for the named page size');
        threeu_rrmdir($dir);
    }

    public static function testACompleteTagListResolvesNormally(): void {
        $dir = threeu_tmpdir('reg-page-ok');
        $digest = 'sha256:' . str_repeat('2', 64);
        $calls = [];
        /* the same list with no Link header is the whole list */
        $fetch = self::tagListStub($digest,
            fn () => self::ok(['tags' => ['latest', 'v1.1.0', 'v1.2.0']]), $calls, 'v1.1.0');
        T::eq('v1.1.0', self::reg($dir, $fetch)->versionForDigest('ghcr.io/acme/app:latest', $digest),
            'a complete tag list still answers the digest match');
        T::eq(1, count($calls), 'one page read, no paging');
        threeu_rrmdir($dir);
    }

    public static function testATooManyRequestsOnTheTagListIsRetriedOnce(): void {
        $dir = threeu_tmpdir('reg-429');
        $digest = 'sha256:' . str_repeat('3', 64);
        $calls = [];
        $fetch = self::tagListStub($digest,
            fn () => ['body' => '', 'code' => 429, 'headers' => []], $calls);
        T::eq(null, self::reg($dir, $fetch)->versionForDigest('ghcr.io/acme/app:latest', $digest),
            'a rate-limited tag list yields no version');
        T::eq(2, count($calls), 'a 429 is asked once more, and only once');
        T::eq('ratelimited', self::cached($dir, 'regmap:ghcr.io/acme/app')['error'] ?? null,
            'the failed map refresh caches the ratelimited kind');
        T::eq(1, self::cached($dir, 'regmap:ghcr.io/acme/app')['ttlHours'] ?? null,
            'and keeps the 1 hour error TTL');
        threeu_rrmdir($dir);
    }

    public static function testAForbiddenTagListIsNotRetried(): void {
        $dir = threeu_tmpdir('reg-403');
        $digest = 'sha256:' . str_repeat('4', 64);
        $calls = [];
        $fetch = self::tagListStub($digest,
            fn () => ['body' => '', 'code' => 403, 'headers' => []], $calls);
        T::eq(null, self::reg($dir, $fetch)->versionForDigest('ghcr.io/acme/app:latest', $digest),
            'a forbidden tag list yields no version');
        T::eq(1, count($calls), '403 is a decision, not a throttle: never retried');
        T::eq('forbidden', self::cached($dir, 'regmap:ghcr.io/acme/app')['error'] ?? null,
            'the failed map refresh caches the forbidden kind');
        threeu_rrmdir($dir);
    }

    public static function testAnUnknownStatusOnTheTagListIsRefused(): void {
        $dir = threeu_tmpdir('reg-404');
        $digest = 'sha256:' . str_repeat('5', 64);
        $calls = [];
        $fetch = self::tagListStub($digest,
            fn () => ['body' => '', 'code' => 404, 'headers' => []], $calls);
        T::eq(null, self::reg($dir, $fetch)->versionForDigest('ghcr.io/acme/app:latest', $digest),
            'a refused tag list yields no version');
        T::eq(1, count($calls), 'a 404 is never retried');
        T::eq('refused', self::cached($dir, 'regmap:ghcr.io/acme/app')['error'] ?? null,
            'every other 4XX caches the refused kind');
        threeu_rrmdir($dir);
    }

    public static function testATruncatedPageWithABrokenBodyStillCachesNothing(): void {
        $dir = threeu_tmpdir('reg-page-body');
        $digest = 'sha256:' . str_repeat('b', 64);
        $calls = [];
        /* the header decides before the body does: an unparseable page that
           still says it is truncated must not cache a miss */
        $fetch = self::tagListStub($digest,
            fn () => ['body' => '<html>bad gateway</html>', 'code' => 200,
                      'headers' => ['link' => '</v2/acme/app/tags/list?last=v1.1.0&n=100>; rel="next"']],
            $calls, 'v1.1.0');
        T::eq(null, self::reg($dir, $fetch)->versionForDigest('ghcr.io/acme/app:latest', $digest),
            'a truncated page with a broken body yields no version');
        T::eq(null, self::cached($dir, 'regmap:ghcr.io/acme/app'),
            'the Link header is read before the body, so nothing is stored');
        T::eq(1, count($calls), 'the page is read once');
        threeu_rrmdir($dir);
    }

    public static function testAForbiddenManifestReadCachesForbidden(): void {
        $dir = threeu_tmpdir('reg-cfg-403');
        $digest = 'sha256:' . str_repeat('c', 64);
        $calls = 0;
        $fetch = function (string $url, array $headers, string $method) use (&$calls) {
            if (str_contains($url, 'ghcr.io/token')) return self::ok(['token' => 't']);
            if (str_contains($url, '/manifests/')) {
                $calls++;
                return ['body' => '', 'code' => 403, 'headers' => []];
            }
            return false;
        };
        T::eq(null, self::reg($dir, $fetch)->configFor('ghcr.io', 'https://ghcr.io', 'acme/app', $digest),
            'a forbidden manifest read yields no config');
        T::eq(1, $calls, 'json() never retries a 403');
        T::eq('forbidden', self::cached($dir, "regcfg:ghcr.io/acme/app:{$digest}")['error'] ?? null,
            'json() caches the forbidden kind on its own cache key');
        T::eq(1, self::cached($dir, "regcfg:ghcr.io/acme/app:{$digest}")['ttlHours'] ?? null,
            'and keeps the 1 hour error TTL');
        threeu_rrmdir($dir);
    }

    public static function testAThrottledBlobReadIsRetriedOnce(): void {
        $dir = threeu_tmpdir('reg-blob-429');
        $digest = 'sha256:' . str_repeat('d', 64);
        $cfg = 'sha256:' . str_repeat('e', 64);
        $blobCalls = 0;
        $fetch = function (string $url, array $headers, string $method) use (&$blobCalls, $cfg) {
            if (str_contains($url, 'ghcr.io/token')) return self::ok(['token' => 't']);
            if (str_contains($url, '/blobs/' . $cfg)) {
                $blobCalls++;
                return ['body' => '', 'code' => 429, 'headers' => []];
            }
            if (str_contains($url, '/manifests/')) return self::ok(['config' => ['digest' => $cfg]]);
            return false;
        };
        T::eq(null, self::reg($dir, $fetch)->configFor('ghcr.io', 'https://ghcr.io', 'acme/app', $digest),
            'a throttled blob read yields no config');
        T::eq(2, $blobCalls, 'blob() asks a 429 once more, and only once');
        T::eq('ratelimited', self::cached($dir, "regcfg:ghcr.io/acme/app:{$digest}")['error'] ?? null,
            'blob() caches the ratelimited kind on its own cache key');
        threeu_rrmdir($dir);
    }

    public static function testAForbiddenHubPageCachesForbidden(): void {
        $dir = threeu_tmpdir('reg-hub-403');
        $digest = 'sha256:' . str_repeat('f', 64);
        $calls = 0;
        $fetch = function (string $url, array $headers, string $method) use (&$calls) {
            if (str_contains($url, 'hub.docker.com/v2/repositories/acme/app/tags')) {
                $calls++;
                return ['body' => '', 'code' => 403, 'headers' => []];
            }
            return false;
        };
        T::eq(null, self::reg($dir, $fetch)->versionForDigest('acme/app:latest', $digest),
            'a forbidden first Hub page yields no version');
        T::eq(1, $calls, 'a 403 on page 1 is not paged past and not retried');
        T::eq('forbidden', self::cached($dir, 'regmap:docker.io/acme/app')['error'] ?? null,
            'a forbidden first Hub page caches the forbidden kind');
        threeu_rrmdir($dir);
    }

    public static function testAScanWhereEveryCandidateErroredCachesNothing(): void {
        $dir = threeu_tmpdir('reg-scan-429');
        $digest = 'sha256:' . str_repeat('6', 64);
        $calls = [];
        $heads = 0;
        /* the tag list is complete and honest, then every manifest HEAD is
           throttled: the scan saw no digest, so its null is not a no-match */
        $fetch = function (string $url, array $headers, string $method) use (&$calls, &$heads) {
            if (str_contains($url, 'ghcr.io/token')) return self::ok(['token' => 't']);
            if (str_contains($url, '/v2/acme/app/tags/list')) {
                $calls[] = $url;
                return self::ok(['tags' => ['latest', 'v1.1.0']]);
            }
            if ($method === 'HEAD') {
                $heads++;
                return ['body' => '', 'code' => 429, 'headers' => []];
            }
            return false;
        };
        T::eq(null, self::reg($dir, $fetch)->versionForDigest('ghcr.io/acme/app:latest', $digest),
            'a scan whose every HEAD was throttled claims nothing');
        T::eq(1, count($calls), 'the tag list itself answered, one page read');
        T::eq(2, $heads, 'the single candidate was asked twice, then given up on');
        T::eq(null, self::cached($dir, 'regmap:ghcr.io/acme/app'),
            'an all-errored scan stores no map after a throttle');
        threeu_rrmdir($dir);
    }

    public static function testAScanThatSawDigestsAndMatchedNoneStillReadsAsAMiss(): void {
        $dir = threeu_tmpdir('reg-scan-miss');
        $digest = 'sha256:' . str_repeat('7', 64);
        $calls = [];
        /* every HEAD answers a comparable digest that is simply not ours: a
           real miss. The scan is stored, because its facts answer every other
           digest of the repo, and the asked digest's absence from the map is
           the miss (there is no separate per-digest entry to write). */
        $fetch = function (string $url, array $headers, string $method) use (&$calls) {
            if (str_contains($url, 'ghcr.io/token')) return self::ok(['token' => 't']);
            if (str_contains($url, '/v2/acme/app/tags/list')) {
                $calls[] = $url;
                return self::ok(['tags' => ['latest', 'v1.1.0']]);
            }
            if ($method === 'HEAD')
                return ['body' => '', 'code' => 200,
                        'headers' => ['docker-content-digest' => 'sha256:someone-else']];
            return false;
        };
        T::eq(null, self::reg($dir, $fetch)->versionForDigest('ghcr.io/acme/app:latest', $digest),
            'a digest nobody matches yields no version');
        $map = self::cached($dir, 'regmap:ghcr.io/acme/app')['map'] ?? null;
        T::eq('sha256:someone-else', $map['v1.1.0'] ?? null,
            'a scan that read real digests stores the map whose gap is the miss');
        T::ok(!in_array($digest, (array)$map, true), 'the asked digest stays absent');
        threeu_rrmdir($dir);
    }

    public static function testAColdLookupStoresOneRepoMapAndNoDigestKey(): void {
        $dir = threeu_tmpdir('reg-map-cold');
        $d1 = 'sha256:' . str_repeat('a', 64);
        $d2 = 'sha256:' . str_repeat('b', 64);
        $fetch = function (string $url, array $headers, string $method) use ($d1, $d2) {
            if (str_contains($url, 'ghcr.io/token')) return self::ok(['token' => 't']);
            if (str_contains($url, '/v2/acme/app/tags/list'))
                return self::ok(['tags' => ['latest', 'v1.1.0', 'v1.2.0']]);
            if ($method === 'HEAD' && str_contains($url, '/manifests/v1.1.0'))
                return ['body' => '', 'code' => 200, 'headers' => ['docker-content-digest' => $d1]];
            if ($method === 'HEAD' && str_contains($url, '/manifests/v1.2.0'))
                return ['body' => '', 'code' => 200, 'headers' => ['docker-content-digest' => $d2]];
            return false;
        };
        T::eq('v1.1.0', self::reg($dir, $fetch)->versionForDigest('ghcr.io/acme/app:latest', $d1),
            'a cold lookup scans the tag list and answers from it');
        $cache = json_decode(file_get_contents($dir . '/cache.json'), true);
        $keys = array_keys($cache);
        T::eq(['regmap:ghcr.io/acme/app'],
            array_values(array_filter($keys, fn ($k) => str_starts_with($k, 'regmap:'))),
            'the whole repo occupies one map entry');
        T::eq([], array_values(array_filter($keys, fn ($k) => str_starts_with($k, 'regrev:'))),
            'no per-digest reverse key is written');
        T::eq(['v1.1.0' => $d1, 'v1.2.0' => $d2],
            $cache['regmap:ghcr.io/acme/app']['map'] ?? null,
            'the map holds every release tag the list carried, with its digest');
        T::eq(168, $cache['regmap:ghcr.io/acme/app']['ttlHours'] ?? null,
            'the map carries the 168 hour TTL');
        threeu_rrmdir($dir);
    }

    public static function testASecondDigestOfTheSameRepoIssuesNoManifestReads(): void {
        $dir = threeu_tmpdir('reg-map-warm');
        $d1 = 'sha256:' . str_repeat('c', 64);
        $d2 = 'sha256:' . str_repeat('d', 64);
        $heads = 0;
        $lists = 0;
        $fetch = function (string $url, array $headers, string $method) use ($d1, $d2, &$heads, &$lists) {
            if (str_contains($url, 'ghcr.io/token')) return self::ok(['token' => 't']);
            if (str_contains($url, '/v2/acme/app/tags/list')) {
                $lists++;
                return self::ok(['tags' => ['latest', 'v1.1.0', 'v1.2.0']]);
            }
            if ($method === 'HEAD') {
                $heads++;
                if (str_contains($url, '/manifests/v1.1.0'))
                    return ['body' => '', 'code' => 200, 'headers' => ['docker-content-digest' => $d1]];
                if (str_contains($url, '/manifests/v1.2.0'))
                    return ['body' => '', 'code' => 200, 'headers' => ['docker-content-digest' => $d2]];
            }
            return false;
        };
        T::eq('v1.1.0', self::reg($dir, $fetch)->versionForDigest('ghcr.io/acme/app:latest', $d1),
            'the cold lookup answers one digest');
        T::eq(2, $heads, 'it read one manifest per candidate');
        T::eq(1, $lists, 'and one tag list');
        /* a fresh instance: the answer comes from the stored map, not memory */
        $warm = self::reg($dir, $fetch);
        T::eq('v1.2.0', $warm->versionForDigest('ghcr.io/acme/app:latest', $d2),
            'a second digest of the same repo answers from the map');
        T::eq(2, $heads, 'the second digest issues no manifest HEAD at all');
        T::eq(1, $lists, 'and no second tag-list read');
        threeu_rrmdir($dir);
    }

    public static function testTheHubWalkStopsOnTheMatchAndWalksWhenItMust(): void {
        $dir = threeu_tmpdir('reg-hub-walk');
        $d1 = 'sha256:' . str_repeat('7', 64);
        $d2 = 'sha256:' . str_repeat('8', 64);
        $d3 = 'sha256:' . str_repeat('9', 64);
        $pages = 0;
        /* the asked digest sits on page 1; two more pages follow. The walk
           stops there: the answer is on that page, and the partial read is
           kept on the short window TTL. */
        $fetch = function (string $url, array $headers, string $method) use ($d1, $d2, $d3, &$pages) {
            if (!str_contains($url, 'hub.docker.com/v2/repositories/acme/app/tags')) return false;
            $pages++;
            if (str_contains($url, 'tags?page_size=100'))
                return self::ok(['results' => [
                    ['name' => 'latest', 'digest' => $d1],
                    ['name' => 'v1.0.0', 'digest' => $d1],
                ], 'next' => 'https://hub.docker.com/v2/repositories/acme/app/tags?page=2&page_size=100']);
            if (str_contains($url, 'page=2'))
                return self::ok(['results' => [['name' => 'v1.1.0', 'digest' => $d2]],
                    'next' => 'https://hub.docker.com/v2/repositories/acme/app/tags?page=3&page_size=100']);
            return self::ok(['results' => [['name' => 'v1.2.0', 'digest' => $d3]], 'next' => null]);
        };
        T::eq('v1.0.0', self::reg($dir, $fetch)->versionForDigest('acme/app:latest', $d1),
            'the page-1 digest answers');
        T::eq(1, $pages, 'and the walk stopped on that page');
        $entry = self::cached($dir, 'regmap:docker.io/acme/app');
        T::eq(168, $entry['ttlHours'] ?? null, 'the prefix is stored for 168 h');
        T::eq(['v1.0.0' => $d1], $entry['map'] ?? null, 'holding the page it read');

        /* a digest the prefix does not carry walks on: the cost is paid only
           where the answer is deeper, never twice for the same page */
        $before = $pages;
        T::eq('v1.2.0', self::reg($dir, $fetch)->versionForDigest('acme/app:latest', $d3),
            'a digest from the last page is found by walking on');
        T::eq($before + 3, $pages, 'three pages read: the stored one, then the two it lacked');
        threeu_rrmdir($dir);
    }

    public static function testAStaleHubMapWalksTheWholeListOnce(): void {
        $dir = threeu_tmpdir('reg-hub-stale');
        $d1 = 'sha256:' . str_repeat('a', 64);
        $d2 = 'sha256:' . str_repeat('b', 64);
        $oldAt = gmdate('c', time() - 200 * 3600);
        file_put_contents($dir . '/cache.json', json_encode([
            'regmap:docker.io/acme/app' => [
                'fetchedAt' => $oldAt, 'ttlHours' => 168,
                'map' => ['v0.9.0' => $d1],
            ],
        ]));
        $pages = 0;
        $fetch = function (string $url, array $headers, string $method) use ($d1, $d2, &$pages) {
            if (!str_contains($url, 'hub.docker.com/v2/repositories/acme/app/tags')) return false;
            $pages++;
            if (str_contains($url, 'tags?page_size=100'))
                return self::ok(['results' => [['name' => 'v1.0.0', 'digest' => $d1]],
                    'next' => 'https://hub.docker.com/v2/repositories/acme/app/tags?page=2&page_size=100']);
            return self::ok(['results' => [['name' => 'v1.1.0', 'digest' => $d2]], 'next' => null]);
        };
        T::eq('v1.1.0', self::reg($dir, $fetch)->versionForDigest('acme/app:latest', $d2),
            'an expired map is refreshed and answers its own digest');
        T::eq(2, $pages, 'the expired map walks until it meets the digest: two pages');
        $entry = self::cached($dir, 'regmap:docker.io/acme/app');
        /* the walk stopped at the match, so the stored map is the merge of what
           was there and what it read: no tag is lost, and the entry moves to
           the short window TTL */
        T::eq(['v0.9.0' => $d1, 'v1.0.0' => $d1, 'v1.1.0' => $d2], $entry['map'] ?? null,
            'the partial read merges into the stored map');
        T::eq(168, $entry['ttlHours'] ?? null, 'and is kept for 168 h');
        T::ok(($entry['fetchedAt'] ?? null) !== $oldAt, 'stamping a fresh fetchedAt');
        $before = $pages;
        self::reg($dir, $fetch)->versionForDigest('acme/app:latest', $d2);
        T::eq($before, $pages, 'the refreshed map is fresh: the next lookup issues no request');
        threeu_rrmdir($dir);
    }

    public static function testAFailedRefreshDoesNotOverwriteAStoredMap(): void {
        $dir = threeu_tmpdir('reg-map-stale-error');
        $digest = 'sha256:' . str_repeat('c', 64);
        $oldAt = gmdate('c', time() - 200 * 3600);
        file_put_contents($dir . '/cache.json', json_encode([
            'regmap:docker.io/acme/app' => [
                'fetchedAt' => $oldAt, 'ttlHours' => 168,
                'map' => ['v1.0.0' => $digest],
            ],
        ]));
        $pages = 0;
        $fetch = function (string $url, array $headers, string $method) use (&$pages) {
            if (str_contains($url, 'hub.docker.com/v2/repositories/acme/app/tags')) {
                $pages++;
                return ['body' => '', 'code' => 403, 'headers' => []];
            }
            return false;
        };
        T::eq('v1.0.0', self::reg($dir, $fetch)->versionForDigest('acme/app:latest', $digest),
            'a failed refresh answers from the stale map, not null');
        $entry = self::cached($dir, 'regmap:docker.io/acme/app');
        T::eq($oldAt, $entry['fetchedAt'] ?? null, 'the stale map keeps its fetchedAt');
        T::eq(['v1.0.0' => $digest], $entry['map'] ?? null, 'and its facts are untouched');
        T::eq(null, $entry['error'] ?? null, 'no error entry replaces the stored map');
        T::eq(1, $pages, 'the refresh was attempted once');

        /* a repo that never answered still gets the cheap 1 h error entry */
        $cold = threeu_tmpdir('reg-map-cold-error');
        $fetch2 = function (string $url, array $headers, string $method) {
            if (!str_contains($url, 'hub.docker.com/v2/repositories/acme/app/tags')) return false;
            return ['body' => '', 'code' => 403, 'headers' => []];
        };
        T::eq(null, self::reg($cold, $fetch2)->versionForDigest('acme/app:latest', $digest),
            'a cold repo whose refresh fails still answers nothing');
        T::eq('forbidden', self::cached($cold, 'regmap:docker.io/acme/app')['error'] ?? null,
            'with no stored map the failure is cached as an error');
        threeu_rrmdir($dir);
        threeu_rrmdir($cold);
    }

    public static function testATagGoneFromTheRefreshedListLeavesTheMap(): void {
        $dir = threeu_tmpdir('reg-map-drop');
        $d0 = 'sha256:' . str_repeat('0', 64);
        $d1 = 'sha256:' . str_repeat('1', 64);
        $d2 = 'sha256:' . str_repeat('2', 64);
        $first = function (string $url, array $headers, string $method) use ($d0, $d1) {
            if (str_contains($url, 'ghcr.io/token')) return self::ok(['token' => 't']);
            if (str_contains($url, '/v2/acme/app/tags/list'))
                return self::ok(['tags' => ['v1.0.0', 'v1.1.0']]);
            if ($method === 'HEAD' && str_contains($url, '/manifests/v1.0.0'))
                return ['body' => '', 'code' => 200, 'headers' => ['docker-content-digest' => $d0]];
            if ($method === 'HEAD' && str_contains($url, '/manifests/v1.1.0'))
                return ['body' => '', 'code' => 200, 'headers' => ['docker-content-digest' => $d1]];
            return false;
        };
        T::eq('v1.1.0', self::reg($dir, $first)->versionForDigest('ghcr.io/acme/app:latest', $d1),
            'the first scan stores both tags');
        /* age the map so the next lookup refreshes it */
        $cache = json_decode(file_get_contents($dir . '/cache.json'), true);
        $cache['regmap:ghcr.io/acme/app']['fetchedAt'] = gmdate('c', time() - 200 * 3600);
        file_put_contents($dir . '/cache.json', json_encode($cache));

        $heads = 0;
        $second = function (string $url, array $headers, string $method) use ($d2, &$heads) {
            if (str_contains($url, 'ghcr.io/token')) return self::ok(['token' => 't']);
            if (str_contains($url, '/v2/acme/app/tags/list'))
                return self::ok(['tags' => ['v1.0.0', 'v1.2.0']]);
            if ($method === 'HEAD') {
                $heads++;
                if (str_contains($url, '/manifests/v1.2.0'))
                    return ['body' => '', 'code' => 200, 'headers' => ['docker-content-digest' => $d2]];
                return ['body' => '', 'code' => 404, 'headers' => []];
            }
            return false;
        };
        T::eq('v1.2.0', self::reg($dir, $second)->versionForDigest('ghcr.io/acme/app:latest', $d2),
            'the refreshed scan answers its own digest');
        $map = self::cached($dir, 'regmap:ghcr.io/acme/app')['map'] ?? null;
        T::eq(false, array_key_exists('v1.1.0', (array)$map),
            'a tag the refreshed list no longer carries is dropped from the map');
        T::eq($d0, $map['v1.0.0'] ?? null,
            'a tag still listed keeps its stored digest when its HEAD errors');
        T::eq($d2, $map['v1.2.0'] ?? null, 'the answered tag takes its fresh digest');
        T::eq(2, $heads, 'only the refreshed list is scanned');
        threeu_rrmdir($dir);
    }

    public static function testAPageCapWalkLeavesTheStoredMapUntouched(): void {
        $dir = threeu_tmpdir('reg-map-page');
        $oldDigest = 'sha256:' . str_repeat('3', 64);
        $newDigest = 'sha256:' . str_repeat('4', 64);
        $oldAt = gmdate('c', time() - 200 * 3600);
        file_put_contents($dir . '/cache.json', json_encode([
            'regmap:ghcr.io/acme/app' => [
                'fetchedAt' => $oldAt, 'ttlHours' => 168,
                'map' => ['v9.9.9' => $oldDigest],
            ],
        ]));
        $calls = 0;
        /* a page walk that never terminates (every page answers a Link): the
           page cap closes it with the newest tags unread, so neither a
           complete map nor a sound window can be built and the stored map is
           left exactly as it was. */
        $fetch = function (string $url, array $headers, string $method) use ($newDigest, &$calls) {
            if (str_contains($url, 'ghcr.io/token')) return self::ok(['token' => 't']);
            if (str_contains($url, '/v2/acme/app/tags/list')) {
                $calls++;
                return self::ok(['tags' => ['v1.1.0']],
                    ['link' => '</v2/acme/app/tags/list?last=v1.1.0&n=100>; rel="next"']);
            }
            if ($method === 'HEAD')
                return ['body' => '', 'code' => 200, 'headers' => ['docker-content-digest' => $newDigest]];
            return false;
        };
        T::eq(null, self::reg($dir, $fetch)->versionForDigest('ghcr.io/acme/app:latest', $newDigest),
            'a page-cap walk answers nothing');
        $entry = self::cached($dir, 'regmap:ghcr.io/acme/app');
        T::eq($oldAt, $entry['fetchedAt'] ?? null,
            'the stored map is not rewritten by a page-cap walk');
        T::eq(['v9.9.9' => $oldDigest], $entry['map'] ?? null,
            'its facts are exactly what they were');
        T::eq(5, $calls, 'the walk is bounded by the page cap, one page per read');
        threeu_rrmdir($dir);
    }

    public static function testAnOversizedMapIsNotStoredAndTheLabelAnswers(): void {
        $dir = threeu_tmpdir('reg-map-big');
        $digest = 'sha256:' . str_repeat('5', 64);
        $results = [];
        /* 1600 release tags are past 128 KiB once serialised */
        for ($i = 0; $i < 1600; $i++)
            $results[] = ['name' => 'v1.0.' . $i . '-' . str_repeat('a', 40),
                          'digest' => 'sha256:' . str_repeat('b', 64)];
        $results[] = ['name' => 'v9.9.9', 'digest' => $digest];
        $fetch = function (string $url, array $headers, string $method) use ($results) {
            if (str_contains($url, 'auth.docker.io/token')) return self::ok(['token' => 't']);
            if (str_contains($url, '/v2/acme/app/manifests/'))
                return self::ok(['config' => ['digest' => 'sha256:cfg']]);
            if (str_contains($url, '/v2/acme/app/blobs/'))
                return self::ok(['created' => '2026-11-01T00:00:00Z',
                    'config' => ['Labels' => ['org.opencontainers.image.version' => '2.0.0']]]);
            if (str_contains($url, 'hub.docker.com/v2/repositories/acme/app/tags'))
                return self::ok(['results' => $results, 'next' => null]);
            return false;
        };
        $up = self::reg($dir, $fetch)->upstreamFor('acme/app:latest', $digest);
        T::eq('2.0.0', $up['version'], 'an oversized map falls back to the image label');
        T::eq(null, self::cached($dir, 'regmap:docker.io/acme/app'),
            'nothing past the 128 KiB guard is stored');
        threeu_rrmdir($dir);
    }

    public static function testTheLineAndBuildAnswersComeFromTheSameMap(): void {
        $dir = threeu_tmpdir('reg-map-precise');
        $digest = 'sha256:' . str_repeat('6', 64);
        $heads = 0;
        $fetch = function (string $url, array $headers, string $method) use ($digest, &$heads) {
            if (str_contains($url, 'ghcr.io/token')) return self::ok(['token' => 't']);
            if (str_contains($url, '/v2/acme/app/tags/list'))
                return self::ok(['tags' => ['6.4.4', '6.4.4.10685-ls325']]);
            if ($method === 'HEAD') {
                $heads++;
                return ['body' => '', 'code' => 200,
                        'headers' => ['docker-content-digest' => $digest]];
            }
            return false;
        };
        $reg = self::reg($dir, $fetch);
        T::eq('6.4.4', $reg->versionForDigest('ghcr.io/acme/app:latest', $digest),
            'the line answer prefers the canonical release');
        T::eq('6.4.4.10685-ls325', $reg->versionForDigest('ghcr.io/acme/app:latest', $digest, true),
            'the escalated answer is the build tag from the same map');
        T::eq(2, $heads, 'the second question costs no further manifest reads');
        threeu_rrmdir($dir);
    }

    public static function testALinkThatIsNotRelNextIsNotTruncation(): void {
        $dir = threeu_tmpdir('reg-map-prev');
        $digest = 'sha256:' . str_repeat('7', 64);
        $fetch = function (string $url, array $headers, string $method) use ($digest) {
            if (str_contains($url, 'ghcr.io/token')) return self::ok(['token' => 't']);
            if (str_contains($url, '/v2/acme/app/tags/list'))
                return self::ok(['tags' => ['v1.1.0']],
                    ['link' => '</v2/acme/app/tags/list?last=x&n=100>; rel="prev"']);
            if ($method === 'HEAD')
                return ['body' => '', 'code' => 200, 'headers' => ['docker-content-digest' => $digest]];
            return false;
        };
        T::eq('v1.1.0', self::reg($dir, $fetch)->versionForDigest('ghcr.io/acme/app:latest', $digest),
            'a prev-only Link describes the page on hand, not a truncated list');
        T::ok(self::cached($dir, 'regmap:ghcr.io/acme/app') !== null,
            'a complete page with a prev Link is stored');
        threeu_rrmdir($dir);
    }

    public static function testAHeadWithoutADigestIsNotAnAnswer(): void {
        $dir = threeu_tmpdir('reg-map-nodigest');
        $digest = 'sha256:' . str_repeat('8', 64);
        $fetch = function (string $url, array $headers, string $method) {
            if (str_contains($url, 'ghcr.io/token')) return self::ok(['token' => 't']);
            if (str_contains($url, '/v2/acme/app/tags/list'))
                return self::ok(['tags' => ['v1.1.0']]);
            if ($method === 'HEAD') return ['body' => '', 'code' => 200, 'headers' => []];
            return false;
        };
        T::eq(null, self::reg($dir, $fetch)->versionForDigest('ghcr.io/acme/app:latest', $digest),
            'a HEAD that names no digest answers no version');
        T::eq(null, self::cached($dir, 'regmap:ghcr.io/acme/app'),
            'a scan whose every answer lacked a digest stores no map');
        threeu_rrmdir($dir);
    }

    public static function testATransportFailureIsUnreachableNotNoMatch(): void {
        $digest = 'sha256:' . str_repeat('9', 64);
        $dir = threeu_tmpdir('reg-map-down');
        $fetch = fn (string $url, array $headers, string $method) =>
            str_contains($url, 'ghcr.io/token') ? self::ok(['token' => 't']) : false;
        T::eq(null, self::reg($dir, $fetch)->versionForDigest('ghcr.io/acme/app:latest', $digest),
            'a dead tag-list transport answers no version');
        $entry = self::cached($dir, 'regmap:ghcr.io/acme/app');
        T::eq('unreachable', $entry['error'] ?? null,
            'the failure is cached as unreachable, not as a no-match');
        threeu_rrmdir($dir);

        $dir = threeu_tmpdir('reg-map-hub-down');
        $fetch = fn (string $url, array $headers, string $method) => false;
        T::eq(null, self::reg($dir, $fetch)->versionForDigest('acme/app:latest', $digest),
            'a dead Hub page 1 answers no version');
        T::eq('unreachable', self::cached($dir, 'regmap:docker.io/acme/app')['error'] ?? null,
            'a Hub transport failure is unreachable too');
        threeu_rrmdir($dir);
    }

    public static function testAPageCapWalkAnswersFromTheStoredMap(): void {
        $dir = threeu_tmpdir('reg-page-stored');
        $digest = 'sha256:' . str_repeat('a', 64);
        $oldAt = gmdate('c', time() - 200 * 3600);
        /* a ghcr repo whose walk never completes (every page answers a Link):
           the page cap closes it, and the stored map still names the digest's
           tag. The walk is no refresh, so nothing is written. */
        file_put_contents($dir . '/cache.json', json_encode([
            'regmap:ghcr.io/acme/app' => [
                'fetchedAt' => $oldAt, 'ttlHours' => 168,
                'map' => ['v1.1.0' => $digest],
            ],
        ]));
        $lists = 0;
        $heads = 0;
        $fetch = function (string $url, array $headers, string $method) use (&$lists, &$heads) {
            if (str_contains($url, 'ghcr.io/token')) return self::ok(['token' => 't']);
            if (str_contains($url, '/v2/acme/app/tags/list')) {
                $lists++;
                return self::ok(['tags' => ['v1.1.0']],
                    ['link' => '</v2/acme/app/tags/list?last=v1.1.0&n=100>; rel="next"']);
            }
            if ($method === 'HEAD') $heads++;
            return false;
        };
        T::eq('v1.1.0', self::reg($dir, $fetch)->versionForDigest('ghcr.io/acme/app:latest', $digest),
            'a page-cap walk answers from the stored map');
        T::eq(0, $heads, 'the stored map answers with no manifest HEAD');
        T::eq(5, $lists, 'the walk reads up to the page cap, never past it');
        $entry = self::cached($dir, 'regmap:ghcr.io/acme/app');
        T::eq($oldAt, $entry['fetchedAt'] ?? null, 'answering from the map writes nothing');
        T::eq(['v1.1.0' => $digest], $entry['map'] ?? null, 'the stored facts are untouched');
        threeu_rrmdir($dir);
    }

    public static function testAThrottledScanStopsAfterThreeRetries(): void {
        $dir = threeu_tmpdir('reg-scan-budget');
        $digest = 'sha256:' . str_repeat('b', 64);
        $tags = ['v1.1.0', 'v1.2.0', 'v1.3.0', 'v1.4.0', 'v1.5.0', 'v1.6.0'];
        $heads = 0;
        $fetch = function (string $url, array $headers, string $method) use ($tags, &$heads) {
            if (str_contains($url, 'ghcr.io/token')) return self::ok(['token' => 't']);
            if (str_contains($url, '/v2/acme/app/tags/list')) return self::ok(['tags' => $tags]);
            if ($method === 'HEAD') {
                $heads++;
                return ['body' => '', 'code' => 429, 'headers' => []];
            }
            return false;
        };
        T::eq(null, self::reg($dir, $fetch)->versionForDigest('ghcr.io/acme/app:latest', $digest),
            'a scan where every HEAD is throttled degrades instead of stalling');
        T::eq(9, $heads, 'six candidates are asked once each plus three retries in all');
        T::eq(null, self::cached($dir, 'regmap:ghcr.io/acme/app'), 'the throttled scan stores nothing');
        threeu_rrmdir($dir);
    }

    /** A tag-to-digest map whose stored entry serialises to at least $bytes. */
    private static function mapOfSize(int $bytes): array {
        $map = [];
        for ($i = 0; ; $i++) {
            $map['v1.0.' . $i . '-' . str_repeat('a', 30)] = 'sha256:' . str_repeat('b', 64);
            $entry = ['fetchedAt' => threeu_now_iso(), 'ttlHours' => 168, 'map' => (object)$map];
            if (strlen(json_encode($entry)) >= $bytes) return $map;
        }
    }

    /** A Hub lookup over a stub that answers one complete page of $map. */
    private static function lookupWithMap(string $dir, array $map): ?string {
        $results = [];
        foreach ($map as $tag => $digest) $results[] = ['name' => (string)$tag, 'digest' => $digest];
        $fetch = fn (string $url, array $headers, string $method) =>
            str_contains($url, 'hub.docker.com')
                ? self::ok(['results' => $results, 'next' => null]) : false;
        return self::reg($dir, $fetch)->versionForDigest('acme/app:latest', 'sha256:none');
    }

    public static function testTheMapGuardIs128KiB(): void {
        /* the old 32 KiB guard was measured on whole Hub walks while the
           code's own 20-page window runs 93 KB (grafana) and 94 KB
           (portainer): those maps could never store and were re-walked on
           every check. One just under 128 KiB must store, one over must not. */
        $dir = threeu_tmpdir('reg-map-under');
        $under = self::mapOfSize(130000);
        T::eq(null, self::lookupWithMap($dir, $under),
            'the asked digest is absent from the under-limit map');
        $entry = self::cached($dir, 'regmap:docker.io/acme/app');
        T::ok($entry !== null, 'a map just under 128 KiB is stored');
        T::eq(count($under), count((array)($entry['map'] ?? [])), 'every tag of it is kept');
        threeu_rrmdir($dir);

        $dir = threeu_tmpdir('reg-map-over');
        $over = self::mapOfSize(133000);
        T::eq(null, self::lookupWithMap($dir, $over), 'a map over 128 KiB answers nothing');
        T::eq(null, self::cached($dir, 'regmap:docker.io/acme/app'),
            'and a map over 128 KiB is not stored');
        threeu_rrmdir($dir);
    }

    public static function testANumericTagMapRoundTripsFromTheStore(): void {
        $dir = threeu_tmpdir('reg-map-numeric');
        $digest = 'sha256:' . str_repeat('e', 64);
        $fetch = function (string $url, array $headers, string $method) use ($digest) {
            if (str_contains($url, 'hub.docker.com/v2/repositories/photoprism/photoprism/tags'))
                return self::ok(['results' => [
                    ['name' => '261029', 'digest' => $digest],
                    ['name' => '261007', 'digest' => 'sha256:older'],
                ], 'next' => null]);
            return false;
        };
        T::eq('261029', self::reg($dir, $fetch)->versionForDigest('photoprism/photoprism:latest', $digest),
            'a photoprism numeric tag answers the reverse lookup');
        $raw = (string)file_get_contents($dir . '/cache.json');
        $stored = json_decode($raw)->{'regmap:docker.io/photoprism/photoprism'}->map ?? null;
        T::ok(is_object($stored), 'the map is stored as a JSON object, never a list');
        T::eq($digest, is_object($stored) ? ($stored->{'261029'} ?? null) : null,
            'so a numeric tag keeps its name');
        /* a fresh instance reads the entry back and answers from it */
        $warm = self::reg($dir, fn () => false);
        T::eq('261029', $warm->versionForDigest('photoprism/photoprism:latest', $digest),
            'the stored map round-trips to the same answer');
        threeu_rrmdir($dir);
    }

    /**
     * Docker Hub answers 401 to a token request that carried the saved credential
     * (mistyped, revoked or wrong username): one warning, then the same run asks
     * anonymously and later repos send no credential.
     */
    public static function testADockerhub401DropsTheCredentialWithOneWarning(): void {
        $dir = threeu_tmpdir('reg401');
        $tok = 'TESTTOKEN0123';
        $seen = [];
        $fetch = function (string $url, array $headers, string $method) use (&$seen) {
            $seen[] = [$url, $headers];
            if (str_contains($url, 'auth.docker.io/token')) {
                return $headers
                    ? ['body' => '{"details":"incorrect auth"}', 'code' => 401, 'headers' => []]
                    : self::ok(['token' => 'anon']);
            }
            if (str_contains($url, '/manifests/')) {
                return self::ok(['config' => ['digest' => 'sha256:cfg']], ['docker-content-digest' => 'sha256:' . str_repeat('a', 64)]);
            }
            return self::ok([]);
        };
        $cache = new Changelog(['stateDir' => $dir, 'cacheFile' => $dir . '/cache.json']);
        $reg = new Registry($cache, $fetch, null, $tok, 'tester');
        ob_start();
        $a = $reg->manifestDigest('acme/app:latest');
        $b = $reg->manifestDigest('acme/other:latest');
        $out = (string)ob_get_clean();
        T::eq('sha256:' . str_repeat('a', 64), $a, 'the lookup still answers, read with an anonymous token');
        T::eq($a, $b, 'later repos in the same run still read anonymously');
        T::eq([true, false], [$reg->dockerhubRejected(), $reg->dockerhubCredentialOk()],
            'the registry reports the refusal and no accepted credential');

        $auth = array_values(array_filter($seen, fn ($s) => str_contains($s[0], 'auth.docker.io/token')));
        T::eq(3, count($auth), 'one refused request, then one anonymous request per repo');
        T::ok(str_starts_with($auth[0][1][0] ?? '', 'Authorization: Basic '), 'the first token request carried the credential');
        T::eq([], $auth[1][1], 'the retry carries no credential');
        T::eq([], $auth[2][1], 'no later token request carries it either');

        $warn = array_values(array_filter(T::logLines($out), fn ($l) => $l['level'] === 'warn'));
        T::eq(1, count($warn), 'one warning for the whole run, not one per repo');
        T::ok(str_contains($warn[0]['msg'] ?? '', 'Docker Hub rejected the saved API token (HTTP 401: mistyped, expired, revoked, or wrong username). Reading images anonymously.'),
            'it names the credential as the cause and says the run reads anonymously');
        T::ok(!str_contains($out, $tok), 'the log never holds the token');
        threeu_rrmdir($dir);
    }
}
