<?php
/**
 * CodebergTest — Codeberg as an image registry and as a release-notes source.
 * Codeberg runs Forgejo: its registry speaks the standard token flow, and its
 * API answers GitHub's release shapes under /api/v1 with `limit` for the page
 * size. Every request goes through a stub, so nothing leaves the machine.
 */
final class CodebergTest {
    private const API = 'https://codeberg.org/api/v1/repos/forgejo/forgejo';

    private static function changelog(string $dir, callable $fetch): Changelog {
        return new Changelog(['cacheFile' => $dir . '/cache.json', 'stateDir' => $dir,
                              'tmpPlugins' => $dir . '/tmp-plugins'], $fetch);
    }

    private static function json($doc, int $code = 200, array $headers = []): array {
        return ['body' => json_encode($doc), 'code' => $code, 'headers' => $headers];
    }

    private static function release(string $tag, string $body, string $at): array {
        return ['tag_name' => $tag, 'body' => $body, 'published_at' => $at,
                'html_url' => 'https://codeberg.org/forgejo/forgejo/releases/tag/' . $tag,
                'prerelease' => false, 'draft' => false];
    }

    public static function testCodebergUrlsResolveToACodebergRepo(): void {
        T::eq('codeberg.org/forgejo/forgejo', Changelog::repoSlug('https://codeberg.org/forgejo/forgejo'),
            'a Codeberg URL names a Codeberg repo');
        T::eq('codeberg.org/forgejo/forgejo', Changelog::repoSlug('https://codeberg.org/forgejo/forgejo.git'),
            'and drops .git');
        T::eq('codeberg.org/forgejo/forgejo', Changelog::repoSlug('codeberg.org/forgejo/forgejo'),
            'a bare key reads back as itself');
        T::eq('influxdata/telegraf', Changelog::repoSlug('https://github.com/influxdata/telegraf'),
            'a GitHub URL keeps its owner/repo key');
        T::eq(null, Changelog::repoSlug('https://codeberg.org/forgejo'), 'an owner page is no repo');
        T::eq('codeberg.org/forgejo/forgejo', Changelog::containerRepo([
            'imageSourceRepo' => 'https://codeberg.org/forgejo/forgejo',
            'projectUrl' => 'https://github.com/other/thing']),
            'a Codeberg source label wins like a GitHub one');

        $f = Changelog::forge('codeberg.org/forgejo/forgejo');
        T::eq(self::API, $f['api'], 'its API is Codeberg\'s Forgejo API');
        T::eq('limit', $f['page'], 'which names the page size `limit`');
        T::eq('codeberg-releases', $f['source'], 'and the notes say where they came from');
        T::eq('https://api.github.com/repos/influxdata/telegraf', Changelog::forge('influxdata/telegraf')['api'],
            'a GitHub repo still reads GitHub\'s API');

        T::eq('https://codeberg.org/acme/plugin',
            Inventory::repoFromUrl('https://codeberg.org/acme/plugin/raw/branch/main/plugin.plg'),
            'a plugin served from Codeberg names its repo');
        T::eq('https://codeberg.org/acme/plugin',
            Inventory::repoFromUrl('https://codeberg.org/acme/plugin/releases/download/2026.01.01/plugin.plg'),
            'from a release asset too');
    }

