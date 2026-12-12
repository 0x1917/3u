<?php
/** ChangelogParseTest. */
final class ChangelogParseTest {
    private static function changelog(array $fetchMap = [], ?string &$requested = null): Changelog {
        $dir = threeu_tmpdir('changelog');
        return new Changelog(['cacheFile' => $dir . '/cache.json',
                               'stateDir' => $dir,
                               'tmpPlugins' => $dir . '/tmp-plugins'],
            function (string $url) use ($fetchMap, &$requested) {
                $requested = $url;
                if (!array_key_exists($url, $fetchMap)) return false;
                $v = $fetchMap[$url];
                return ['body' => $v, 'code' => 200];
            });
    }

    public static function testPlgChangesMultiSection(): void {
        $raw = (string)file_get_contents(__DIR__ . '/fixtures/plg-sample.txt');
        $attrs = Inventory::plgAttrsFromString($raw);
        T::eq('2026.10.05', $attrs['version'], 'version attr parsed');
        T::eq('6.3.3', $attrs['min'], 'min attr parsed');
        T::eq('https://raw.githubusercontent.com/Squidly271/user.scripts/master/plugins/user.scripts.plg', $attrs['pluginURL'], 'entities expanded');
        $changes = $attrs['changes'];
        T::ok(str_contains($changes, '###2026.10.05'), 'newest section present');
        T::ok(str_contains($changes, '###2026.09.21'), 'older section present (never empty-truncated)');
        T::ok(str_contains($changes, 'rewritten cron editor'), 'body text preserved');
        // broken XML → null, never an exception
        T::eq(null, Inventory::plgAttrsFromString('<PLUGIN name="x"><<broken'), 'malformed plg → null');
    }

    public static function testTagSpellings(): void {
        /* the two disagreements 3U has seen: the v prefix and a dropped patch */
        T::eq(['8.39', 'v8.39', '8.39.0', 'v8.39.0'], Changelog::tagSpellings('8.39'),
            'a two-field semver probes both spellings, then each with one .0');
        T::eq(['v8.39', '8.39', 'v8.39.0', '8.39.0'], Changelog::tagSpellings('v8.39'),
            'the same set when the tag carries the v');
        T::eq(['1.2.3', 'v1.2.3'], Changelog::tagSpellings('1.2.3'),
            'a full semver has no missing field — no append');
        /* ...and nothing else does */
        T::eq(['latest', 'vlatest'], Changelog::tagSpellings('latest'),
            'a word gains only the v twin');
        T::eq(['version-4.0.20.3014'], Changelog::tagSpellings('version-4.0.20.3014'),
            'a word prefix has no v to toggle: no `ersion-…` spelling is generated');
        T::eq(['v2.7.6-amd64', '2.7.6-amd64'], Changelog::tagSpellings('v2.7.6-amd64'),
            'a real v prefix still toggles');
        T::eq(['18', 'v18', '18.0.0', '18.0', 'v18.0.0', 'v18.0'], Changelog::tagSpellings('18'),
            'a single number gets both missing fields, most complete first');
        T::eq(['0.60.471.0', 'v0.60.471.0'], Changelog::tagSpellings('0.60.471.0'),
            'four fields are not semver — no append');
        T::eq(['1.2.3-rc1', 'v1.2.3-rc1'], Changelog::tagSpellings('1.2.3-rc1'),
            'a prerelease suffix is not the core — no append');
        T::eq(['2026-10-31', 'v2026-10-31'], Changelog::tagSpellings('2026-10-31'),
            'a date is not a semver core — no append');
        T::eq([], Changelog::tagSpellings(''), 'empty yields nothing');
    }

    /**
     * The release a container's changelog shows is found by the build first:
     * the image's revision label is the commit a tag points at, then its own
     * version label is a tag, and only then is the row's tag matched by
     * spelling, where a build number must agree. The shape is baikal's
     * (ghcr.io/aalmenar/baikal): registry tags carry an `-nginx` twin the
     * GitHub releases do not.
     */
    public static function testTheBuildNamesItsRelease(): void {
        $sha = ['0.13.0-r4' => 'ed1378dc1d803c4d5193d1b12c774a9edd9c0766',
                '0.13.0-r3' => 'a31f055a9cbdab122fd7f2f0d8b2f9808b07765a',
                '0.13.0-r2' => '2b1b2c3d4e5f60718293a4b5c6d7e8f901234567',
                '0.13.0'    => '9f8e7d6c5b4a39281706f5e4d3c2b1a098765432'];
        $tagCalls = 0;
        $fetch = function (string $url) use ($sha, &$tagCalls) {
            if (str_contains($url, '/releases?per_page=')) {
                $list = [];
                foreach (array_keys($sha) as $t) {
                    $list[] = ['tag_name' => $t, 'published_at' => '2026-11-19T00:00:00Z',
                               'html_url' => "https://github.com/aalmenar/baikal-docker/releases/tag/$t",
                               'body' => "notes for $t", 'prerelease' => false, 'draft' => false];
                }
                return ['body' => json_encode($list), 'code' => 200];
            }
            if (str_contains($url, '/tags?per_page=100')) {
                $tagCalls++;
                $tags = [];
                foreach ($sha as $t => $s) $tags[] = ['name' => $t, 'commit' => ['sha' => $s]];
                return ['body' => json_encode($tags), 'code' => 200];
            }
            return ['body' => '{"message":"Not Found"}', 'code' => 404];
        };
        $dir = threeu_tmpdir('ctrbuild');
        $c = new Changelog(['cacheFile' => $dir . '/cache.json', 'stateDir' => $dir], $fetch);
        $row = fn (array $f) => $f + ['name' => 'baikal', 'imageSourceRepo' => 'https://github.com/aalmenar/baikal-docker'];

        $doc = $c->forContainer($row(['upstreamVersion' => '0.13.0-r4-nginx',
            'upstreamRevision' => 'a31f055a9cbdab122fd7f2f0d8b2f9808b07765a']));
        T::eq('0.13.0-r3', $doc['tag'] ?? null, 'the revision names the release, whatever the row tag says');
        T::ok(!isset($doc['fallback']), 'and it is a match, not a stand-in');
        T::eq('0.13.0-r3', ($c->forContainer($row(['upstreamVersion' => '0.13.0',
            'upstreamRevision' => 'a31f055a9cbd'])))['tag'] ?? null, 'an abbreviated revision matches too');
        T::eq(1, $tagCalls, 'the tag list is read once and cached');

        T::eq('0.13.0-r2', ($c->forContainer($row(['upstreamVersion' => '0.13.0',
            'upstreamLabel' => '0.13.0-r2'])))['tag'] ?? null, 'with no revision the version label is the tag');

        T::eq('0.13.0-r3', ($c->forContainer($row(['upstreamVersion' => '0.13.0-r3-nginx'])))['tag'] ?? null,
            'with neither, the spelling match keeps the build: r3, not the newer r4');
        $miss = $c->forContainer($row(['upstreamVersion' => '0.13.0-r9-nginx']));
        T::eq('newest-release', $miss['fallback'] ?? null, 'a build GitHub has no release for is a stand-in');
        T::eq('0.13.0-r9-nginx', $miss['wanted'] ?? null, 'and the dialog names what it looked for');

        $c->forContainer($row(['upstreamVersion' => '0.13.0',
            'upstreamRevision' => '0000000000000000000000000000000000000000']));
        T::eq(1, $tagCalls, 'an untagged commit does not refetch the tag list on every click');
        T::eq(['4'], Version::suffixNumbers('0.13.0-r4-nginx'), 'the build number after the core');
        T::eq([], Version::suffixNumbers('version-4.0.20.3014'), 'a prefix names no build');
        T::eq(['325'], Version::suffixNumbers('6.4.4.10685-ls325'), 'a LinuxServer build');
        T::eq(['5'], Version::suffixNumbers('2.0.0+build.5'), 'semver build metadata');
        T::eq([], Version::suffixNumbers('v2.7.6-amd64'), 'an architecture is a variant, not a build');
        T::eq([], Version::suffixNumbers('1.2.3-alpine3.19'), 'so is a base image with its own version');
        threeu_rrmdir($dir);
    }

