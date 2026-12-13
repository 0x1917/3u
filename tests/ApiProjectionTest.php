<?php
/**
 * ApiProjectionTest — the get-status projection of api.php, exercised as the
 * real endpoint through its documented CLI harness (THREEU_API_TEST plus a
 * piped JSON body). Covers what the GUI actually receives: the plugin display
 * name, the container changelog affordance, and the raw ids the actions use.
 */
final class ApiProjectionTest {
    /**
     * Run api.php with one JSON body against a scratch state/flash dir.
     * @param ?string $docroot scratch webGUI docroot (THREEU_DOCROOT) for the
     *        plugin-icon resolution, when the case needs one
     * @return array{0:?array,1:string} the decoded document (null on no JSON) and stderr
     */
    private static function call(string $dir, array $body, ?string $docroot = null,
                                 array $env = []): array {
        $root = dirname(__DIR__);
        $payload = $root . '/source';
        $cmd = 'THREEU_API_TEST=1'
            . ' THREEU_PLUGIN_DIR=' . escapeshellarg($payload)
            . ' THREEU_STATE_DIR=' . escapeshellarg($dir)
            . ' THREEU_FLASH_DIR=' . escapeshellarg($dir)
            . ($docroot === null ? '' : ' THREEU_DOCROOT=' . escapeshellarg($docroot))
            . ' ' . implode(' ', array_map(
                fn ($k, $v) => $k . '=' . escapeshellarg((string)$v), array_keys($env), array_values($env)))
            . ' ' . escapeshellarg($root . '/tools/php') . ' ' . escapeshellarg($payload . '/api.php');

        $p = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        fwrite($pipes[0], json_encode($body));
        fclose($pipes[0]);
        $stdout = (string)stream_get_contents($pipes[1]);
        $stderr = trim((string)stream_get_contents($pipes[2]));
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($p);

        $doc = json_decode($stdout, true);
        if (!is_array($doc)) {
            // tolerate a stray notice line before the JSON envelope
            foreach (array_reverse(array_filter(explode("\n", $stdout))) as $line) {
                $try = json_decode($line, true);
                if (is_array($try)) { $doc = $try; break; }
            }
        }
        return [is_array($doc) ? $doc : null, $stderr, $stdout];
    }

    /** Run api.php's get-status against a state fixture; return the data doc. */
    private static function project(array $state, array $cache = [], ?string $docroot = null): array {
        $dir = threeu_tmpdir('api');
        file_put_contents($dir . '/state.json', json_encode($state));
        if ($cache) file_put_contents($dir . '/cache.json', json_encode($cache));
        [$doc, $stderr] = self::call($dir, ['action' => 'get-status'], $docroot);
        threeu_rrmdir($dir);

        T::ok(is_array($doc) && ($doc['ok'] ?? false) === true,
            'api.php get-status answered the envelope' . ($stderr !== '' ? ' (stderr: ' . $stderr . ')' : ''));
        return is_array($doc) ? (array)($doc['data'] ?? []) : [];
    }

    /** Index a row list by id. */
    private static function byId(array $rows): array {
        $out = [];
        foreach ($rows as $r) { $out[$r['id']] = $r; }
        return $out;
    }

    /**
     * The plugin version is visible in the UI. The status
     * payload carries the installed plugin's own version (the THREEU_VERSION
     * constant the build stamps from 3u.plg), and the landing panel prints it
     * beside the product name.
     */
    public static function testPluginVersionIsProjected(): void {
        $data = self::project(['plugins' => []]);
        T::eq(THREEU_VERSION, $data['version'] ?? null,
            'get-status carries the installed plugin version');
        T::ok(is_string($data['version'] ?? null) && $data['version'] !== '',
            'the version is a non-empty string the landing panel can print');
        T::ok(is_array($data['otherUpdaters'] ?? null),
            'get-status lists the other update tools for the page banner');
    }

    /** Every available semver major bump is marked for the major pill, whatever the skip setting says. */
    public static function testMajorBumpIsProjected(): void {
        $data = self::project(['plugins' => [
            'big.plg' => ['name' => 'big', 'installedVersion' => '1.9.4', 'upstreamVersion' => '2.0.0', 'available' => true],
            'small.plg' => ['name' => 'small', 'installedVersion' => '1.9.4', 'upstreamVersion' => '1.10.0', 'available' => true],
            'cal.plg' => ['name' => 'cal', 'installedVersion' => '2026.01.01', 'upstreamVersion' => '2027.01.01', 'available' => true],
        ]]);
        $p = self::byId($data['plugins'] ?? []);
        T::eq(true, $p['big.plg']['majorBump'] ?? null, '1.9.4 -> 2.0.0 is a major bump');
        T::eq(false, $p['small.plg']['majorBump'] ?? null, '1.9.4 -> 1.10.0 is not');
        T::eq(false, $p['cal.plg']['majorBump'] ?? null, 'CalVer has no major version');
    }

    public static function testPluginDisplayName(): void {
        $data = self::project([
            'plugins' => [
                'appdata.backup.plg' => [
                    'name' => 'appdata.backup', 'installedVersion' => '2026.03.13',
                    'pluginURL' => 'https://example.test/appdata.backup.plg',
                    'upstreamVersion' => '2026.04.01', 'available' => true,
                ],
                'tailscale.plg' => ['name' => 'tailscale', 'installedVersion' => '2026.09.12'],
                'un-get.plg' => ['name' => 'un-get', 'installedVersion' => '2024.11.22'],
            ],
        ]);
        $plugins = self::byId($data['plugins'] ?? []);
        if (!isset($plugins['appdata.backup.plg'], $plugins['tailscale.plg'], $plugins['un-get.plg'])) {
            T::ok(false, 'plugin rows missing from the projection');
            return;
        }
        T::eq('Appdata Backup', $plugins['appdata.backup.plg']['name'],
            'a dot-notation plugin name is titled in its readable form — no dots in the name column');
        T::eq('appdata.backup.plg', $plugins['appdata.backup.plg']['id'],
            'the raw plugin id stays on the row (actions use it)');
        T::eq('tailscale', $plugins['tailscale.plg']['name'],
            'a name without a separator is already readable and passes through');
        T::eq('un-get', $plugins['un-get.plg']['name'],
            '...and is not re-spaced on its hyphen either');
    }

    /**
     * The display name comes from the same source the Unraid Plugins page
     * prints: the installed plugin's own README heading (ShowPlugins.php
     * renders plugins/<name>/README.md as the row). The manifest name
     * `ca.mover.tuning` only yields "Ca Mover Tuning"; the README yields the
     * "CA Mover Tuning" the OS page shows. A plugin with no README heading
     * keeps the re-spaced manifest name.
     */
    public static function testPluginNameComesFromTheReadmeHeading(): void {
        $docroot = threeu_tmpdir('docroot');
        mkdir($docroot . '/plugins/ca.mover.tuning', 0777, true);
        file_put_contents($docroot . '/plugins/ca.mover.tuning/README.md',
            "####CA Mover Tuning###\nA simple plugin to fine-tune the mover\n");
        mkdir($docroot . '/plugins/ca.update.applications', 0777, true);
        file_put_contents($docroot . '/plugins/ca.update.applications/README.md',
            "# Nothing to see here\n");

        $data = self::project([
            'plugins' => [
                'ca.mover.tuning.plg' => [
                    'name' => 'ca.mover.tuning', 'author' => 'Squid',
                    'installedVersion' => '2025.10.31',
                ],
                'ca.update.applications.plg' => [
                    'name' => 'ca.update.applications', 'author' => 'Andrew Zawadzki',
                ],
                'appdata.backup.plg' => ['name' => 'appdata.backup', 'author' => 'Robin Kluth'],
            ],
        ], [], $docroot);

        $plugins = self::byId($data['plugins'] ?? []);
        T::eq('CA Mover Tuning', $plugins['ca.mover.tuning.plg']['name'] ?? null,
            'the row is titled with its README heading, as the OS Plugins page titles it');
        T::eq('Squid', $plugins['ca.mover.tuning.plg']['author'] ?? null,
            'the manifest author still rides the row');
        T::eq('Nothing to see here', $plugins['ca.update.applications.plg']['name'] ?? null,
            'any plugin is titled from its own README, not only the CA ones');
        T::eq('Appdata Backup', $plugins['appdata.backup.plg']['name'] ?? null,
            'a plugin with no README heading keeps the re-spaced manifest name');
        T::eq('ca.mover.tuning.plg', $plugins['ca.mover.tuning.plg']['id'] ?? null,
            'the raw id is untouched (the icon and the actions resolve against it)');
        threeu_rrmdir($docroot);
    }