    /** The row's notes come from Codeberg's release list, matched like GitHub's. */
    public static function testAContainerReadsItsCodebergRelease(): void {
        $dir = threeu_tmpdir('codeberg-notes');
        $seen = [];
        $list = [self::release('v17.0.2', 'newest notes', '2026-11-18T19:33:02+01:00'),
                 self::release('v17.0.1', 'older notes', '2026-11-01T10:00:00+01:00')];
        $c = self::changelog($dir, function (string $url) use (&$seen, $list) {
            $seen[] = $url;
            if ($url === self::API . '/releases?limit=10') return self::json($list);
            return false;
        });
        $doc = $c->forContainer(['imageSourceRepo' => 'https://codeberg.org/forgejo/forgejo',
                                 'upstreamVersion' => '17.0.2']);
        T::eq('v17.0.2', $doc['tag'] ?? null, 'the recorded version finds its release');
        T::eq('newest notes', $doc['text'] ?? null, 'with its notes');
        T::eq('codeberg-releases', $doc['source'] ?? null, 'labelled as Codeberg releases');
        T::eq('https://codeberg.org/forgejo/forgejo/releases/tag/v17.0.2', $doc['url'] ?? null,
            'linking the release page');
        T::eq('v17.0.1', $doc['previous'][0]['tag'] ?? null, 'the earlier release is listed too');
        T::eq([self::API . '/releases?limit=10'], $seen, 'one Codeberg request, and none to GitHub');
        threeu_rrmdir($dir);
    }

    /** Tags, commits, and the latest release use Forgejo's paths. */
    public static function testTagAndCommitReadsUseForgejoPaths(): void {
        $dir = threeu_tmpdir('codeberg-paths');
        $seen = [];
        $c = self::changelog($dir, function (string $url) use (&$seen) {
            $seen[] = $url;
            if ($url === self::API . '/tags?limit=100') {
                return self::json([['name' => 'v17.0.2', 'commit' => ['sha' => 'eea4b0052f24']]]);
            }
            if ($url === self::API . '/releases/latest') return self::json(self::release('v17.0.2', '', 'x'));
            if ($url === self::API . '/git/commits/v17.0.2') {
                return self::json(['commit' => ['message' => "Release v17.0.2\n\nbody"]]);
            }
            return false;
        });
        T::eq(['v17.0.2'], $c->tagsForCommit('codeberg.org/forgejo/forgejo', 'eea4b00'),
            'the tag list maps a build\'s commit to its tag');
        ob_start();  // the unstubbed release list is narrated as unreachable
        $doc = $c->forContainer(['imageSourceRepo' => 'https://codeberg.org/forgejo/forgejo']);
        ob_end_clean();
        T::eq("v17.0.2\n\nRelease v17.0.2", $doc['text'] ?? null,
            'an empty latest release shows its tag and commit subject');
        T::ok(in_array(self::API . '/git/commits/v17.0.2', $seen, true),
            'the commit is read under git/commits/, which takes a tag');
        T::eq([], array_values(array_filter($seen, fn ($u) => str_contains($u, 'github'))),
            'nothing is asked of GitHub');
        threeu_rrmdir($dir);
    }

    /** A rate limit stops requests to the host that sent it, not to the other forge. */
    public static function testARateLimitStopsOnlyItsOwnForge(): void {
        $dir = threeu_tmpdir('codeberg-halt');
        $seen = [];
        $c = self::changelog($dir, function (string $url) use (&$seen) {
            $seen[] = $url;
            if (str_contains($url, 'api.github.com')) return ['body' => '', 'code' => 429, 'headers' => []];
            if ($url === self::API . '/releases?limit=10') {
                return self::json([self::release('v17.0.2', 'notes', '2026-11-18T19:33:02+01:00')]);
            }
            return false;
        });
        ob_start();
        T::eq(null, $c->ghList('acme/thing'), 'GitHub\'s 429 gives no list');
        $out = (string)ob_get_clean();
        T::eq('GitHub', $c->failureForge(), 'and the failure names GitHub');
        T::ok(str_contains($out, 'github: rate limited'), 'the log line names GitHub');
        T::ok($c->ghList('codeberg.org/forgejo/forgejo') !== null, 'Codeberg is still read');

        $dir2 = threeu_tmpdir('codeberg-429');
        $c2 = self::changelog($dir2, fn () => ['body' => '', 'code' => 429, 'headers' => []]);
        ob_start();
        $c2->ghList('codeberg.org/forgejo/forgejo');
        $out2 = (string)ob_get_clean();
        T::eq('Codeberg', $c2->failureForge(), 'a Codeberg 429 names Codeberg');
        T::ok(str_contains($out2, 'codeberg: rate limited') && !str_contains($out2, 'GitHub token'),
            'and its log line does not point at the GitHub token');
        threeu_rrmdir($dir);
        threeu_rrmdir($dir2);
    }