    public static function testMissingTagFallsBackToLatest(): void {
        $dir = threeu_tmpdir('ctrfallback');
        /* the gotenberg shape: the registry tag is 8.39, the GitHub release
           tag is v8.39.0 — every probe for the row's tag 404s while releases/latest
           carries the notes */
        $requested = [];
        $fetch = function (string $url) use (&$requested) {
            $requested[] = $url;
            if (str_contains($url, '/releases/tags/')) return ['body' => '{"message":"Not Found"}', 'code' => 404];
            if (str_contains($url, '/releases/latest'))
                return ['body' => json_encode(['tag_name' => 'v8.39.0',
                    'published_at' => '2026-10-20T00:00:00Z',
                    'html_url' => 'https://github.com/gotenberg/gotenberg/releases/tag/v8.39.0',
                    'body' => '## Security Fixes']), 'code' => 200];
            return false;
        };
        $c = new Changelog(['cacheFile' => $dir . '/cache.json', 'stateDir' => $dir], $fetch);
        $doc = $c->forContainer(['name' => 'gotenberg',
            'upstreamVersion' => '8.39',
            'imageSourceRepo' => 'https://github.com/gotenberg/gotenberg']);
        T::ok($doc !== null, 'a 404 on the recorded tag still yields a document');
        T::eq('github-releases', $doc['source'], 'from the latest release');
        T::eq('v8.39.0', $doc['tag'], 'and its own tag names what the dialog shows');
        T::ok(str_contains($doc['text'], 'Security Fixes'), 'notes delivered');
        $tags = array_values(array_filter($requested, fn ($u) => str_contains($u, '/releases/tags/')));
        T::eq(4, count($tags), 'all four spellings were tried before the fallback');
        T::eq('newest-release', $doc['fallback'] ?? null,
            'the document flags that these are not the recorded release notes');
        T::eq('8.39', $doc['wanted'] ?? null, 'and names the release that was asked for');
        $doc2 = $c->forContainer(['name' => 'gotenberg2', 'upstreamVersion' => '8.39',
            'imageSourceRepo' => 'https://github.com/gotenberg/gotenberg']);
        T::eq('v8.39.0', $doc2['tag'], 'the second call resolves the same release');
        threeu_rrmdir($dir);
    }

    public static function testTagLookupsAndTheOneSubstitution(): void {
        /* A tag that is not version-shaped is still an identity: a project can
           publish a release under any tag, so it gets a literal lookup before
           the row counts as unmatched. */
        $dir = threeu_tmpdir('ctrtag');
        $notes = json_encode(['tag_name' => 'management', 'published_at' => '2026-10-01T00:00:00Z',
            'html_url' => 'https://github.com/acme/app/releases/tag/management',
            'body' => '## Notes for management']);
        $asked = [];
        $fetch = function (string $url) use (&$asked, $notes) {
            $asked[] = $url;
            if (str_contains($url, 'releases/tags/')) return ['body' => $notes, 'code' => 200];
            if (str_contains($url, 'releases?per_page')) return ['body' => '[]', 'code' => 200];
            return false;
        };
        $c = new Changelog(['cacheFile' => $dir . '/cache.json', 'stateDir' => $dir], $fetch);
        $doc = $c->forContainer(['name' => 'tagrow', 'upstreamVersion' => 'management',
            'imageSourceRepo' => 'https://github.com/acme/app']);
        T::ok($doc !== null, 'a non-version tag still gets its own release notes');
        T::eq('management', $doc['tag'] ?? null, 'the tag it asked for is the tag it shows');
        T::eq(null, $doc['fallback'] ?? null, 'a hit is a hit: no substitution is announced');
        T::ok(str_contains((string)($doc['text'] ?? ''), 'Notes for management'), 'its notes are shown');
        $probed = array_values(array_filter($asked, fn ($u) => str_contains($u, 'releases/tags/')));
        T::eq(['https://api.github.com/repos/acme/app/releases/tags/management'], $probed,
            'one literal probe, no invented spellings for a word tag');
        threeu_rrmdir($dir);

        /* The digest token a rolling row carries names its tag in front of the
           colon; that tag is looked up like any other. */
        T::eq('latest', Changelog::wantedTag('latest:dbb309'), 'a digest token names its tag');
        T::eq('8.38', Changelog::wantedTag('8.38'), 'a version is its own identity');
        T::eq('', Changelog::wantedTag(''), 'nothing records nothing');

        /* A miss falls back to the newest published release, and says so. */
        $dir2 = threeu_tmpdir('ctrmiss');
        $fetch2 = function (string $url) {
            if (str_contains($url, 'releases/tags/')) return ['body' => '{}', 'code' => 404];
            if (str_contains($url, 'releases?per_page')) return ['body' => '[]', 'code' => 200];
            if (str_contains($url, 'releases/latest'))
                return ['body' => json_encode(['tag_name' => 'v9.0.0',
                    'published_at' => '2026-10-01T00:00:00Z',
                    'html_url' => 'https://github.com/acme/app/releases/tag/v9.0.0',
                    'body' => '## newest']), 'code' => 200];
            return false;
        };
        $c2 = new Changelog(['cacheFile' => $dir2 . '/cache.json', 'stateDir' => $dir2], $fetch2);
        $miss = $c2->forContainer(['name' => 'miss', 'upstreamVersion' => 'stable',
            'imageSourceRepo' => 'https://github.com/acme/app']);
        T::eq('v9.0.0', $miss['tag'] ?? null, 'the newest release stands in');
        T::eq('newest-release', $miss['fallback'] ?? null, 'and the document flags the substitution');
        T::eq('stable', $miss['wanted'] ?? null, 'naming the identity it could not find');
        threeu_rrmdir($dir2);
    }

    /**
     * A release whose body is empty is not a blank page on GitHub: the header
     * renders the tag and the tagged commit's subject. That is the text the
     * reader sees, so it is the text a stand-in shows before anything is
     * substituted for it (binhex's automated "manual release").
     */
    public static function testAnEmptyBodyFallsBackToTheCommitSubject(): void {
        $dir = threeu_tmpdir('ctrcommit');
        $tag = 'abc123-02';
        $asked = [];
        $fetch = function (string $url) use (&$asked, $tag) {
            $asked[] = $url;
            if (str_contains($url, 'releases?per_page'))
                return ['body' => json_encode([
                    ['tag_name' => $tag, 'published_at' => '2026-09-27T22:12:23Z',
                     'body' => '', 'html_url' => 'u2', 'prerelease' => false, 'draft' => false],
                ]), 'code' => 200];
            if (str_contains($url, 'releases/tags/')) return ['body' => '{}', 'code' => 404];
            if (str_contains($url, 'releases/latest'))
                return ['body' => json_encode(['tag_name' => $tag,
                    'published_at' => '2026-09-27T22:12:23Z', 'body' => '', 'html_url' => 'u2']),
                    'code' => 200];
            if (str_contains($url, '/commits/'))
                return ['body' => json_encode(['commit' => ['message' =>
                    "Patch crafty-4 source to support symlinks\n\nSigned-off-by: x"]]), 'code' => 200];
            return false;
        };
        $c = new Changelog(['cacheFile' => $dir . '/cache.json', 'stateDir' => $dir], $fetch);
        $doc = $c->forContainer(['name' => 'crafty', 'upstreamVersion' => 'latest:27a3c0',
            'imageSourceRepo' => 'https://github.com/binhex/arch-crafty-4']);
        T::ok($doc !== null, 'the row yields a document');
        T::eq($tag, $doc['tag'] ?? null, 'the newest release stays the one on screen');
        T::eq($tag . "\n\nPatch crafty-4 source to support symlinks", $doc['text'] ?? null,
            'its text is what the release page shows: tag and commit subject');
        T::eq('newest-release', $doc['fallback'] ?? null, 'still announced as the substitution');
        T::ok(!isset($doc['reason']), 'and it is not reported as having no notes');
        $hit = array_values(array_filter($asked, fn ($u) => str_contains($u, '/commits/')));
        T::eq(['https://api.github.com/repos/binhex/arch-crafty-4/commits/' . $tag], $hit,
            'one commit read, for the release on screen');
        threeu_rrmdir($dir);
    }

    public static function testTheStandInIsAReleaseThatPublishesNotes(): void {
        /* The reported shape: a packaging repository (binhex/arch-crafty-4)
           publishes automated releases whose bodies are empty, while older
           releases carry text, and the row's own identity ("latest") is not a
           release at all. The newest release is then an empty stand-in: the
           dialog would promise "the most recent changelog" and show nothing.
           The stand-in is the newest stable release that actually publishes. */
        $dir = threeu_tmpdir('ctrnotes');
        $fetch = function (string $url) {
            if (str_contains($url, 'releases?per_page'))
                return ['body' => json_encode([
                    ['tag_name' => 'abc123-02', 'published_at' => '2026-09-27T22:12:23Z',
                     'body' => '', 'html_url' => 'u2', 'prerelease' => false, 'draft' => false],
                    ['tag_name' => 'abc123-01', 'published_at' => '2026-09-16T22:46:56Z',
                     'body' => 'abc123-01', 'html_url' => 'u1', 'prerelease' => false, 'draft' => false],
                ]), 'code' => 200];
            if (str_contains($url, 'releases/tags/')) return ['body' => '{}', 'code' => 404];
            if (str_contains($url, 'releases/latest'))
                return ['body' => json_encode(['tag_name' => 'abc123-02',
                    'published_at' => '2026-09-27T22:12:23Z', 'body' => '', 'html_url' => 'u2']),
                    'code' => 200];
            return false;
        };
        $c = new Changelog(['cacheFile' => $dir . '/cache.json', 'stateDir' => $dir], $fetch);
        $doc = $c->forContainer(['name' => 'crafty', 'upstreamVersion' => 'latest:27a3c0',
            'imageSourceRepo' => 'https://github.com/binhex/arch-crafty-4']);
        T::ok($doc !== null, 'the row still yields a document');
        T::eq('abc123-01', $doc['tag'] ?? null, 'the stand-in is the release that publishes notes');
        T::eq('abc123-01', $doc['text'] ?? null, 'and its body is the text');
        T::eq('newest-release', $doc['fallback'] ?? null, 'still announced as the substitution');
        T::eq('latest', $doc['wanted'] ?? null, 'with the identity it looked for');
        threeu_rrmdir($dir);
    }