    /**
     * The plugin icon the GUI receives: the manifest's own .png resolved
     * against the installed plugin directory — the plugin's RAW manifest name,
     * which is the directory the OS keeps its artwork in (the Appdata Cleanup
     * Plus case; a re-spaced display name would address no directory at all) —
     * a glyph name passed through for the frontend to render, and null when
     * the plugin ships nothing — the row then paints its generic glyph.
     */
    public static function testPluginIconProjection(): void {
        $docroot = threeu_tmpdir('docroot');
        mkdir($docroot . '/plugins/appdata.cleanup.plus/images', 0777, true);
        file_put_contents($docroot . '/plugins/appdata.cleanup.plus/images/appdata.cleanup.plus.png', 'png');
        $data = self::project([
            'plugins' => [
                'appdata.cleanup.plus.plg' => [
                    'name' => 'appdata.cleanup.plus', 'icon' => 'appdata.cleanup.plus.png',
                    'pluginURL' => 'https://raw.githubusercontent.com/example/cleanup/main/x.plg',
                    'repoUrl' => 'https://github.com/example/cleanup',
                ],
                'user.scripts.plg' => ['name' => 'user.scripts', 'icon' => 'file-text-o'],
                'gone.plg' => ['name' => 'gone'],
            ],
        ], [], $docroot);
        $plugins = self::byId($data['plugins'] ?? []);
        T::eq('/plugins/appdata.cleanup.plus/images/appdata.cleanup.plus.png',
            $plugins['appdata.cleanup.plus.plg']['icon'] ?? null,
            'a .png manifest icon projects the installed plugin\'s image path');
        T::eq('https://github.com/example/cleanup', $plugins['appdata.cleanup.plus.plg']['repoUrl'] ?? null,
            'the row subtext carries the source repository');
        T::eq('file-text-o', $plugins['user.scripts.plg']['icon'] ?? null,
            'a glyph manifest icon projects unchanged (the frontend renders the glyph)');
        T::eq(null, $plugins['gone.plg']['icon'] ?? null,
            'no icon attribute and no image on disk → null');
        threeu_rrmdir($docroot);
    }

    /**
     * The plugin row's icon opens the page the OS Plugins page's own
     * icon opens — the manifest's `launch` destination, built the way
     * ShowPlugins.php builds it (a slash, then the attribute). A plugin with no
     * launch page projects null, and the row's icon stays plain artwork: the
     * project's GitHub page is the row's separate repository control.
     */
    public static function testPluginLaunchDestinationProjection(): void {
        $data = self::project([
            'plugins' => [
                '3u.plg' => ['name' => '3u', 'launch' => 'ThreeU'],
                'user.scripts.plg' => ['name' => 'user.scripts', 'launch' => 'Settings/Userscripts'],
                'odd.plg' => ['name' => 'odd', 'launch' => '/Settings/Odd'],
                'solo.plg' => ['name' => 'solo',
                    'repoUrl' => 'https://github.com/example/solo'],
            ],
        ]);
        $plugins = self::byId($data['plugins'] ?? []);
        T::eq('/ThreeU', $plugins['3u.plg']['launchUrl'] ?? null,
            'the launch attribute becomes the href the Plugins page uses');
        T::eq('/Settings/Userscripts', $plugins['user.scripts.plg']['launchUrl'] ?? null,
            'a nested launch page keeps its path');
        T::eq('/Settings/Odd', $plugins['odd.plg']['launchUrl'] ?? null,
            'a manifest that already leads with a slash is not doubled');
        T::eq(null, $plugins['solo.plg']['launchUrl'] ?? null,
            'a plugin with no launch page projects no destination');
        T::eq('https://github.com/example/solo', $plugins['solo.plg']['repoUrl'] ?? null,
            '...while its repository still rides the row for the repository control');
    }

    public static function testContainerChangelogAffordance(): void {
        $data = self::project([
            'containers' => [
                'plex' => [
                    'name' => 'plex', 'image' => 'linuxserver/plex:latest', 'tag' => 'latest',
                    'imageSourceRepo' => 'https://github.com/linuxserver/docker-plex',
                    'template' => '/boot/config/plugins/dockerMan/templates-user/my-plex.xml',
                ],
                'tpl-only' => [
                    'name' => 'tpl-only', 'image' => 'example/thing:latest', 'tag' => 'latest',
                    'template' => '/boot/config/plugins/dockerMan/templates-user/my-thing.xml',
                ],
                'bare' => [
                    'name' => 'bare', 'image' => 'ghcr.io/acme/thing:latest', 'tag' => 'latest',
                ],
            ],
        ]);
        $ctr = self::byId($data['containers'] ?? []);
        foreach (['plex', 'tpl-only', 'bare'] as $id) {
            if (!isset($ctr[$id])) { T::ok(false, "container $id missing from the projection"); return; }
        }
        // the fetch cache is empty in this fixture — a GitHub repo alone
        // offers the changelog button (fetched on demand). A dockerMan
        // template is NOT a source.
        T::ok($ctr['plex']['changelog'] !== null, 'GitHub-repo container offers the changelog affordance while uncached');
        T::ok($ctr['tpl-only']['changelog'] === null,
            'a template-managed container with no repo offers no changelog affordance');
        T::ok($ctr['bare']['changelog'] === null, 'container with neither repo nor template offers no changelog affordance');
    }

    /**
     * A container row whose repository is only in the dockerMan template's
     * <Project> (the reported shape: the image publishes no OCI source label,
     * the installed tag carries no version scheme). The projection must offer
     * the changelog affordance and mark it cached against that repository —
     * the same repo the check phase and get-changelog resolve — and carry the
     * resolved upstream release. A non-GitHub project URL with no template
     * offers nothing.
     */
    public static function testContainerRowResolvesItsProjectRepo(): void {
        $data = self::project([
            'containers' => [
                'agent' => [
                    'name' => 'agent', 'image' => 'nousresearch/hermes-agent:latest-desktop',
                    'tag' => 'latest-desktop', 'registry' => 'docker.io', 'manager' => 'dockerman',
                    'hasTemplate' => true, 'imageSourceRepo' => null,
                    'projectUrl' => 'https://github.com/NousResearch/hermes-agent',
                    'template' => '/boot/config/plugins/dockerMan/templates-user/my-agent.xml',
                    'scheme' => 'digest', 'installedVersion' => null, 'upstreamVersion' => 'v0.22.0',
                    'localDigest' => 'sha256:04c1a71a37da', 'remoteDigest' => 'sha256:7fd67a1490fa',
                    'available' => true,
                ],
                'norepo' => [
                    'name' => 'norepo', 'image' => 'acme/thing:1', 'tag' => '1',
                    'projectUrl' => 'https://gitlab.com/acme/thing',
                ],
            ],
        ], ['gh:NousResearch/hermes-agent' => [
            'fetchedAt' => date('c'), 'ttlHours' => 24, 'source' => 'github-releases',
            'url' => 'https://github.com/NousResearch/hermes-agent/releases/tag/v0.22.0',
            'text' => 'notes', 'tag' => 'v0.22.0',
        ]]);
        $ctr = self::byId($data['containers'] ?? []);
        if (!isset($ctr['agent'], $ctr['norepo'])) {
            T::ok(false, 'container rows missing from the projection');
            return;
        }
        T::eq('https://github.com/NousResearch/hermes-agent', $ctr['agent']['repoUrl'],
            'the row subtext carries the project repository from the template');
        T::eq('v0.22.0', $ctr['agent']['upstreamVersion'],
            'the resolved release reaches the GUI in its own scheme');
        T::ok($ctr['agent']['changelog'] !== null, 'the row offers the changelog affordance');
        T::eq(true, $ctr['agent']['changelog']['cached'],
            'the cached mark is read against the row\'s resolved repository');
        T::eq(null, $ctr['norepo']['changelog'],
            'a row with no GitHub repo and no template offers no changelog affordance');
    }