    /** Codeberg's registry: an anonymous pull token, then the standard v2 API. */
    public static function testCodebergIsAnImageRegistry(): void {
        T::eq('https://codeberg.org', Registry::registryBase('codeberg.org'), 'the registry is codeberg.org');
        T::eq('https://codeberg.org/v2/token?service=container_registry&scope=repository:forgejo/forgejo:pull',
            Registry::tokenUrl('codeberg.org', 'forgejo/forgejo'), 'with its own token realm');

        $dir = threeu_tmpdir('codeberg-reg');
        $seen = [];
        $fetch = function (string $url, array $headers) use (&$seen) {
            $seen[] = $url;
            if (str_contains($url, '/v2/token')) return self::json(['token' => 'tok']);
            if (str_contains($url, '/manifests/')) return self::json(['config' => ['digest' => 'sha256:cfg']]);
            return self::json(['created' => '2026-11-18T00:00:00Z', 'config' => ['Labels' => []]]);
        };
        $reg = new Registry(new Changelog(['stateDir' => $dir, 'cacheFile' => $dir . '/cache.json']), $fetch);
        $up = $reg->upstreamFor('codeberg.org/forgejo/forgejo:17.0.2', 'sha256:idx');
        T::eq('17.0.2', $up['version'], 'a version tag is the upstream version');
        T::eq('2026-11-18T00:00:00Z', $up['created'], 'and the config gives the build date');
        T::ok(in_array('https://codeberg.org/v2/forgejo/forgejo/manifests/sha256:idx', $seen, true),
            'read from Codeberg\'s registry by the row\'s digest');
        threeu_rrmdir($dir);
    }

    /** Codeberg reports its budget as `ratelimit: "policy";r=N;t=S`. */
    public static function testCodebergsBudgetHeaderStopsTheRun(): void {
        $dir = threeu_tmpdir('codeberg-budget');
        $seen = [];
        $fetch = function (string $url) use (&$seen) {
            $seen[] = $url;
            if (str_contains($url, '/v2/token')) return self::json(['token' => 'tok']);
            return self::json(['config' => ['digest' => 'sha256:cfg']], 200,
                ['ratelimit-policy' => '"baseline";q=2000;w=600', 'ratelimit' => '"baseline";r=12;t=600']);
        };
        $reg = new Registry(new Changelog(['stateDir' => $dir, 'cacheFile' => $dir . '/cache.json']), $fetch);
        ob_start();
        $reg->upstreamFor('codeberg.org/acme/app:latest', 'sha256:idx');
        $out = (string)ob_get_clean();
        T::ok(str_contains($out, 'codeberg.org reports 12 requests left'), 'the low budget is read and logged');
        $after = count($seen);
        $reg->upstreamFor('codeberg.org/acme/other:latest', 'sha256:idx2');
        T::eq($after, count($seen), 'and no request leaves the server after it');
        threeu_rrmdir($dir);
    }

    public static function testTheRowLinksCodebergsPackagePage(): void {
        $link = threeu_registry_link('codeberg.org/forgejo/forgejo:17');
        T::eq('https://codeberg.org/forgejo/-/packages/container/forgejo', $link['url'] ?? null,
            'a Codeberg image links its package page');
        T::eq('Codeberg: open the package page', $link['title'] ?? null, 'and says where it goes');
        T::eq('codeberg', $link['glyph'] ?? null, 'wearing Codeberg\'s own mark');
        T::eq('https://codeberg.org/acme/-/packages/container/team%2Fapp',
            threeu_registry_link('codeberg.org/acme/team/app:1')['url'] ?? null,
            'a nested name is one package name after the owner');
    }
}