    /** A repository where NO release publishes a body keeps the newest one. */
    public static function testAStandInWithNoNotesAnywhereStaysTheNewest(): void {
        $dir = threeu_tmpdir('ctrnonotesall');
        $fetch = function (string $url) {
            if (str_contains($url, 'releases?per_page'))
                return ['body' => json_encode([
                    ['tag_name' => 'x-02', 'published_at' => '2026-09-27T00:00:00Z',
                     'body' => '', 'html_url' => 'u2'],
                    ['tag_name' => 'x-01', 'published_at' => '2026-09-16T00:00:00Z',
                     'body' => '  ', 'html_url' => 'u1'],
                ]), 'code' => 200];
            if (str_contains($url, 'releases/latest'))
                return ['body' => json_encode(['tag_name' => 'x-02',
                    'published_at' => '2026-09-27T00:00:00Z', 'body' => '', 'html_url' => 'u2']),
                    'code' => 200];
            if (str_contains($url, 'releases/tags/')) return ['body' => '{}', 'code' => 404];
            return false;
        };
        $c = new Changelog(['cacheFile' => $dir . '/cache.json', 'stateDir' => $dir], $fetch);
        $doc = $c->forContainer(['name' => 'quiet2', 'upstreamVersion' => 'latest',
            'imageSourceRepo' => 'https://github.com/acme/quiet']);
        T::eq('x-02', $doc['tag'] ?? null, 'with nothing to show anywhere, the newest release stands');
        T::eq('nonotes', $doc['reason'] ?? null, 'and the dialog says it publishes no notes');
        threeu_rrmdir($dir);
    }

    public static function testAMatchedReleaseWithNoBodyIsTheAnswer(): void {
        /* The row asks for 8.38; the release exists and publishes no notes. The
           newest release (8.39) has notes, and the old code swapped them in
           silently. That is forbidden: an empty release IS the changelog for
           that version, and the dialog says which release is empty. */
        $dir = threeu_tmpdir('ctrnonotes');
        $fetch = function (string $url) {
            if (str_contains($url, 'releases?per_page'))
                return ['body' => json_encode([
                    ['tag_name' => 'v8.39.0', 'published_at' => '2026-10-20T00:00:00Z',
                     'body' => '## notes for 8.39', 'html_url' => 'u39'],
                    ['tag_name' => 'v8.38.0', 'published_at' => '2026-10-01T00:00:00Z',
                     'body' => '', 'html_url' => 'u38'],
                ]), 'code' => 200];
            if (str_contains($url, 'releases/tags/'))
                return ['body' => json_encode(['tag_name' => 'v8.38.0',
                    'published_at' => '2026-10-01T00:00:00Z', 'body' => '', 'html_url' => 'u38']), 'code' => 200];
            if (str_contains($url, 'releases/latest'))
                return ['body' => json_encode(['tag_name' => 'v8.39.0',
                    'published_at' => '2026-10-20T00:00:00Z', 'body' => '## notes for 8.39',
                    'html_url' => 'u39']), 'code' => 200];
            return false;
        };
        $c = new Changelog(['cacheFile' => $dir . '/cache.json', 'stateDir' => $dir], $fetch);
        $doc = $c->forContainer(['name' => 'quiet', 'upstreamVersion' => '8.38',
            'imageSourceRepo' => 'https://github.com/acme/app']);
        T::ok($doc !== null, 'the matched release still yields a document');
        T::eq('v8.38.0', $doc['tag'] ?? null, 'the tag the row asked for, not the newest one');
        T::eq('', $doc['text'] ?? null, 'with its own empty body: no substituted notes');
        T::eq('nonotes', $doc['reason'] ?? null, 'the dialog is told the release has no notes');
        T::eq(null, $doc['fallback'] ?? null, 'and no substitution is claimed');
        threeu_rrmdir($dir);
    }

    public static function testListMatchCostsNoTagProbe(): void {
        $dir = threeu_tmpdir('ctrlist');
        /* The recorded release is IN the list the dialog needs anyway,
           so matching it locally costs one cached call and zero tag probes */
        $requested = [];
        $fetch = function (string $url) use (&$requested) {
            $requested[] = $url;
            if (str_contains($url, '/releases?per_page=10'))
                return ['body' => json_encode([
                    ['tag_name' => 'v8.39.0', 'published_at' => '2026-10-20T00:00:00Z',
                     'body' => '## Security Fixes', 'html_url' => 'https://github.com/gotenberg/gotenberg/releases/tag/v8.39.0'],
                    ['tag_name' => 'v8.38.0', 'published_at' => '2026-10-01T00:00:00Z',
                     'body' => 'older notes', 'html_url' => 'https://github.com/gotenberg/gotenberg/releases/tag/v8.38.0'],
                ]), 'code' => 200];
            return false;
        };
        $c = new Changelog(['cacheFile' => $dir . '/cache.json', 'stateDir' => $dir], $fetch);
        $doc = $c->forContainer(['name' => 'gotenberg', 'upstreamVersion' => '8.39',
            'imageSourceRepo' => 'https://github.com/gotenberg/gotenberg']);
        T::eq('v8.39.0', $doc['tag'], 'the upstream version is matched inside the list');
        T::eq(null, $doc['fallback'] ?? null, 'an exact match carries no fallback notice');
        T::eq([], array_values(array_filter($requested, fn ($u) => str_contains($u, '/releases/tags/'))),
            'no per-tag probe: one list call answered it');
        T::eq(1, count($requested), 'exactly one request');
        T::eq([['tag' => 'v8.38.0', 'publishedAt' => '2026-10-01T00:00:00Z', 'text' => 'older notes']],
            $doc['previous'], 'the previous releases come from the same list');
        threeu_rrmdir($dir);
    }

    public static function testDroppedPatchTagIsFoundDirectly(): void {
        $dir = threeu_tmpdir('ctrpatch');
        /* The registry says 8.39, the release tag is v8.39.0 — the
           appended spelling finds it, so no latest-release fallback is needed */
        $requested = [];
        $fetch = function (string $url) use (&$requested) {
            $requested[] = $url;
            if (str_contains($url, '/releases/tags/v8.39.0'))
                return ['body' => json_encode(['tag_name' => 'v8.39.0',
                    'published_at' => '2026-10-20T00:00:00Z',
                    'html_url' => 'https://github.com/gotenberg/gotenberg/releases/tag/v8.39.0',
                    'body' => '## Security Fixes']), 'code' => 200];
            if (str_contains($url, '/releases/tags/')) return ['body' => '{"message":"Not Found"}', 'code' => 404];
            return false;
        };
        $c = new Changelog(['cacheFile' => $dir . '/cache.json', 'stateDir' => $dir], $fetch);
        $doc = $c->forContainer(['name' => 'gotenberg',
            'upstreamVersion' => '8.39',
            'imageSourceRepo' => 'https://github.com/gotenberg/gotenberg']);
        T::eq('github-releases', $doc['source'], 'the dropped patch spelling is found directly');
        T::eq('v8.39.0', $doc['tag'], 'and the header names it');
        T::eq([], array_values(array_filter($requested, fn ($u) => str_contains($u, '/releases/latest'))),
            'no latest-release call: the recorded release existed under a third spelling');
        threeu_rrmdir($dir);
    }

    public static function testGhReleaseParse(): void {
        $json = json_encode([
            'tag_name' => 'v1.21.0',
            'published_at' => '2026-10-01T18:00:00Z',
            'body' => "## What's Changed\n- bump deps\n- fix x",
            'html_url' => 'https://github.com/influxdata/telegraf/releases/tag/v1.21.0',
        ]);
        $rel = Changelog::parseGhRelease($json);
        T::eq('v1.21.0', $rel['tag'], 'tag parsed');
        T::eq('2026-10-01T18:00:00Z', $rel['publishedAt'], 'publishedAt parsed');
        T::ok(str_contains($rel['body'], "What's Changed"), 'body preserved');
        T::eq(null, Changelog::parseGhRelease('{"message":"Not Found"}'), 'no tag → null');
        T::eq(null, Changelog::parseGhRelease('not json'), 'garbage → null');
    }