    /**
     * get-changelog wiring for the diff fallback: the endpoint hands
     * a row with no release notes to the commit-diff fallback of its own repo,
     * and when even that has nothing to compare (no GitHub repo, no version
     * pair) the documented "nothing found" envelope comes back unchanged. The
     * diff itself is unit-tested in ChangelogParseTest; this pins the
     * endpoint's contract and that the fallback never reaches the network for
     * an incomparable row.
     */
    public static function testChangelogFallbackWiring(): void {
        $dir = threeu_tmpdir('apiclog');
        file_put_contents($dir . '/state.json', json_encode([
            'plugins' => [
                // no <CHANGES> upstream (no pluginURL) and one single version:
                // the repo is known, the pair is not — no diff, no fetch
                'flat.plg' => ['name' => 'flat', 'installedVersion' => '1.0.0',
                    'upstreamVersion' => '1.0.0', 'pluginURL' => null,
                    'repoUrl' => 'https://github.com/acme/thing'],
            ],
            'containers' => [
                'bare' => ['name' => 'bare', 'image' => 'acme/thing:1',
                    'imageSourceRepo' => 'https://github.com/acme/thing'],
            ],
        ]));

        [$doc, $stderr] = self::call($dir, ['action' => 'get-changelog', 'type' => 'plugin', 'id' => 'flat.plg']);
        T::ok(is_array($doc) && ($doc['ok'] ?? false) === true,
            'get-changelog answers the envelope on the fallback path' . ($stderr !== '' ? ' (stderr: ' . $stderr . ')' : ''));
        $data = is_array($doc) ? (array)($doc['data'] ?? []) : [];
        T::eq(null, $data['text'] ?? null, 'no changelog and no comparable diff → text is null');
        T::ok(array_key_exists('fetchedAt', $data) && array_key_exists('source', $data),
            'the documented envelope keys survive the fallback path');

        [$doc2] = self::call($dir, ['action' => 'get-changelog', 'type' => 'container', 'id' => 'bare']);
        $data2 = is_array($doc2) ? (array)($doc2['data'] ?? []) : [];
        T::eq(null, $data2['text'] ?? null, 'a container row with no version pair has no diff either');
        threeu_rrmdir($dir);
    }

    /**
     * A failed changelog read tells the dialog WHY. A rate limit is named as
     * one and carries whether a token is set, because that is the cause the
     * reader can act on; a 403 that is a permission refusal is named forbidden
     * and carries no token advice. Neither is confused with "no notes exist".
     */
    public static function testGetChangelogNamesTheReason(): void {
        $setup = function (string $tag, array $answer, array $settings = []): array {
            $dir = threeu_tmpdir('apireason-' . $tag);
            file_put_contents($dir . '/state.json', json_encode(['containers' => [
                'dozzle' => ['name' => 'Dozzle', 'image' => 'amir20/dozzle:latest', 'tag' => 'latest',
                             'upstreamVersion' => '8.5.0',
                             'imageSourceRepo' => 'https://github.com/amir20/dozzle',
                             'manager' => 'dockerman'],
            ]]));
            if ($settings !== []) file_put_contents($dir . '/settings.json', json_encode($settings));
            $fx = $dir . '/fetch.json';
            file_put_contents($fx, json_encode(['releases' => $answer]));
            [$doc] = self::call($dir,
                ['action' => 'get-changelog', 'type' => 'container', 'id' => 'dozzle'],
                null, ['THREEU_FETCH_FIXTURE' => $fx]);
            threeu_rrmdir($dir);
            return (array)($doc['data'] ?? []);
        };

        /* a primary rate limit: 403 with the hourly budget at 0, no token set */
        $data = $setup('limit', ['body' => '{"message":"API rate limit exceeded"}', 'code' => 403,
                                 'headers' => ['x-ratelimit-remaining' => '0']]);
        T::eq(null, $data['text'] ?? null, 'a rate limit leaves no notes');
        T::eq('ratelimited', $data['reason'] ?? null, 'and the response names the reason');
        T::eq(false, $data['tokenSet'] ?? null, 'with no token set, which the dialog turns into advice');
        $said = implode(' | ', (array)($data['narration'] ?? []));
        T::ok(str_contains($said, 'no GitHub token is set'),
            'the narration says a token would help: ' . $said);

        /* the same 403 with a healthy budget is a permission answer */
        $data2 = $setup('forbid', ['body' => '{"message":"Resource not accessible by integration"}',
                                   'code' => 403, 'headers' => ['x-ratelimit-remaining' => '4999']]);
        T::eq('forbidden', $data2['reason'] ?? null, 'a permission 403 is reported as forbidden');
        T::ok(!array_key_exists('tokenSet', $data2), 'and carries no token advice');

        /* with a token, the advice is not repeated */
        $data3 = $setup('token', ['body' => '{"message":"API rate limit exceeded"}', 'code' => 429],
            ['github' => ['token' => 'TESTTOKEN']]);
        T::eq('ratelimited', $data3['reason'] ?? null, 'a token rate limit is still a rate limit');
        T::eq(true, $data3['tokenSet'] ?? null, 'and the response says a token is set');
    }

    /**
     * A changed GitHub token drops every cached fetch failure: the old token may
     * have been rate limited or refused, and the dialog would otherwise repeat
     * that for up to an hour after the user fixed it. Successful entries stay.
     */
    public static function testTokenChangeDropsCachedFetchFailures(): void {
        $dir = threeu_tmpdir('tokdrop');
        [$doc] = self::call($dir, ['action' => 'get-settings']);
        $settings = (array)($doc['data']['settings'] ?? []);
        $settings['github']['token'] = 'TESTTOKEN_A';
        self::call($dir, ['action' => 'save-settings', 'settings' => $settings]);
        file_put_contents($dir . '/cache.json', json_encode([
            'gh:acme/app' => ['fetchedAt' => threeu_now_iso(), 'ttlHours' => 24,
                              'text' => 'notes', 'tag' => 'v1'],
            'ghlist:acme/app' => ['fetchedAt' => threeu_now_iso(), 'ttlHours' => 1,
                                  'error' => 'ratelimited'],
        ]));
        $settings['github']['token'] = 'TESTTOKEN_B';
        [$doc] = self::call($dir, ['action' => 'save-settings', 'settings' => $settings]);
        T::ok(($doc['ok'] ?? false) === true, 'the new token is saved');
        T::eq(['gh:acme/app'], array_keys(threeu_json_read($dir . '/cache.json') ?? []),
            'the cached failure is gone and the saved notes stay');
        threeu_rrmdir($dir);
    }