    /** The container changelog serves the release the check
     *  RECORDED (the row's upstreamVersion), fetched by tag — never "latest". */
    public static function testGhReleaseByTagDescribesTheRecordedRelease(): void {
        $mk = function (string $tag, string $body): string {
            return json_encode(['tag_name' => $tag, 'published_at' => '2026-10-01T00:00:00Z',
                'body' => $body, 'html_url' => 'https://github.com/acme/app/releases/tag/' . $tag]);
        };
        $fetchMap = [
            'https://api.github.com/repos/acme/app/releases/tags/v2.0.0' => $mk('v2.0.0', 'recorded notes'),
            'https://api.github.com/repos/acme/app/releases/latest' => $mk('v9.9.9', 'latest notes'),
            'https://api.github.com/repos/acme/app/releases?per_page=10' => json_encode([
                ['tag_name' => 'v2.0.0', 'published_at' => '2026-10-01T00:00:00Z', 'body' => 'recorded notes',
                 'html_url' => 'https://github.com/acme/app/releases/tag/v2.0.0'],
            ]),
        ];
        $c = self::changelog($fetchMap);
        $rel = $c->ghRelease('acme/app', 'v2.0.0');
        T::eq('v2.0.0', $rel['tag'] ?? null, 'ghRelease fetches the named tag');
        T::eq('recorded notes', $rel['body'] ?? null, '...and returns its notes');

        $row = ['name' => 'app', 'imageSourceRepo' => 'acme/app', 'upstreamVersion' => 'v2.0.0'];
        $doc = $c->forContainer($row);
        T::eq('v2.0.0', $doc['tag'] ?? null, 'the dialog documents the release the check recorded');
        T::eq('recorded notes', $doc['text'] ?? null,
            'a newer upstream release (v9.9.9 exists) never leaks into the dialog');

        $doc2 = $c->forContainer(['name' => 'app', 'imageSourceRepo' => 'acme/app']);
        T::eq('v9.9.9', $doc2['tag'] ?? null, 'a row with no upstream version keeps the latest-release behaviour');
    }

    /** The tag spellings: verbatim first, then the v-toggle; unknown → null. */
    public static function testGhReleaseTagSpellings(): void {
        $mk = function (string $tag): string {
            return json_encode(['tag_name' => $tag, 'published_at' => '2026-10-01T00:00:00Z',
                'body' => 'notes', 'html_url' => 'https://github.com/acme/app/releases/tag/' . $tag]);
        };
        $dir = threeu_tmpdir('changelog');
        $c = new Changelog(['cacheFile' => $dir . '/cache.json', 'stateDir' => $dir],
            function (string $url) use ($mk) {
                if (str_ends_with($url, '/releases/tags/2.0.0')) return ['body' => 'Not Found', 'code' => 404];
                if (str_ends_with($url, '/releases/tags/v2.0.0')) return ['body' => $mk('v2.0.0'), 'code' => 200];
                return ['body' => 'Not Found', 'code' => 404];
            });
        T::eq('v2.0.0', $c->ghRelease('acme/app', '2.0.0')['tag'] ?? null,
            'a missing verbatim tag falls back to the v-spelling');
        T::eq(null, $c->ghRelease('acme/app', 'v0.0.0'),
            'an unknown tag is null — the dialog must not fall back to "latest"');
        T::eq(null, $c->ghRelease('acme/app', ''), 'an empty tag is null');
    }

    /** The GitHub release LIST parse and the previous-release filter. */
    public static function testGhReleasesListParseAndPrevious(): void {
        $json = json_encode([
            ['tag_name' => 'v2.0.0', 'published_at' => '2026-10-01T00:00:00Z', 'body' => 'new', 'html_url' => 'u2'],
            ['tag_name' => 'v1.9.0', 'published_at' => '2026-09-01T00:00:00Z', 'body' => 'old', 'html_url' => 'u1'],
            ['published_at' => '2026-08-01T00:00:00Z', 'body' => 'no tag'],
            'nonsense',
        ]);
        $list = Changelog::parseGhReleases($json);
        T::eq([['tag' => 'v2.0.0', 'publishedAt' => '2026-10-01T00:00:00Z', 'body' => 'new', 'url' => 'u2',
                'prerelease' => false, 'draft' => false],
               ['tag' => 'v1.9.0', 'publishedAt' => '2026-09-01T00:00:00Z', 'body' => 'old', 'url' => 'u1',
                'prerelease' => false, 'draft' => false]],
            $list, 'the list parse keeps the tagged releases in order and skips the rest');
        T::eq(null, Changelog::parseGhReleases('not json'), 'garbage list → null');
        T::eq(null, Changelog::parseGhReleases('[]'), 'an empty list → null');

        $prev = Changelog::previousReleases($list, 'v2.0.0', '2026-10-01T00:00:00Z');
        T::eq([['tag' => 'v1.9.0', 'publishedAt' => '2026-09-01T00:00:00Z', 'text' => 'old']], $prev,
            'previous releases exclude the shown tag and map the notes to `text`');
        $prerelease = [['tag' => 'v2.1.0-rc1', 'publishedAt' => '2026-10-15T00:00:00Z', 'body' => 'rc',
                        'prerelease' => false, 'draft' => false]];
        T::eq([], Changelog::previousReleases($prerelease, 'v2.0.0', '2026-10-01T00:00:00Z'),
            'an entry published after the shown release is not a PREVIOUS release');
        T::eq([], Changelog::previousReleases($prerelease, null, null),
            'a pre-release tag is never listed as history');
    }

    public static function testGhCacheAndRateLimit(): void {
        $c = self::changelog(['https://api.github.com/repos/influxdata/telegraf' => 'ignored']);
        T::eq('influxdata/telegraf', Changelog::repoSlug('https://github.com/influxdata/telegraf'), 'repoSlug from URL');
        T::eq('influxdata/telegraf', Changelog::repoSlug('https://github.com/influxdata/telegraf.git'), 'repoSlug strips .git');
        T::eq(null, Changelog::repoSlug('https://gitlab.com/influxdata/telegraf'), 'non-GitHub → null');
        T::eq(null, Changelog::repoSlug(null), 'null → null');

        // rate-limited 403: error entry cached 1h, never a success
        $dir = threeu_tmpdir('gh403');
        $calls = 0;
        $c403 = new Changelog(['cacheFile' => $dir . '/cache.json', 'stateDir' => $dir],
            function () use (&$calls) {
                $calls++;
                return ['body' => '{"message":"API rate limit exceeded"}', 'code' => 403];
            });
        T::eq(null, $c403->ghLatest('influxdata/telegraf'), '403 → null');
        T::eq(null, $c403->cacheGet('gh:influxdata/telegraf'), 'error entry is not a success');
        T::eq(null, $c403->ghLatest('influxdata/telegraf'), 'second call also null');
        $cache = threeu_json_read($dir . '/cache.json');
        T::eq('ratelimited', $cache['gh:influxdata/telegraf']['error'], 'error recorded');
        T::eq(1, $cache['gh:influxdata/telegraf']['ttlHours'], 'rate-limit TTL 1 h');
        T::eq(1, $calls, 'rate-limited responses are NOT re-fetched within TTL');

        // fresh success cached 24h
        $dir2 = threeu_tmpdir('ghok');
        $okBody = json_encode(['tag_name' => 'v1.21.0', 'published_at' => '2026-10-01T18:00:00Z', 'body' => 'notes']);
        $cok = new Changelog(['cacheFile' => $dir2 . '/cache.json', 'stateDir' => $dir2],
            function () use ($okBody) { return ['body' => $okBody, 'code' => 200]; });
        $rel = $cok->ghLatest('influxdata/telegraf');
        T::eq('v1.21.0', $rel['tag'], 'success parsed');
        $hit = $cok->cacheGet('gh:influxdata/telegraf');
        T::ok($hit !== null, 'success cached');
        T::eq(24, $hit['ttlHours'], 'success TTL 24 h');
        T::eq('v1.21.0', $hit['tag'], 'gh cache carries tag');
    }

    /** cacheDelete (the digest-plane bust): one entry dropped, the next read
        refetches, a missing key is a no-op, foreign keys survive. */
    public static function testCacheDeleteForcesRefetch(): void {
        $dir = threeu_tmpdir('ghdel');
        $calls = 0;
        $body = fn (string $tag) => json_encode(['tag_name' => $tag,
            'published_at' => '2026-10-01T18:00:00Z', 'body' => 'notes']);
        $c = new Changelog(['cacheFile' => $dir . '/cache.json', 'stateDir' => $dir],
            function () use (&$calls, $body) {
                $calls++;
                return ['body' => $body($calls === 1 ? 'v1.0.0' : 'v1.0.1'), 'code' => 200];
            });
        T::eq('v1.0.0', $c->ghLatest('acme/app')['tag'], 'first fetch resolves');
        T::eq('v1.0.0', $c->ghLatest('acme/app')['tag'], 'within TTL the cache answers');
        T::eq(1, $calls, 'no refetch while the entry is fresh');

        $c->cacheDelete('gh:acme/app');
        T::eq(null, $c->cacheGet('gh:acme/app'), 'deleted entry is gone');
        T::eq('v1.0.1', $c->ghLatest('acme/app')['tag'], 'the next read refetches');
        T::eq(2, $calls, 'exactly one refetch after the delete');

        $c->cacheDelete('gh:never-there'); // no-op: must not throw or write
        T::eq('v1.0.1', $c->cacheGet('gh:acme/app')['tag'], 'a foreign delete touches nothing');
    }