    /**
     * The ignore action end to end: `set-ignore` writes the list into
     * settings.json on the flash path (the state directory is RAM — the flash
     * file is what survives a reboot), and the next get-status reports the row
     * as ignored and no longer flagged while it keeps its version data.
     */
    public static function testIgnoreActionRoundTrip(): void {
        $dir = threeu_tmpdir('ignore');
        file_put_contents($dir . '/state.json', json_encode([
            'plugins' => [
                'a.plg' => ['name' => 'a', 'installedVersion' => '2026.01.01',
                            'upstreamVersion' => '2026.02.01', 'available' => true,
                            'pluginURL' => 'https://example.test/a.plg'],
                'b.plg' => ['name' => 'b', 'installedVersion' => '1.0.0',
                            'upstreamVersion' => '1.1.0', 'available' => true,
                            'pluginURL' => 'https://example.test/b.plg'],
            ],
            'containers' => [
                'plex' => ['name' => 'plex', 'image' => 'linuxserver/plex:latest', 'tag' => 'latest',
                           'manager' => 'dockerman', 'hasTemplate' => true, 'available' => true,
                           'template' => '/boot/config/plugins/dockerMan/templates-user/my-plex.xml'],
            ],
        ]));

        [$doc] = self::call($dir, ['action' => 'get-status']);
        $before = self::byId((array)($doc['data']['plugins'] ?? []));
        T::eq(false, $before['a.plg']['ignored'] ?? null, 'a fresh row is not ignored');
        T::eq(true, $before['a.plg']['flagged'] ?? null, 'an available plugin is flagged — every item is tracked');

        [$doc, $stderr] = self::call($dir,
            ['action' => 'set-ignore', 'type' => 'plugin', 'id' => 'a.plg', 'ignored' => true]);
        T::ok(($doc['ok'] ?? false) === true,
            'set-ignore plugin answered ok' . ($stderr !== '' ? " (stderr: {$stderr})" : ''));
        T::eq(['a.plg'], $doc['data']['ignored'] ?? null, 'the plugin joined the ignore list');
        [$doc] = self::call($dir,
            ['action' => 'set-ignore', 'type' => 'container', 'id' => 'plex', 'ignored' => true]);
        T::eq(['plex'], $doc['data']['ignored'] ?? null, 'the container joined the ignore list');

        $stored = threeu_json_read($dir . '/settings.json');
        T::eq(['a.plg'], $stored['plugins']['ignored'] ?? null, 'the plugin list is persisted to settings.json');
        T::eq(['plex'], $stored['containers']['ignored'] ?? null, 'the container list is persisted to settings.json');

        // a new api.php process reads the persisted file — the restart case
        [$doc] = self::call($dir, ['action' => 'get-status']);
        $after = self::byId((array)($doc['data']['plugins'] ?? []));
        $ctr = self::byId((array)($doc['data']['containers'] ?? []));
        T::eq(true, $after['a.plg']['ignored'] ?? null, 'after a restart the plugin still reads ignored');
        T::eq(false, $after['a.plg']['flagged'] ?? null, 'an ignored plugin is not an actionable update');
        T::eq(true, $after['a.plg']['available'] ?? null, 'the ignored row keeps its update fact');
        T::eq('2026.02.01', $after['a.plg']['upstreamVersion'] ?? null, 'the ignored row keeps its versions');
        T::eq(false, $after['b.plg']['ignored'] ?? null, 'a sibling plugin is not ignored');
        T::eq(true, $after['b.plg']['flagged'] ?? null, 'a sibling plugin stays flagged');
        T::eq(true, $ctr['plex']['ignored'] ?? null, 'the ignored container reads ignored');
        T::eq(false, $ctr['plex']['flagged'] ?? null, 'an ignored container is not an actionable update');

        // un-ignore puts it back
        [$doc] = self::call($dir,
            ['action' => 'set-ignore', 'type' => 'plugin', 'id' => 'a.plg', 'ignored' => false]);
        T::eq([], $doc['data']['ignored'] ?? null, 'un-ignore empties the plugin list');
        [$doc] = self::call($dir, ['action' => 'get-status']);
        $again = self::byId((array)($doc['data']['plugins'] ?? []));
        T::eq(false, $again['a.plg']['ignored'] ?? null, 'the un-ignored plugin is listed again');
        T::eq(true, $again['a.plg']['flagged'] ?? null, 'the un-ignored plugin is flagged again');

        // refused payloads leave the stored list alone
        foreach ([
            ['action' => 'set-ignore', 'type' => 'plugin', 'id' => 'bad name!', 'ignored' => true],
            ['action' => 'set-ignore', 'type' => 'widget', 'id' => 'a.plg', 'ignored' => true],
            ['action' => 'set-ignore', 'type' => 'plugin', 'id' => 'a.plg', 'ignored' => 'yes'],
        ] as $bad) {
            [$doc] = self::call($dir, $bad);
            T::eq('invalid_payload', $doc['error']['code'] ?? null,
                'refused: ' . json_encode($bad));
        }
        T::eq([], threeu_json_read($dir . '/settings.json')['plugins']['ignored'] ?? null,
            'a refused payload leaves the stored ignore list alone');

        threeu_rrmdir($dir);
    }