    public static function testPluginChangelogStagingRefetch(): void {
        $plgUrl = 'https://example.com/user.scripts.plg';
        $plgBody = (string)file_get_contents(__DIR__ . '/fixtures/plg-sample.txt');
        // not staged → refetches pluginURL into the staging dir (same convention)
        $dir = threeu_tmpdir('plgstage');
        $requested = '';
        $c = new Changelog(['cacheFile' => $dir . '/cache.json', 'stateDir' => $dir,
                            'tmpPlugins' => $dir . '/tmp-plugins'],
            function (string $url) use ($plgBody, &$requested) {
                $requested = $url;
                return ['body' => $plgBody, 'code' => 200];
            });
        $doc = $c->forPlugin('user.scripts.plg', $plgUrl);
        T::eq($plgUrl, $requested, 'refetch uses pluginURL');
        T::ok(is_file($dir . '/tmp-plugins/user.scripts.plg'), 'staged into /tmp/plugins convention');
        T::eq('plg-changes', $doc['source'], 'source plg-changes');
        T::ok(str_contains($doc['text'], '###2026.09.21'), 'full multi-release text cached+delivered');
        /* the dialog dates the document exactly as it dates a container's: a
           document fetched during the request is "fetched just now", and an
           older cache entry is a date. Both forPlugin returns carry `fresh`. */
        T::eq(true, $doc['fresh'], 'a document fetched during the request carries fresh');
        $cacheFile = $dir . '/cache.json';
        $cache = threeu_json_read($cacheFile);
        $cache['plg:user.scripts.plg']['fetchedAt'] = date('c', time() - 600);
        threeu_json_write($cacheFile, $cache);
        // a fresh instance reads the aged entry; any fetch here is a bug
        $caged = new Changelog(['cacheFile' => $cacheFile, 'stateDir' => $dir,
                                'tmpPlugins' => $dir . '/tmp-plugins'],
            fn (string $url) => ['body' => 'UNEXPECTED FETCH ' . $url, 'code' => 500]);
        $aged = $caged->forPlugin('user.scripts.plg', $plgUrl);
        T::eq(false, $aged['fresh'], 'a 10-minute-old cache entry answers with a date, never "just now"');
        T::ok(str_contains((string)$aged['text'], '###2026.09.21'), 'and still serves the cached text');
        // plugin without pluginURL and no staged copy → null
        $c2 = self::changelog();
        T::eq(null, $c2->forPlugin('nvme.standby.plg', null), 'no pluginURL → no changelog');
    }

    /**
     * A body that is not a .plg manifest never lands in the staging path. That
     * file is what the OS installs from, so the refetch validates the answer
     * BEFORE writing it: the old order wrote first and validated second, which
     * left an error page (or any other non-manifest body) staged whenever
     * pluginURL answered with something unusable.
     */
    public static function testPluginChangelogRefetchNeverStagesANonManifest(): void {
        $dir = threeu_tmpdir('plgstage-bad');
        $c = new Changelog(['cacheFile' => $dir . '/cache.json', 'stateDir' => $dir,
                            'tmpPlugins' => $dir . '/tmp-plugins'],
            fn (string $url) => ['body' => '<html><body>404 not found</body></html>', 'code' => 200]);
        T::eq(null, $c->forPlugin('user.scripts.plg', 'https://example.com/user.scripts.plg'),
            'a non-manifest answer yields no changelog');
        T::ok(!is_file($dir . '/tmp-plugins/user.scripts.plg'), 'the staging path is left untouched');
        T::ok(!is_dir($dir . '/tmp-plugins'), 'not even the staging directory is created');
        threeu_rrmdir($dir);
    }

    public static function testContainerChangelogOrder(): void {
        // GitHub first when the repo is identifiable
        $ghBody = json_encode(['tag_name' => 'v1.21.0', 'published_at' => '2026-10-01T18:00:00Z',
                               'body' => 'upstream release notes']);
        $tplBody = (string)file_get_contents(__DIR__ . '/fixtures/template-sample.txt');
        $dir = threeu_tmpdir('ctlog');
        $requested = [];
        $c = new Changelog(['cacheFile' => $dir . '/cache.json', 'stateDir' => $dir,
                            'tmpPlugins' => $dir . '/tmp-plugins'],
            function (string $url) use ($ghBody, $tplBody, &$requested) {
                $requested[] = $url;
                if (str_contains($url, 'api.github.com')) return ['body' => $ghBody, 'code' => 200];
                if (str_contains($url, 'templates')) return ['body' => $tplBody, 'code' => 200];
                return false;
            });
        // template fixture on disk
        $tplPath = $dir . '/my-prowlarr.xml';
        copy(__DIR__ . '/fixtures/template-sample.txt', $tplPath);

        $withGh = $c->forContainer(['name' => 'prowlarr',
            'imageSourceRepo' => 'https://github.com/influxdata/telegraf', 'template' => $tplPath]);
        T::eq('github-releases', $withGh['source'], 'github beats template');
        T::ok(str_contains($withGh['text'], 'upstream release notes'), 'gh body delivered');
        /* the release identity rides with the notes: the changelog dialog's
           header names the release the body describes (tag), and the meta
           line says when it was published. */
        T::eq('v1.21.0', $withGh['tag'] ?? null, 'the release tag is delivered with the notes');
        T::eq('2026-10-01T18:00:00Z', $withGh['publishedAt'] ?? null,
            'the release date is delivered with the notes');

        $noGh = $c->forContainer(['name' => 'prowlarr2', 'imageSourceRepo' => null, 'template' => $tplPath]);
        T::eq(null, $noGh,
            'a dockerMan template is not a changelog source: no repo, no notes');

        $none = $c->forContainer(['name' => 'bare', 'imageSourceRepo' => null, 'template' => null]);
        T::eq(null, $none, 'no sources → null');
    }



    /**
     * The container row's repository resolution: a candidate list, because a
     * row can carry its project in the image's OCI source label, in the
     * dockerMan template's <Project> (surfaced as projectUrl), or in neither.
     * One candidate that does not resolve must not hide the other.
     */
    public static function testContainerRepoResolution(): void {
        T::eq('influxdata/telegraf', Changelog::containerRepo([
            'imageSourceRepo' => 'https://github.com/influxdata/telegraf',
            'projectUrl' => 'https://github.com/other/thing']),
            'the image source label wins when it names a GitHub repo');
        T::eq('NousResearch/hermes-agent', Changelog::containerRepo([
            'imageSourceRepo' => null,
            'projectUrl' => 'https://github.com/NousResearch/hermes-agent']),
            'the project URL resolves when the image publishes no source label');
        T::eq('NousResearch/hermes-agent', Changelog::containerRepo([
            'imageSourceRepo' => '',
            'projectUrl' => 'https://github.com/NousResearch/hermes-agent']),
            'an empty label falls through to the project URL');
        T::eq('acme/thing', Changelog::containerRepo([
            'imageSourceRepo' => 'https://gitlab.com/acme/thing',
            'projectUrl' => 'https://github.com/acme/thing']),
            'a non-GitHub label falls through to a GitHub project URL');
        T::eq(null, Changelog::containerRepo([
            'imageSourceRepo' => null, 'projectUrl' => 'https://gitlab.com/acme/thing']),
            'neither candidate is a GitHub repo → null');
        T::eq(null, Changelog::containerRepo([]), 'a row with neither field → null');
        T::eq(null, Changelog::containerRepo(['projectUrl' => 42]), 'a non-string candidate is ignored');
    }

    /**
     * The reported discrepancy: a container whose image publishes no OCI
     * source label but whose dockerMan template names the upstream project.
     * The project publishes its own GitHub releases; the template is a third
     * party that repackages the image and keeps its own <Changes> under its
     * own version scheme. The row's changelog must be the PROJECT's release —
     * the release page, with the release body — not the template's notes
     * under the template URL.
     */
    public static function testProjectReleaseBeatsTheRepackagingTemplate(): void {
        $dir = threeu_tmpdir('ctrproj');
        $tplPath = $dir . '/my-agent.xml';
        copy(__DIR__ . '/fixtures/template-sample.txt', $tplPath);
        $releasePage = 'https://github.com/NousResearch/hermes-agent/releases/tag/v0.22.0';
        $ghBody = json_encode(['tag_name' => 'v0.22.0', 'published_at' => '2026-10-14T03:21:46Z',
                               'html_url' => $releasePage, 'body' => "## Threshold\n- release notes"]);
        $ghListBody = json_encode([
            ['tag_name' => 'v0.22.0', 'published_at' => '2026-10-14T03:21:46Z',
             'html_url' => $releasePage, 'body' => '## Threshold'],
            ['tag_name' => 'v0.21.0', 'published_at' => '2026-09-01T00:00:00Z',
             'html_url' => 'https://github.com/NousResearch/hermes-agent/releases/tag/v0.21.0',
             'body' => 'older notes'],
        ]);
        $requested = [];
        $c = new Changelog(['cacheFile' => $dir . '/cache.json', 'stateDir' => $dir],
            function (string $url) use ($ghBody, $ghListBody, &$requested) {
                $requested[] = $url;
                if (str_contains($url, 'repos/NousResearch/hermes-agent/releases/latest'))
                    return ['body' => $ghBody, 'code' => 200];
                if (str_contains($url, '/releases?per_page=10'))
                    return ['body' => $ghListBody, 'code' => 200];
                return ['body' => (string)file_get_contents(__DIR__ . '/fixtures/template-sample.txt'),
                        'code' => 200];
            });
        $row = ['name' => 'agent', 'imageSourceRepo' => null,
                'projectUrl' => 'https://github.com/NousResearch/hermes-agent',
                'template' => $tplPath];

        $doc = $c->forContainer($row);
        T::eq('github-releases', $doc['source'],
            'the project release wins over the repackaging template\'s <Changes>');
        T::eq($releasePage, $doc['url'], 'the dialog links the release page');
        T::ok(str_contains($doc['text'], 'release notes'), 'the release body is delivered');
        T::ok(!str_contains($doc['text'], 'v1.21.0'), 'no template <Changes> text leaks in');
        T::eq(['https://api.github.com/repos/NousResearch/hermes-agent/releases?per_page=10',
               'https://api.github.com/repos/NousResearch/hermes-agent/releases/latest'], $requested,
            'the template is never fetched when the project publishes the release (the list comes '
            . 'first: it matches the upstream version against it before any per-tag probe)');

        // the previous releases are the ones BEFORE the release shown, in the
        // document's own field names
        T::eq([['tag' => 'v0.21.0', 'publishedAt' => '2026-09-01T00:00:00Z', 'text' => 'older notes']],
            $doc['previous'], 'previous releases are the earlier ones, without the release the dialog names');

        // the cached read is the same document, including its link
        $again = $c->forContainer($row);
        T::eq('github-releases', $again['source'], 'the second read is the cached release');
        T::eq($releasePage, $again['url'], 'a cached release still links its release page, not the API endpoint');
        T::eq($doc['previous'], $again['previous'], 'and the same previous releases');
        T::eq(2, count($requested), 'the cached release and its list make no further request');

        // a release with no notes: nothing left to show — the template is NOT
        // a source, so the call returns null and the dialog says so
        $dir2 = threeu_tmpdir('ctrproj-empty');
        $tpl2 = $dir2 . '/my-agent.xml';
        copy(__DIR__ . '/fixtures/template-sample.txt', $tpl2);
        $c2 = new Changelog(['cacheFile' => $dir2 . '/cache.json', 'stateDir' => $dir2],
            function (string $url) {
                if (str_contains($url, 'releases/latest'))
                    return ['body' => json_encode(['tag_name' => 'v0.22.0', 'published_at' => 'x',
                                                   'html_url' => 'https://github.com/acme/thing/releases/tag/v0.22.0',
                                                   'body' => '']), 'code' => 200];
                return ['body' => (string)file_get_contents(__DIR__ . '/fixtures/template-sample.txt'),
                        'code' => 200];
            });
        $fallback = $c2->forContainer(['name' => 'agent2', 'imageSourceRepo' => null,
            'projectUrl' => 'https://github.com/acme/thing', 'template' => $tpl2]);
        T::ok(is_array($fallback),
            'a release with no notes still yields its own document, never the template');
        T::eq('', $fallback['text'] ?? null, 'with the empty body that release published');
        T::eq('nonotes', $fallback['reason'] ?? null,
            'and the dialog is told the release has no notes');
        T::eq('github-releases', $fallback['source'] ?? null, 'the source stays the release plane');
        T::ok(!str_contains(json_encode($fallback), 'CHANGES'),
            'the dockerMan template is never a source');
        threeu_rrmdir($dir);
        threeu_rrmdir($dir2);
    }

    public static function testCachePruneToTheCap(): void {
        $dir = threeu_tmpdir('prune');
        $c = new Changelog(['cacheFile' => $dir . '/cache.json', 'stateDir' => $dir,
                            'tmpPlugins' => $dir . '/tmp-plugins']);
        $max = Changelog::MAX_ENTRIES;
        $c->deferWrites();
        for ($i = 0; $i < $max + 5; $i++) {
            $c->cachePut("k{$i}", ['fetchedAt' => gmdate('c', 1700000000 + $i * 60),
                                   'ttlHours' => 24, 'text' => "t{$i}"]);
        }
        T::ok(!is_file($dir . '/cache.json'), 'a deferred instance writes nothing until flush');
        $c->flush();
        $cache = threeu_json_read($dir . '/cache.json');
        T::eq($max, count($cache), 'pruned to the cap');
        T::ok(!array_key_exists('k0', $cache), 'oldest evicted');
        T::ok(!array_key_exists('k4', $cache), 'fifth-oldest evicted');
        T::ok(array_key_exists('k5', $cache), 'the newest entries retained');
        T::ok(array_key_exists('k' . ($max + 4), $cache), 'newest entry retained');
    }

    /** Two processes writing the cache keep each other's entries. */
    public static function testConcurrentWritersMerge(): void {
        $dir = threeu_tmpdir('merge');
        $paths = ['cacheFile' => $dir . '/cache.json', 'stateDir' => $dir];
        $e = fn (string $t) => ['fetchedAt' => threeu_now_iso(), 'ttlHours' => 24, 'text' => $t];
        $a = new Changelog($paths);
        $b = new Changelog($paths);
        $a->cachePut('a', $e('from a'));      // both instances have now loaded the file
        $b->cacheGet('a');
        $b->cachePut('b', $e('from b'));      // b's copy predates nothing a wrote after this
        $a->cachePut('a2', $e('a again'));    // a's in-memory copy has no 'b'
        $disk = threeu_json_read($dir . '/cache.json') ?? [];
        T::ok(isset($disk['a'], $disk['a2'], $disk['b']), 'no writer drops the other one\'s entries');
        $a->cacheDelete('b');
        T::ok(!isset((threeu_json_read($dir . '/cache.json') ?? [])['b']), 'a delete still reaches the disk');
        threeu_rrmdir($dir);
    }

    /** An image whose OCI source label names a dead repo falls back
     *  to the repo its dockerMan template declares. */
    public static function testADeadSourceRepoFallsBackToTheTemplateProject(): void {
        $dir = threeu_tmpdir('ctrdeadrepo');
        $seen = [];
        $fetch = function (string $url) use (&$seen) {
            $seen[] = $url;
            if (str_contains($url, 'repos/HaveAGitGat/tdarr_express_be/'))
                return ['body' => '{"message":"Not Found"}', 'code' => 404];
            if (str_contains($url, 'repos/HaveAGitGat/Tdarr/releases/latest'))
                return ['body' => json_encode(['tag_name' => 'v2.60.01', 'published_at' => '2026-10-20T00:00:00Z',
                    'body' => 'notes from the real repo', 'html_url' => 'https://github.com/HaveAGitGat/Tdarr/releases/tag/v2.60.01']), 'code' => 200];
            if (str_contains($url, 'repos/HaveAGitGat/Tdarr/releases?per_page=10'))
                return ['body' => json_encode([['tag_name' => 'v2.60.01', 'published_at' => '2026-10-20T00:00:00Z',
                    'body' => 'notes from the real repo', 'html_url' => 'https://github.com/HaveAGitGat/Tdarr/releases/tag/v2.60.01']]), 'code' => 200];
            return false;
        };
        $c = new Changelog(['cacheFile' => $dir . '/cache.json', 'stateDir' => $dir], $fetch);
        $row = ['name' => 'tdarr', 'upstreamVersion' => 'v2.60.01',
            'imageSourceRepo' => 'https://github.com/HaveAGitGat/tdarr_express_be',
            'projectUrl' => 'https://github.com/HaveAGitGat/Tdarr'];
        $doc = $c->forContainer($row);
        T::ok($doc !== null && str_contains((string)($doc['text'] ?? ''), 'notes from the real repo'),
            'the notes come from the template repo when the label repo is dead');

        /* the dead repo is remembered, so a second click costs no request for it */
        $before = count($seen);
        $c->forContainer($row);
        $dead = array_filter(array_slice($seen, $before), fn ($u) => str_contains($u, 'tdarr_express_be'));
        T::eq([], array_values($dead), 'the dead repo is not probed again inside its cache window');
        threeu_rrmdir($dir);
    }