    /**
     * Run after Appdata Backup through api.php: on swaps 3U's cron line for the
     * guard line and turns Appdata Backup's own updates off; off puts all of it
     * back; a lost link found on page load turns it off with one notice and a
     * page warning; without Appdata Backup nothing about it shows up.
     */
    public static function testSetAbHookRoundTrip(): void {
        $dir = threeu_tmpdir('abhook-api');
        $ab = threeu_tmpdir('abhook-root');
        mkdir("$ab/boot/config/plugins/appdata.backup", 0755, true);
        $cfgFile = "$ab/boot/config/plugins/appdata.backup/config.json";
        $notices = "$dir/notices";
        $notify = "$dir/notify";
        file_put_contents($notify, "#!/bin/sh\necho \"\$@\" >> " . escapeshellarg($notices) . "\n");
        chmod($notify, 0755);
        $env = ['THREEU_AB_ROOT' => $ab, 'THREEU_NOTIFY_SCRIPT' => $notify];
        $hook = dirname(__DIR__) . '/source/scripts/ab-post-run';

        // without Appdata Backup: no switch to offer, no warning, no notice
        [$doc] = self::call($dir, ['action' => 'get-settings'], null, $env);
        T::eq('missing', $doc['data']['appdataBackup']['state'] ?? null, 'no Appdata Backup: missing');
        T::eq([], $doc['data']['warnings'] ?? null, 'and no warning about it');
        T::eq('0 3 * * *', $doc['data']['cronActive'] ?? null, 'the saved schedule is active');
        T::ok(!is_file($notices), 'and no notice is sent');
        [$doc] = self::call($dir, ['action' => 'set-ab-hook', 'enable' => true], null, $env);
        T::eq('ab_hook_refused', $doc['error']['code'] ?? null, 'turning on is refused');

        touch("$ab/boot/config/plugins/appdata.backup.plg");
        $orig = json_encode(['postRunScript' => '', 'destination' => '/mnt/user/backup',
            'defaults' => ['updateContainer' => 'yes']], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        file_put_contents($cfgFile, $orig);
        [$doc] = self::call($dir, ['action' => 'get-settings'], null, $env);
        T::eq('off', $doc['data']['appdataBackup']['state'] ?? null, 'get-settings reports the hook off');
        [$doc] = self::call($dir, ['action' => 'set-ab-hook', 'enable' => 'yes'], null, $env);
        T::eq('invalid_payload', $doc['error']['code'] ?? null, 'enable must be a boolean');
        [$doc, $stderr] = self::call($dir, ['action' => 'set-ab-hook', 'enable' => true], null, $env);
        T::ok(($doc['ok'] ?? false) === true, 'turning on is accepted' . ($stderr !== '' ? " ($stderr)" : ''));
        T::ok(array_key_exists('cronActive', $doc['data'] ?? []) && $doc['data']['cronActive'] === null,
            'and the answer says no check runs on the schedule');
        T::eq($hook, threeu_json_read($cfgFile)['postRunScript'] ?? null, "Appdata Backup's postRunScript is 3U's hook");
        T::eq('no', threeu_json_read($cfgFile)['defaults']['updateContainer'] ?? null, "and its own updates are off");
        T::ok(str_contains((string)@file_get_contents("$dir/3u.cron"), 'ab-hook guard'), "3U's cron line is the guard");

        // saving 3U's settings while on keeps the guard line and the new schedule
        [$doc] = self::call($dir, ['action' => 'get-settings'], null, $env);
        T::eq('on', $doc['data']['appdataBackup']['state'] ?? null, 'get-settings says on');
        $settings = $doc['data']['settings'];
        $settings['schedule'] = ['preset' => 'weekly', 'cron' => '0 3 * * 0'];
        [$doc] = self::call($dir, ['action' => 'save-settings', 'settings' => $settings], null, $env);
        T::ok(array_key_exists('cronActive', $doc['data'] ?? []) && $doc['data']['cronActive'] === null,
            'a save while on activates no check line');
        T::eq('0 3 * * 0 ' . dirname(__DIR__) . '/source/scripts/3u ab-hook guard --then-check >/dev/null 2>&1',
            trim((string)@file_get_contents("$dir/3u.cron")), 'the guard moves to the new schedule');

        [$doc] = self::call($dir, ['action' => 'set-ab-hook', 'enable' => false], null, $env);
        T::ok(($doc['ok'] ?? false) === true, 'turning off is accepted');
        T::eq('0 3 * * 0', $doc['data']['cronActive'] ?? null, 'and the saved schedule is active again');
        T::eq($orig, file_get_contents($cfgFile), "Appdata Backup's file is back byte for byte");

        // on again, then Appdata Backup is removed: the next page load turns it off and says so
        self::call($dir, ['action' => 'set-ab-hook', 'enable' => true], null, $env);
        unlink("$ab/boot/config/plugins/appdata.backup.plg");
        unlink($cfgFile);
        [$doc] = self::call($dir, ['action' => 'get-settings'], null, $env);
        T::eq('missing', $doc['data']['appdataBackup']['state'] ?? null, 'Appdata Backup gone: missing');
        T::ok(str_contains(implode(' ', $doc['data']['warnings'] ?? []), 'Run after Appdata Backup was turned off'),
            'the page warns that it was turned off');
        T::eq('0 3 * * 0', $doc['data']['cronActive'] ?? null, 'and the saved schedule is active again');
        T::eq(1, substr_count((string)@file_get_contents($notices), '3U: Back on its own schedule'), 'one notification');
        // a page load fires get-settings more than once: the later ones say it too, for a day
        [$doc] = self::call($dir, ['action' => 'get-settings'], null, $env);
        T::ok(str_contains(implode(' ', $doc['data']['warnings'] ?? []), 'Appdata Backup is not installed'),
            'the next page load still says why');
        T::eq(1, substr_count((string)@file_get_contents($notices), '3U: Back on its own schedule'), 'and sends no second notice');
        $rec = threeu_json_read("$dir/ab-hook-fellback.json");
        $rec['at'] -= AppdataBackupHook::FELL_BACK_SHOWN + 1;
        file_put_contents("$dir/ab-hook-fellback.json", json_encode($rec));
        [$doc] = self::call($dir, ['action' => 'get-settings'], null, $env);
        T::eq([], $doc['data']['warnings'] ?? null, 'a day later the page no longer says it');

        touch("$ab/boot/config/plugins/appdata.backup.plg");
        file_put_contents($cfgFile, json_encode(['postRunScript' => '/boot/config/mine.sh']));
        $before = file_get_contents($cfgFile);
        [$doc] = self::call($dir, ['action' => 'set-ab-hook', 'enable' => true], null, $env);
        T::eq('ab_hook_refused', $doc['error']['code'] ?? null, "a user's own script is refused");
        T::eq($before, file_get_contents($cfgFile), 'and left byte for byte');
        threeu_rrmdir($dir);
        threeu_rrmdir($ab);
    }

    /**
     * The guard's cron line stands in for the scheduled check. When it finds the link lost it falls
     * back and runs that check at once, so the day it notices is not a day without a check. 3U's run
     * lock is held here, so the check stops at once with exit 2 (busy) and needs no network.
     */
    public static function testGuardCronLineRunsTheDueCheck(): void {
        $dir = threeu_tmpdir('abguard-cli');
        $ab = threeu_tmpdir('abguard-root');
        mkdir("$ab/boot/config/plugins/appdata.backup", 0755, true);
        touch("$ab/boot/config/plugins/appdata.backup.plg");
        $cfgFile = "$ab/boot/config/plugins/appdata.backup/config.json";
        file_put_contents($cfgFile, json_encode(['postRunScript' => '', 'defaults' => ['updateContainer' => 'yes']],
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        $notify = "$dir/notify";
        file_put_contents($notify, "#!/bin/sh\nexit 0\n");
        chmod($notify, 0755);
        $env = ['THREEU_AB_ROOT' => $ab, 'THREEU_NOTIFY_SCRIPT' => $notify];
        self::call($dir, ['action' => 'set-ab-hook', 'enable' => true], null, $env);
        $root = dirname(__DIR__);
        $cli = function (array $args) use ($root, $dir, $env): array {
            $cmd = 'THREEU_PLUGIN_DIR=' . escapeshellarg($root . '/source') . ' THREEU_STATE_DIR=' . escapeshellarg($dir)
                . ' THREEU_FLASH_DIR=' . escapeshellarg($dir);
            foreach ($env as $k => $v) $cmd .= " $k=" . escapeshellarg($v);
            $cmd .= ' ' . escapeshellarg($root . '/tools/php') . ' ' . escapeshellarg($root . '/source/scripts/3u');
            foreach ($args as $a) $cmd .= ' ' . escapeshellarg($a);
            exec($cmd . ' 2>&1', $out, $code);
            return [implode("\n", $out), $code];
        };
        $lock = fopen("$dir/3u.lock", 'c');
        flock($lock, LOCK_EX);
        [$out, $code] = $cli(['ab-hook', 'guard', '--then-check']);
        T::eq(0, $code, 'control: while the link holds the guard line runs no check' . ($code ? " ($out)" : ''));
        $cfg = threeu_json_read($cfgFile);
        $cfg['postRunScript'] = '';
        file_put_contents($cfgFile, json_encode($cfg, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        [$out, $code] = $cli(['ab-hook', 'guard', '--then-check']);
        T::ok(str_contains($out, 'turned off'), 'link lost: the guard falls back');
        T::eq(2, $code, 'and runs the check that was due (here busy: the test holds the run lock)');
        T::ok(str_contains((string)@file_get_contents("$dir/3u.cron"), 'check --auto'), 'and the check is back on the schedule');
        // a guard line left behind while the setting is off (its rewrite failed): the check still runs
        file_put_contents("$dir/3u.cron", "0 3 * * * x ab-hook guard --then-check\n");
        [$out, $code] = $cli(['ab-hook', 'guard', '--then-check']);
        T::eq(2, $code, 'a guard line left behind while off still runs the due check');
        T::ok(str_contains((string)@file_get_contents("$dir/3u.cron"), 'check --auto'), 'and puts the check line back');
        flock($lock, LOCK_UN); fclose($lock);
        threeu_rrmdir($dir);
        threeu_rrmdir($ab);
    }

    /**
     * The optional GitHub token is write-only through api.php: save-settings
     * persists it to settings.json on the flash path; get-settings says only
     * THAT one is stored (tokenSet), never its value; an empty field keeps it,
     * clearToken removes it; and get-status never carries it.
     */
    public static function testGithubTokenSettingsRoundTrip(): void {
        $dir = threeu_tmpdir('gh-token');
        $token = 'TESTTOKEN0123456789';

        [$doc, $stderr] = self::call($dir, ['action' => 'get-settings']);
        T::ok(is_array($doc) && ($doc['ok'] ?? false) === true,
            'get-settings answered the envelope' . ($stderr !== '' ? " (stderr: $stderr)" : ''));
        $settings = (array)($doc['data']['settings'] ?? []);
        T::eq('', $settings['github']['token'] ?? null, 'a fresh install defaults the token to empty');

        $settings['github']['token'] = $token;
        [$doc, $stderr] = self::call($dir, ['action' => 'save-settings', 'settings' => $settings]);
        T::ok(($doc['ok'] ?? false) === true,
            'save-settings accepts github.token' . ($stderr !== '' ? " (stderr: $stderr)" : ''));
        $stored = threeu_json_read($dir . '/settings.json');
        T::eq($token, $stored['github']['token'] ?? null, 'the token is persisted to settings.json');

        // a new api.php process reads the stored file, and keeps it there
        [$doc] = self::call($dir, ['action' => 'get-settings']);
        T::eq('', $doc['data']['settings']['github']['token'] ?? null,
            'get-settings never returns the token value');
        T::eq(true, $doc['data']['tokenSet'] ?? null, 'get-settings says a token is stored');
        T::ok(!str_contains((string)json_encode($doc), $token), 'the token appears nowhere in get-settings');

        // the form posts back what it was served: the empty field keeps the token
        $served = (array)($doc['data']['settings'] ?? []);
        $served['releaseAge']['pluginMinDays'] = 3;
        [$doc] = self::call($dir, ['action' => 'save-settings', 'settings' => $served]);
        T::ok(($doc['ok'] ?? false) === true, 'a save with the empty token field is accepted');
        T::eq(true, $doc['data']['tokenSet'] ?? null, 'and reports the token still stored');
        T::eq($token, threeu_json_read($dir . '/settings.json')['github']['token'] ?? null,
            'an empty token field keeps the stored token');

        // a refused payload leaves the stored value alone
        $bad = $served;
        $bad['github']['token'] = 42;
        [$doc] = self::call($dir, ['action' => 'save-settings', 'settings' => $bad]);
        T::eq('invalid_payload', $doc['error']['code'] ?? null, 'a non-string token is refused');
        T::eq($token, threeu_json_read($dir . '/settings.json')['github']['token'] ?? null,
            'a refused save leaves the stored token alone');

        // clearToken removes it
        [$doc] = self::call($dir, ['action' => 'save-settings', 'settings' => $served, 'clearToken' => true]);
        T::eq(false, $doc['data']['tokenSet'] ?? null, 'clearToken reports no token stored');
        T::eq('', threeu_json_read($dir . '/settings.json')['github']['token'] ?? null,
            'clearToken removes the stored token');
        $settings['github']['token'] = $token;
        self::call($dir, ['action' => 'save-settings', 'settings' => $settings]);

        // get-status never returns the token
        [$doc] = self::call($dir, ['action' => 'get-status']);
        T::ok(($doc['ok'] ?? false) === true, 'get-status still answers ok');
        T::ok(!str_contains((string)json_encode($doc), $token),
            'get-status never returns the token');

        threeu_rrmdir($dir);
    }

    /**
     * The digest tooltip. The version columns show the digest's last
     * six digits (threeu_short_digest), so the whole hash rides the document
     * beside it — the frontend puts it on the text it was cut from. A row with
     * no digest carries neither field.
     */
    public static function testDigestTooltipCarriesTheWholeHash(): void {
        $local = 'sha256:0f1e2d3c4b5a6d7e8f90a1b2c3d4e5f60718293a4b5c6d7e8f90a1b2c3d4e5f6';
        $remote = 'sha256:9a8b7c6d5e4f3a2b1c0d9e8f7a6b5c4d3e2f1a0b9c8d7e6f5a4b3c2d1e0f9a8b';
        $data = self::project([
            'containers' => [
                'drift' => [
                    'name' => 'drift', 'image' => 'acme/thing:latest', 'tag' => 'latest',
                    'scheme' => 'digest', 'localDigest' => $local, 'remoteDigest' => $remote,
                    'available' => true,
                ],
                'nohash' => [
                    'name' => 'nohash', 'image' => 'acme/plain:1', 'tag' => '1',
                ],
            ],
        ]);
        $ctr = self::byId($data['containers'] ?? []);
        if (!isset($ctr['drift'], $ctr['nohash'])) {
            T::ok(false, 'container rows missing from the projection');
            return;
        }
        T::eq('d4e5f6', $ctr['drift']['localDigest'],
            'the column value stays the last six digest digits');
        T::eq($local, $ctr['drift']['localDigestFull'] ?? null,
            'the whole installed digest rides the row for the tooltip');
        T::eq('0f9a8b', $ctr['drift']['remoteDigest'],
            'the upstream digest is shortened the same way');
        T::eq($remote, $ctr['drift']['remoteDigestFull'] ?? null,
            'and its whole hash rides the row too');
        T::eq(null, $ctr['nohash']['localDigestFull'] ?? null,
            'a row with no local digest carries no full value');
        T::eq(null, $ctr['nohash']['remoteDigestFull'] ?? null,
            'and none for the upstream side either');
    }

    /**
     * A release from today is 0 whole days old, which reads
     * "0d"; the projection carries the hours beside it so the column can show
     * "5h" instead. A row with no determinable date carries neither.
     */
    public static function testSubDayAgeIsProjectedInHours(): void {
        $now = time();
        $data = self::project([
            'plugins' => [
                'fresh.plg' => [
                    'name' => 'fresh', 'installedVersion' => '2026.01.01',
                    'upstreamVersion' => '2026.10.17', 'available' => true,
                    'releaseTs' => $now - 5 * 3600,
                ],
                'old.plg' => [
                    'name' => 'old', 'installedVersion' => '2026.01.01',
                    'upstreamVersion' => '2026.10.14', 'available' => true,
                    'releaseTs' => $now - 3 * 86400,
                ],
                'undated.plg' => [
                    'name' => 'undated', 'installedVersion' => '2026.10.17',
                    'upstreamVersion' => null, 'available' => false,
                ],
            ],
        ]);
        $rows = self::byId($data['plugins'] ?? []);
        if (!isset($rows['fresh.plg'], $rows['old.plg'], $rows['undated.plg'])) {
            T::ok(false, 'plugin rows missing from the projection');
            return;
        }
        T::eq(0, $rows['fresh.plg']['ageDays'], 'a release from today is 0 whole days');
        T::eq(5, $rows['fresh.plg']['ageHours'], '...and carries the hours the column shows instead');
        T::eq(3, $rows['old.plg']['ageDays'], 'a three-day-old release keeps its day count');
        T::eq(72, $rows['old.plg']['ageHours'], '...with the same span in hours beside it');
        T::eq(null, $rows['undated.plg']['ageHours'] ?? null, 'no determinable date ⇒ no hours');
    }

    /**
     * The age is a persistent gauge of how old the upstream version is, not a
     * marker of a pending update: a row that is already up to date keeps its
     * release stamp and the column keeps counting from it.
     */
    public static function testAgeSurvivesAnUpdate(): void {
        $now = time();
        $data = self::project([
            'containers' => [
                'dawarich' => [
                    'name' => 'dawarich', 'image' => 'freikin/dawarich:latest',
                    'tag' => 'latest', 'manager' => 'dockerman',
                    'installedVersion' => '1.22.0', 'upstreamVersion' => '1.22.0',
                    'available' => false, 'releaseTs' => $now - 6 * 86400,
                    'firstSeenTs' => null,
                ],
            ],
        ]);
        $rows = self::byId($data['containers'] ?? []);
        T::ok(isset($rows['dawarich']), 'the container row is projected');
        if (!isset($rows['dawarich'])) return;
        T::eq(false, $rows['dawarich']['available'], 'nothing is pending on this row');
        T::eq(6, $rows['dawarich']['ageDays'], 'and the age still gauges the installed version');
        T::eq(144, $rows['dawarich']['ageHours'], 'to the hour, from the release stamp');
        T::eq('release', $rows['dawarich']['ageSource'],
            'and says the span comes from the release date, so the hover can name it');
    }

    /**
     * The other span: no publish date behind the row, so the age measures how
     * long the update has been advertised, and the payload says so.
     */
    public static function testAnUndatedUpdateAgesFromFirstSeen(): void {
        $now = time();
        $data = self::project([
            'containers' => [
                'undated' => [
                    'name' => 'undated', 'image' => 'acme/thing:latest', 'tag' => 'latest',
                    'manager' => 'dockerman', 'installedVersion' => '1.0', 'upstreamVersion' => '1.1',
                    'available' => true, 'releaseTs' => null,
                    'firstSeenTs' => $now - 2 * 86400,
                ],
            ],
        ]);
        $rows = self::byId($data['containers'] ?? []);
        T::ok(isset($rows['undated']), 'the undated row is projected');
        if (!isset($rows['undated'])) return;
        T::eq(2, $rows['undated']['ageDays'], 'the age counts from the first sighting');
        T::eq('seen', $rows['undated']['ageSource'], 'and the payload names that span');
    }

    /**
     * The last completed update run is part of the status
     * document — the UI dates an update from it, and recognises a run whose
     * DONE line never arrived against it.
     */
    public static function testLastUpdateRecordIsProjected(): void {
        $rec = [
            'ts' => '2026-10-18T10:03:00Z', 'mode' => 'update',
            'attempted' => ['a.plg'], 'updated' => ['a.plg'],
            'skipped' => [], 'failures' => [],
        ];
        $data = self::project(['plugins' => [], 'lastUpdate' => $rec]);
        T::eq($rec, $data['lastUpdate'] ?? null,
            'get-status carries the last update run record');
        $none = self::project(['plugins' => []]);
        T::eq(null, $none['lastUpdate'] ?? null, 'no update run yet reports null');
    }

    /**
     * A stranded `checking` flag must not read as a live run.
     *
     * `Check::run` writes state.checking=true before its phases and clears it
     * after them, so a process that dies between those writes (a fatal in the
     * narration path — helpers.php documents exactly that — or an OOM kill)
     * leaves the flag true with a pid that no longer exists. Every refresh
     * control on every tab is greyed and made unpressable for as long as
     * get-status reports checking=true, so a stranded flag is a Refresh button
     * that answers no click again until the server reboots (the state is RAM).
     *
     * The recorded pid is the evidence: /proc/<pid> exists only while the
     * process does, so a missing directory means the run is over and the flag
     * is stale.
     */
    public static function testStrandedCheckingFlagIsNotReportedAsRunning(): void {
        // the liveness check reads /proc, which Unraid has and macOS does not
        if (!is_dir('/proc/self')) { T::ok(true, 'skipped: no /proc on this host'); return; }
        $dead = self::deadPid();

        // the stranded case: the flag is set, the pid is gone
        $data = self::project(['plugins' => [], 'checking' => true, 'checkingPid' => $dead]);
        T::eq(false, $data['checking'] ?? null,
            'a checking flag whose pid is gone reports as not running');

        // a live run still reports as running: a stand-in process whose
        // command line names the runner, as a real run's does
        $proc = proc_open(['bash', '-c', 'exec -a /usr/local/emhttp/plugins/3u/scripts/3u sleep 30'], [], $pipes);
        $runPid = (int)proc_get_status($proc)['pid'];
        usleep(100000);
        $live = self::project(['plugins' => [], 'checking' => true, 'checkingPid' => $runPid]);
        T::eq(true, $live['checking'] ?? null, 'a checking flag whose pid is alive reports as running');
        // a pid that is alive but belongs to another program is a recycled pid
        $other = self::project(['plugins' => [], 'checking' => true, 'checkingPid' => getmypid()]);
        T::eq(false, $other['checking'] ?? null, 'a checking flag whose pid now runs another program is stale');
        proc_terminate($proc);
        proc_close($proc);

        // an idle document is unaffected
        $idle = self::project(['plugins' => [], 'checking' => false, 'checkingPid' => null]);
        T::eq(false, $idle['checking'] ?? null, 'an idle document still reports not running');
    }

    /** A pid nothing can be running under: past the highest one in /proc. */
    private static function deadPid(): int {
        $dead = 999999;
        while (is_dir('/proc/' . $dead)) { $dead++; }
        return $dead;
    }

    /** A Docker Hub image's registry button opens the image's own Hub page. */
    public static function testHubUrlNamesTheImagesOwnPage(): void {
        $hub = fn (string $image) => threeu_registry_link($image)['url'] ?? null;
        T::eq('https://hub.docker.com/r/photoprism/photoprism',
            $hub('photoprism/photoprism:latest'), 'an owner/repo image maps to /r/');
        T::eq('https://hub.docker.com/_/mariadb',
            $hub('mariadb'), 'an official image maps to /_/ and needs no tag');
        T::eq('https://hub.docker.com/_/ubuntu',
            $hub('ubuntu:26.04'), 'an official image with a tag maps to /_/ too');
        T::eq('https://hub.docker.com/_/nginx',
            $hub('docker.io/nginx'), 'an explicit docker.io host still maps an official image to /_/');
        T::eq('https://hub.docker.com/_/nginx',
            $hub('docker.io/library/nginx'), 'the library/ prefix maps to /_/ on the explicit host too');
        T::ok(!str_starts_with((string)$hub('ghcr.io/acme/app:1.2.3'), 'https://hub.docker.com/'),
            'a non-Hub image gets no Hub link');
        T::eq(null, threeu_registry_link(''), 'no image, no link');
    }

    /**
     * The registry descriptor (`registryLink`) the row's outward button renders:
     * the page of the registry the image is actually pulled from, its glyph id
     * and the hover title, resolved in api.php from the image reference. One
     * case per common registry, plus a host 3U knows no page shape for.
     * The old forum fallback is gone: `supportUrl` still rides the payload but
     * the descriptor is what the row reads.
     */
    public static function testRegistryLinkDescriptorCoversEveryHost(): void {
        $data = self::project(['containers' => [
            'official' => ['name' => 'official', 'image' => 'mariadb:11'],
            'photoprism' => ['name' => 'photoprism', 'image' => 'photoprism/photoprism:latest'],
            'immich' => ['name' => 'immich', 'image' => 'ghcr.io/imagegenius/immich:release'],
            'plex' => ['name' => 'plex', 'image' => 'lscr.io/linuxserver/plex:latest',
                'supportUrl' => 'https://example.test/t/plex'],
            'quay' => ['name' => 'quay', 'image' => 'quay.io/prometheus/node-exporter:v1.8.0'],
        ]]);
        $ctr = self::byId($data['containers'] ?? []);
        foreach (['official', 'photoprism', 'immich', 'plex', 'quay'] as $id) {
            if (!isset($ctr[$id])) { T::ok(false, "container $id missing from the projection"); return; }
        }

        // docker.io, the default registry: a bare name and an owner/repo image
        T::eq(['host' => 'docker.io', 'url' => 'https://hub.docker.com/_/mariadb',
                'glyph' => 'docker', 'title' => 'Docker Hub: open the image page'],
            $ctr['official']['registryLink'],
            'a bare image name projects the Docker Hub official-image page with the whale glyph');
        T::eq('https://hub.docker.com/r/photoprism/photoprism',
            $ctr['photoprism']['registryLink']['url'] ?? null,
            'an owner/repo image on Docker Hub projects its /r/ page');

        // ghcr.io: the owner's package list, the only page derivable from the ref
        T::eq('ghcr.io', $ctr['immich']['registryLink']['host'] ?? null,
            'a ghcr.io image reports its registry host');
        T::eq('https://github.com/imagegenius/immich/pkgs/container/immich',
            $ctr['immich']['registryLink']['url'] ?? null,
            'a ghcr.io image projects its own namespace package page');
        T::eq('cubes', $ctr['immich']['registryLink']['glyph'] ?? null,
            '...with the packages glyph, which is NOT the repository octocat');
        T::eq('GitHub Container Registry: open the package page',
            $ctr['immich']['registryLink']['title'] ?? null,
            '...and a title that names the registry, not the forum');

        // the owner is the FIRST repo segment, so a nested path still names it
        T::eq('https://github.com/org/app/pkgs/container/app',
            threeu_registry_link('ghcr.io/org/team/app:tag')['url'] ?? null,
            'a nested ghcr reference resolves the first segment as owner');
        // the package page when the row knows the source repository
        T::eq('https://github.com/firecrawl/firecrawl/pkgs/container/firecrawl',
            threeu_registry_link('ghcr.io/firecrawl/firecrawl:latest', null,
                'https://github.com/firecrawl/firecrawl')['url'] ?? null,
            'a ghcr row whose project URL is a GitHub repo opens that repo\'s package page');
        T::eq('https://github.com/gchq/CyberChef/pkgs/container/cyberchef',
            threeu_registry_link('ghcr.io/gchq/cyberchef:latest',
                'https://github.com/gchq/CyberChef/')['url'] ?? null,
            'the image source label wins, and a trailing slash does not double up');
        T::eq('https://github.com/aalmenar/baikal-docker/pkgs/container/baikal',
            threeu_registry_link('ghcr.io/aalmenar/baikal:latest', null,
                'https://github.com/aalmenar/baikal-docker/pkgs/container/baikal')['url'] ?? null,
            'a project URL that is already a package page is not suffixed twice');
        // a third-party image: the source label names the UPSTREAM app, so the
        // button must open the image's own namespace, never the app's repo
        T::eq('https://github.com/imagegenius/immich/pkgs/container/immich',
            threeu_registry_link('ghcr.io/imagegenius/immich:release', null,
                'https://github.com/immich-app/immich')['url'] ?? null,
            'a third-party image ignores the upstream app source and opens its own namespace');

        // lscr.io: the LinuxServer PACKAGE page, not the documentation site
        T::eq('https://github.com/linuxserver/docker-plex/pkgs/container/plex',
            $ctr['plex']['registryLink']['url'] ?? null,
            'an lscr.io image projects the LinuxServer package page on GitHub Packages');
        T::eq('cubes', $ctr['plex']['registryLink']['glyph'] ?? null,
            '...with the packages glyph, the same destination a ghcr row opens');
        T::eq('LinuxServer: open the image page', $ctr['plex']['registryLink']['title'] ?? null,
            '...titled LinuxServer');
        T::eq('https://example.test/t/plex', $ctr['plex']['supportUrl'] ?? null,
            'supportUrl stays in the payload for other surfaces');

        // any other host: the registry's own repository page
        T::eq('https://quay.io/prometheus/node-exporter',
            $ctr['quay']['registryLink']['url'] ?? null,
            'an unknown host projects its own repository page');
        T::eq('cube', $ctr['quay']['registryLink']['glyph'] ?? null,
            '...with the generic cube glyph');
        T::eq('quay.io: open the registry page', $ctr['quay']['registryLink']['title'] ?? null,
            '...and a title naming that host');

        T::ok(!array_key_exists('hubUrl', $ctr['official']), 'the payload carries no separate hubUrl');

        // the descriptor is parsed from the reference, not from `registry`
        T::eq('https://github.com/acme/app/pkgs/container/app',
            threeu_registry_link('ghcr.io/acme/app@sha256:' . str_repeat('a', 64))['url'] ?? null,
            'a digest-pinned reference resolves the same page; the digest never reaches the URL');
        T::eq('https://registry.example:5000/team/app',
            threeu_registry_link('registry.example:5000/team/app:1.0')['url'] ?? null,
            'a host:port reference keeps its port and drops only the tag');
        T::eq(null, threeu_registry_link(''), 'no image, no descriptor');
    }

    /** "no update path" projects as the unmanaged error code; a container the
     *  OS itself manages never earns that code — its missing template is a
     *  warning, because a template link the OS's cache lost is not proof that
     *  nothing manages the container. */
    public static function testNoTemplateAndNoStackProjectsAsUnmanaged(): void {
        /* the frontend never derives the state — it reads row.error */
        T::eq('unmanaged', threeu_container_error(null, 'none', false), 'no template, no stack: unmanaged');
        T::eq(null, threeu_container_error(null, 'dockerman', false),
            'a container the OS labels dockerman is managed: no error');
        T::eq('template-missing', threeu_container_warning(null, 'dockerman', false),
            'its missing template is a warning instead');
        T::eq(null, threeu_container_warning(null, 'none', false),
            'an unmanaged container says so in the error, not twice');
        T::eq(null, threeu_container_warning(null, 'dockerman', true),
            'a template link means nothing is missing');
        T::eq(null, threeu_container_warning('no-plane-entry', 'dockerman', false),
            'a warning never replaces an error');
        T::eq(null, threeu_container_error(null, 'composeman', false), 'a Compose stack is an update path');
        T::eq(null, threeu_container_error(null, 'dockerman', true), 'a template is an update path');
        T::eq(null, threeu_container_warning(null, 'composeman', false), 'a Compose stack warns about nothing');
    }

    /**
     * A changelog fetch narrates (404s, rate limits) and those lines
     * used to be ECHOED before the JSON envelope, so the browser got an
     * unparseable body and said "the backend returned an unexpected response".
     * The response must stay one JSON document, and the narration now rides
     * inside it.
     */
    public static function testGetChangelogStaysPureJsonAndCarriesItsWarnings(): void {
        $dir = threeu_tmpdir('apicl');
        file_put_contents($dir . '/state.json', json_encode(['containers' => [
            'a-eye' => [
                'name' => 'a-eye', 'image' => 'spaceinvaderone/a-eye:latest', 'tag' => 'latest',
                'installedVersion' => 'latest', 'upstreamVersion' => 'latest',
                'imageSourceRepo' => 'https://github.com/SpaceinvaderOne/a-eye',
                'manager' => 'dockerman',
            ],
        ]]));
        $fx = $dir . '/fetch.json';
        file_put_contents($fx, json_encode([
            'releases?per_page=10' => ['body' => '{"message":"Not Found"}', 'code' => 404],
        ]));

        [$doc, $stderr, $raw] = self::call($dir,
            ['action' => 'get-changelog', 'type' => 'container', 'id' => 'a-eye'],
            null, ['THREEU_FETCH_FIXTURE' => $fx]);
        threeu_rrmdir($dir);

        T::ok(is_array(json_decode((string)$raw, true)),
            'stdout is one JSON document, with no narration echoed in front of it'
            . ($stderr !== '' ? ' (stderr: ' . $stderr . ')' : ''));
        T::eq('{', substr(ltrim((string)$raw), 0, 1),
            'the body starts at the JSON envelope, with nothing printed before it');
        T::eq(null, $doc['data']['text'] ?? null, 'the row has no changelog to show');
        $said = implode(' | ', (array)($doc['data']['narration'] ?? []));
        T::ok(str_contains($said, 'answers 404') || str_contains($said, 'answered HTTP 404'),
            'and the fetch warnings come back in the payload: ' . $said);
    }
}