    /** The row's link follows what the cache knows about the label repo. */
    public static function testTheRowLinkSkipsARepoKnownToBeDead(): void {
        $dir = threeu_tmpdir('shownrepo');
        $row = ['imageSourceRepo' => 'https://github.com/HaveAGitGat/tdarr_express_be',
                'projectUrl' => 'https://github.com/HaveAGitGat/Tdarr'];
        $c = new Changelog(['cacheFile' => $dir . '/cache.json', 'stateDir' => $dir],
            fn ($u) => false);
        T::eq('https://github.com/HaveAGitGat/tdarr_express_be', $c->shownRepoUrl($row),
            'an unknown repo keeps the image label as the link');
        /* the changelog fetch records the 404; the link follows on the next render */
        $c->cachePutError('ghlist:HaveAGitGat/tdarr_express_be', 'notfound', 6);
        T::eq('https://github.com/HaveAGitGat/Tdarr', $c->shownRepoUrl($row),
            'once the label repo is known dead, the template Project URL is the link');
        /* a row with no project keeps the label even when it is dead */
        T::eq('https://github.com/HaveAGitGat/tdarr_express_be',
            $c->shownRepoUrl(['imageSourceRepo' => 'https://github.com/HaveAGitGat/tdarr_express_be']),
            'with no alternative, the dead label stays (nothing better to offer)');
        T::eq(null, $c->shownRepoUrl([]), 'a row with no repo has no link');
        threeu_rrmdir($dir);
    }

    /** The same build under two spellings matches; pre-releases never do. */
    public static function testIdentityMatchFindsTheSameBuildUnderAnotherSpelling(): void {
        $mk = fn ($tag, $pre = false) => ['tag' => $tag, 'publishedAt' => '2026-10-01T00:00:00Z',
            'body' => 'notes for ' . $tag, 'url' => 'u', 'prerelease' => $pre, 'draft' => false];
        $cases = [
            ['261029', [$mk('261029-963b58c50')], '261029-963b58c50'],
            ['version-4.0.20.3014', [$mk('4.0.20.3014-ls2'), $mk('4.0.20.3014-ls1')], '4.0.20.3014-ls2'],
            ['version-6.4.4.10685', [$mk('develop-7.0.1.10859-ls276'), $mk('6.4.4.10685-ls325')], '6.4.4.10685-ls325'],
            ['v2.7.6-amd64', [$mk('v2.7.6')], 'v2.7.6'],
        ];
        foreach ($cases as [$wanted, $list, $expect]) {
            $dir = threeu_tmpdir('idmatch');
            $c = new Changelog(['cacheFile' => $dir . '/cache.json', 'stateDir' => $dir],
                function (string $url) use ($list) {
                    if (str_contains($url, '/releases?per_page=10'))
                        return ['body' => json_encode(array_map(fn ($r) => [
                            'tag_name' => $r['tag'], 'published_at' => $r['publishedAt'],
                            'body' => $r['body'], 'html_url' => $r['url'],
                            'prerelease' => $r['prerelease'], 'draft' => false], $list)), 'code' => 200];
                    return false;
                });
            $doc = $c->forContainer(['name' => 'x', 'upstreamVersion' => $wanted,
                'imageSourceRepo' => 'https://github.com/acme/app']);
            T::eq($expect, $doc['tag'] ?? null, "{$wanted} matches {$expect}");
            T::eq(null, $doc['fallback'] ?? null, "{$wanted} needs no fallback notice");
            threeu_rrmdir($dir);
        }

        /* a pre-release is never matched, never displayed, never listed */
        $dir = threeu_tmpdir('idpre');
        $c = new Changelog(['cacheFile' => $dir . '/cache.json', 'stateDir' => $dir],
            function (string $url) {
                if (str_contains($url, '/releases?per_page=10'))
                    return ['body' => json_encode([
                        ['tag_name' => 'v2.1.0-rc1', 'published_at' => '2026-10-10T00:00:00Z', 'body' => 'rc notes', 'html_url' => 'u', 'prerelease' => true],
                        ['tag_name' => 'v2.0.0', 'published_at' => '2026-10-01T00:00:00Z', 'body' => 'stable notes', 'html_url' => 'u', 'prerelease' => false],
                    ]), 'code' => 200];
                return false;
            });
        $doc = $c->forContainer(['name' => 'x', 'upstreamVersion' => 'v2.0.0',
            'imageSourceRepo' => 'https://github.com/acme/app']);
        T::eq('v2.0.0', $doc['tag'] ?? null, 'the stable release is the one shown');
        T::eq([], $doc['previous'] ?? [], 'and the pre-release is not listed as history');
        threeu_rrmdir($dir);
    }

    /** When the cache proves nothing can be shown, say so without a fetch. */
    public static function testKnownNothingSkipsARepoThatCannotAnswer(): void {
        $dir = threeu_tmpdir('knownnothing');
        $c = new Changelog(['cacheFile' => $dir . '/cache.json', 'stateDir' => $dir], fn ($u) => false);
        $row = ['imageSourceRepo' => 'https://github.com/acme/app', 'installedVersion' => '1.0.0',
                'upstreamVersion' => ''];
        T::ok(!$c->knownNothing($row), 'nothing cached: the click must ask');
        T::eq(null, $c->nothingCause($row), 'and the cache names no cause either');
        $c->cachePutError('ghlist:acme/app', 'notfound', 6);
        T::ok($c->knownNothing($row), 'a repo known to 404 is known-empty');
        T::eq('notfound', $c->nothingCause($row), 'a 404 is its own cause: the template URL is the fix');
        $row['upstreamVersion'] = '2.0.0';
        T::ok($c->knownNothing($row),
            'a version pair no longer buys a fetch, there is no diff to build');
        $c->cachePutError('ghlist:acme/app', 'empty', 6);
        T::eq('noreleases', $c->nothingCause($row),
            'a live repository with no release is reported as noreleases');
        T::ok($c->knownNothing(['imageSourceRepo' => null]), 'no repo at all is trivially nothing');
        T::eq(null, $c->nothingCause(['imageSourceRepo' => null]),
            'but a row with no repo has no cause to name');

        /* draw.io's shape: the repo answers and its newest stable release
           carries no body (the version pair plays no part) */
        $c2 = new Changelog(['cacheFile' => $dir . '/cache2.json', 'stateDir' => $dir], fn ($u) => false);
        $c2->cachePut('ghlist:jgraph/drawio', ['fetchedAt' => threeu_now_iso(), 'ttlHours' => 24,
            'releases' => [['tag' => 'v32.6.9', 'publishedAt' => '2026-10-30T00:00:00Z',
                            'body' => '', 'url' => 'u', 'prerelease' => false, 'draft' => false]]]);
        /* An empty body is NOT proof of "nothing to show" any more: GitHub's
           release page renders the tag and the tagged commit's subject, so the
           dialog has something to ask for and must ask (binhex/arch-crafty-4). */
        T::ok(!$c2->knownNothing(['imageSourceRepo' => 'https://github.com/jgraph/drawio',
                                  'installedVersion' => '32.6.1', 'upstreamVersion' => '']),
            'an empty-bodied release still buys a fetch: the page has text');
        T::ok(!$c2->knownNothing(['imageSourceRepo' => 'https://github.com/jgraph/drawio',
                                  'installedVersion' => '32.6.1', 'upstreamVersion' => '32.6.9']),
            'whatever the version pair says');
        threeu_rrmdir($dir);
    }

    /** Every GitHub failure is narrated, so a blank changelog explains itself. */
    public static function testGithubFailuresAreNarrated(): void {
        /* 403 wears two meanings, and the narration must tell them apart: the
           headers say whether it was the hourly budget or a refused permission.
           A blanket "rate limited" on every 403 blamed traffic for a scope
           problem. */
        $cases = [
            [429, 'rate limited', []],
            [403, 'rate limited', ['x-ratelimit-remaining' => '0']],
            [403, 'forbidden', ['x-ratelimit-remaining' => '4999']],
            [404, 'answers 404', []],
            [500, 'answered HTTP 500', []],
        ];
        foreach ($cases as $case) {
            $cache = threeu_tmpdir('ghlog');
            $c = new Changelog(['cacheFile' => $cache . '/cache.json', 'stateDir' => $cache],
                function (string $url) use ($case) {
                    return ['body' => '{"message":"nope"}', 'code' => $case[0],
                            'headers' => $case[2]];
                });
            ob_start();
            $m = new ReflectionMethod('Changelog', 'ghList');
            $m->setAccessible(true);
            $m->invoke($c, 'acme/thing');
            $out = (string)ob_get_clean();
            T::ok(str_contains($out, $case[1]),
                'HTTP ' . $case[0] . ' with ' . json_encode($case[2])
                . ' is narrated as "' . $case[1] . '", got: ' . trim($out));
            T::ok(str_contains($out, 'acme/thing'), 'and names the repository it failed on');
        }
    }

    /** A document served from the cache dates itself, never "now". */
    public static function testAServedDocumentKeepsItsFetchTime(): void {
        /* inside the 24 h cache window, so the entry must be served */
        $old = gmdate('Y-m-d\TH:i:s\Z', time() - 20 * 3600);
        $dir = threeu_tmpdir('fetchedat');
        $c = new Changelog(['cacheFile' => $dir . '/cache.json', 'stateDir' => $dir],
            function (string $url) { throw new RuntimeException('no fetch expected: ' . $url); });

        /* a release matched out of the 24 h list */
        $c->cachePut('ghlist:acme/app', ['fetchedAt' => $old, 'ttlHours' => 24, 'releases' => [
            ['tag' => 'v2.1.0', 'publishedAt' => '2026-11-01T02:30:00Z',
             'body' => "### Fixed\n- the thing", 'url' => 'https://github.com/acme/app/releases/tag/v2.1.0'],
            ['tag' => 'v2.0.0', 'publishedAt' => '2026-10-01T02:30:00Z',
             'body' => "### Old", 'url' => 'https://github.com/acme/app/releases/tag/v2.0.0'],
        ]]);
        $doc = $c->forContainer(['imageSourceRepo' => 'https://github.com/acme/app',
                                 'installedVersion' => '2.0.0', 'upstreamVersion' => '2.1.0']);
        T::ok(is_array($doc), 'the list answers the dialog');
        T::eq($old, (string)($doc['fetchedAt'] ?? ''),
            'and the document carries the LIST fetch time, not the click');

        /* a release read by tag carries its own entry's time */
        $old2 = gmdate('Y-m-d\TH:i:s\Z', time() - 5 * 3600);
        $dir2 = threeu_tmpdir('fetchedat2');
        $c2 = new Changelog(['cacheFile' => $dir2 . '/cache.json', 'stateDir' => $dir2],
            function (string $url) { throw new RuntimeException('no fetch expected: ' . $url); });
        /* the list must MISS the tag, or the probe path is never reached */
        $c2->cachePut('ghlist:acme/app', ['fetchedAt' => gmdate('Y-m-d\TH:i:s\Z', time() - 2 * 3600),
            'ttlHours' => 24, 'releases' => [
                ['tag' => 'v2.0.0', 'publishedAt' => '2026-10-01T02:30:00Z',
                 'body' => "### Old", 'url' => 'https://github.com/acme/app/releases/tag/v2.0.0'],
            ]]);
        /* the probe tries the tag as spelled first, so that is the entry */
        $c2->cachePut('ghtag:acme/app:3.0.0', ['fetchedAt' => $old2, 'ttlHours' => 24,
            'source' => 'github-releases', 'url' => 'https://github.com/acme/app/releases/tag/v3.0.0',
            'text' => "### Added\n- nothing", 'tag' => 'v3.0.0', 'publishedAt' => '2026-10-30T11:00:00Z']);
        $doc2 = $c2->forContainer(['imageSourceRepo' => 'https://github.com/acme/app',
                                   'installedVersion' => '2.0.0', 'upstreamVersion' => '3.0.0']);
        T::ok(is_array($doc2), 'the tag entry answers too');
        T::eq($old2, (string)($doc2['fetchedAt'] ?? ''),
            'and that document carries the tag entry time');
    }

    /** The release list needs room — gitea's page of ten is 2.4 MB. */
    public static function testTheFetchCapAdmitsABusyReleasePage(): void {
        $dir = threeu_tmpdir('cap');
        $seen = null;
        $transport = function (string $url, array $headers, int $timeout, int $maxBytes) use (&$seen) {
            $seen = ['url' => $url, 'max' => $maxBytes];
            return '{"message":"stub"}';
        };
        $c = new Changelog(['cacheFile' => $dir . '/cache.json', 'stateDir' => $dir], null, '', $transport);
        $c->ghList('go-gitea/gitea');
        T::ok(is_array($seen), 'the transport ran');
        T::ok((int)($seen['max'] ?? 0) >= 2500000,
            'the cap is above go-gitea/gitea\'s 2.4 MB answer (was 1048576, which made every gitea list read as unreachable)');
    }

    /** A repository whose ten-release page will not fit falls back. */
    public static function testAFailedListFallsBackToASmallerPage(): void {
        $dir = threeu_tmpdir('ladder');
        $asked = [];
        $ten = json_encode([
            ['tag_name' => 'v9.9.9', 'name' => 'x', 'published_at' => '2026-11-01T00:00:00Z',
             'body' => 'n', 'html_url' => 'u', 'prerelease' => false, 'assets' => []],
        ]);
        $fetcher = function (string $url) use (&$asked, $ten) {
            $asked[] = $url;
            /* the 10-release answer is bigger than the cap: the transport says false */
            if (str_contains($url, 'per_page=10')) return false;
            if (str_contains($url, 'per_page=5')) return ['body' => $ten, 'code' => 200];
            return false;
        };
        $c = new Changelog(['cacheFile' => $dir . '/cache.json', 'stateDir' => $dir], $fetcher);
        $list = $c->ghList('go-gitea/gitea');
        T::eq(2, count($asked), 'ten, then five: two requests, no third');
        T::ok(str_contains($asked[0], 'per_page=10'), 'the full page is asked first');
        T::ok(str_contains($asked[1], 'per_page=5'), 'and the fallback asks for fewer');
        T::ok(is_array($list) && count($list) === 1, 'the smaller answer is parsed like any other');
        $cache = threeu_json_read($dir . '/cache.json') ?? [];
        T::ok(isset($cache['ghlist:go-gitea/gitea']['releases']),
            'and cached, so the next click does not re-fetch');

        /* every size fails: one warning naming the sizes, and a cached error so a
           click does not re-pay three requests */
        $dir2 = threeu_tmpdir('ladder2');
        $n = 0;
        $c2 = new Changelog(['cacheFile' => $dir2 . '/cache.json', 'stateDir' => $dir2],
            function (string $url) use (&$n) { $n++; return false; });
        T::ok($c2->ghList('go-gitea/gitea') === null, 'a repo that fails every size yields no list');
        T::eq(3, $n, 'three sizes tried, once each');
        $cache2 = threeu_json_read($dir2 . '/cache.json') ?? [];
        /* a seam that refuses on purpose must NOT write the error entry: that
           is how an audit probe poisoned the live cache for an hour */
        T::ok(!isset($cache2['ghlist:go-gitea/gitea']),
            'a refusing test fetcher leaves no error entry behind');
        $c2->ghList('go-gitea/gitea');
        T::eq(6, $n, 'so the next call is free to try again (a real transport does cache it)');
    }

    /** A check refreshes every list; a refresh that hits a rate limit keeps the cached one. */
    public static function testAForcedRefreshKeepsTheListOnFailure(): void {
        $dir = threeu_tmpdir('force');
        $paths = ['cacheFile' => $dir . '/cache.json', 'stateDir' => $dir];
        $list = [['tag' => 'v1.0.0', 'publishedAt' => '2026-11-01T00:00:00Z', 'body' => 'n', 'url' => 'u']];
        $seed = new Changelog($paths);
        $seed->cachePut('ghlist:acme/app', ['fetchedAt' => threeu_now_iso(), 'ttlHours' => 24, 'releases' => $list]);
        $n = 0;
        $limited = function (string $url) use (&$n) {
            $n++;
            return ['body' => '{"message":"API rate limit exceeded"}', 'code' => 403,
                    'headers' => ['x-ratelimit-remaining' => '0']];
        };
        $c = new Changelog($paths, $limited);
        T::eq($list, $c->ghList('acme/app'), 'an unforced read is served from the fresh entry');
        T::eq(0, $n, 'with no request');
        T::eq(null, $c->ghList('acme/app', true), 'a forced read asks GitHub and reports the failure');
        T::eq(1, $n, 'one request');
        T::eq('ratelimited', $c->failure(), 'the rate limit is recorded');
        T::eq($list, (new Changelog($paths))->ghList('acme/app'), 'the cached list survives the failed refresh');
        threeu_rrmdir($dir);
    }

    /** A plugin's age is its GitHub release date: from the release list, else the exact tag. */
    public static function testReleasePublishedTsReadsTheGitHubRelease(): void {
        $calls = [];
        $fetch = function (string $url) use (&$calls) {
            $calls[] = $url;
            if (str_contains($url, '/releases?per_page=')) {
                return ['body' => json_encode([['tag_name' => 'v2026.11.20', 'published_at' => '2026-11-21T08:00:00Z', 'body' => 'x']]), 'code' => 200];
            }
            if (str_contains($url, '/releases/tags/2026.10.01')) {
                return ['body' => json_encode(['tag_name' => '2026.10.01', 'published_at' => '2026-10-02T00:00:00Z', 'body' => '']), 'code' => 200];
            }
            return ['body' => '{"message":"Not Found"}', 'code' => 404];
        };
        $dir = threeu_tmpdir('plgrelts');
        $c = new Changelog(['cacheFile' => $dir . '/cache.json', 'stateDir' => $dir], $fetch);
        T::eq(strtotime('2026-11-21T08:00:00Z'), $c->releasePublishedTs('acme/plugin', '2026.11.20'),
            'a version matches its v-prefixed release in the list');
        T::eq(strtotime('2026-10-02T00:00:00Z'), $c->releasePublishedTs('acme/plugin', '2026.10.01'),
            'a release past the list is read by its tag');
        T::eq(null, $c->releasePublishedTs('acme/plugin', '2026.09.01'), 'no release, no date');
        $lists = count(array_filter($calls, fn ($u) => str_contains($u, '/releases?per_page=')));
        T::eq(1, $lists, 'the release list is read once and cached');
        threeu_rrmdir($dir);
    }
}
