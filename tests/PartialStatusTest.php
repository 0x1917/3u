<?php
/**
 * PartialStatusTest — an ITEM-level upstream failure must not become a
 * run-level `lastError: 'partial'` (the landing page's persistent "Last check
 * reported: partial": one plugin with a dead or moved pluginURL would keep the
 * error up for good); a phase that resolves NOTHING stays a genuine partial
 * failure.
 *
 * Drives Check::run() with injected paths, an injected CLI executor, and an
 * injected fetcher: no live server, no shell primitive ever runs.
 */
final class PartialStatusTest {
    /** Scratch box: varlog plugins, staged upstreams, docker/status stubs. */
    private static function fixture(array $plugins): string {
        $dir = threeu_tmpdir('partial');
        foreach (['varlog', 'tmp', 'flash', 'state'] as $d) { mkdir($dir . '/' . $d, 0777, true); }
        file_put_contents($dir . '/docker.json', '{}');
        file_put_contents($dir . '/update-status.json', '{}');
        file_put_contents($dir . '/defaults.json', json_encode(['version' => 1]));
        foreach ($plugins as $id => $staged) {
            // $staged: true = the upstream manifest is in /tmp/plugins,
            //          false = the upstream download failed (404/moved),
            //          null  = the plugin carries no pluginURL at all.
            $url = $staged === null ? '' : ' pluginURL="https://example.invalid/' . $id . '"';
            file_put_contents($dir . '/varlog/' . $id,
                '<?xml version="1.0"?>' . "\n"
                . '<PLUGIN name="' . $id . '" version="2026.01.01"' . $url . ' min="6.0">'
                . '<CHANGES>### 2026.01.01</CHANGES></PLUGIN>');
            if ($staged === true) {
                file_put_contents($dir . '/tmp/' . $id,
                    '<?xml version="1.0"?>' . "\n"
                    . '<PLUGIN name="' . $id . '" version="2026.02.01" min="6.0">'
                    . '<CHANGES>### 2026.02.01</CHANGES></PLUGIN>');
            }
        }
        return $dir;
    }

    /** Run one full check against the scratch box; returns [state, exit code]. */
    private static function run(string $dir): array {
        $exec = function (string $cmd) {
            if (str_contains($cmd, 'pgrep --ns')) return ["111\n222", 0]; // docker up (2 hits)
            return ['', 0];
        };
        $fetcher = fn (string $url) => ['body' => '{}', 'code' => 200];   // network up
        $check = new Check([
            'stateDir'      => $dir . '/state',
            'stateFile'     => $dir . '/state/state.json',
            'lockFile'      => $dir . '/state/3u.lock',
            'settingsFile'  => $dir . '/flash/settings.json',
            'defaultsFile'  => $dir . '/defaults.json',
            'flashDir'      => $dir . '/flash',
            'cronFile'      => $dir . '/flash/3u.cron',
            'varLogPlugins' => $dir . '/varlog',
            'tmpPlugins'    => $dir . '/tmp',
            'dockerJson'    => $dir . '/docker.json',
            'updateStatus'  => $dir . '/update-status.json',
            'unraidVersion' => $dir . '/unraid-version',
            'pluginCli'     => $dir . '/plugin-cli',
            'dockerupdate'  => $dir . '/dockerupdate',
        ], $exec, $fetcher);
        $code = $check->run(false);
        return [threeu_json_read($dir . '/state/state.json') ?? [], $code];
    }

    public static function testItemLevelUpstreamFailureIsNotARunFailure(): void {
        $dir = self::fixture([
            'alpha.plg' => true,    // pluginURL + staged upstream: checkable
            'dead.plg'  => false,   // pluginURL, upstream 404/moved: item condition
            'nourl.plg' => null,    // no pluginURL: listed, never updatable
        ]);
        [$state, $code] = self::run($dir);

        T::eq(0, $code, 'a single unreachable upstream does not fail the run');
        T::ok(array_key_exists('lastError', $state), 'the run wrote a lastError field');
        T::eq(null, $state['lastError'], 'no run-level partial state for item data');
        T::eq('no-upstream', $state['plugins']['dead.plg']['error'] ?? null,
            'the row carries its own no-upstream error');
        T::eq(null, $state['plugins']['dead.plg']['upstreamVersion'],
            'the unreachable row has no upstream version');
        T::eq('2026.02.01', $state['plugins']['alpha.plg']['upstreamVersion'] ?? null,
            'the healthy row keeps its upstream version');
        T::eq(null, $state['plugins']['alpha.plg']['error'], 'the healthy row is clean');
        T::eq('no-pluginURL', $state['plugins']['nourl.plg']['warning'] ?? null,
            'a plugin without pluginURL is listed as such');
        $installed = gmmktime(0, 0, 0, 1, 1, 2026);
        T::eq($installed, $state['plugins']['dead.plg']['releaseTs'] ?? null,
            'an unreachable upstream still dates the installed CalVer version');
        T::eq($installed, $state['plugins']['nourl.plg']['releaseTs'] ?? null,
            'so does a plugin without pluginURL');
        T::eq(gmmktime(0, 0, 0, 2, 1, 2026), $state['plugins']['alpha.plg']['releaseTs'] ?? null,
            'an offered update is dated by the upstream version');
        threeu_rrmdir($dir);
    }

    /** an upstream manifest older than the installed one dates the installed version. */
    public static function testLaggingUpstreamDatesTheInstalledVersion(): void {
        $dir = self::fixture(['ahead.plg' => true]);
        file_put_contents($dir . '/tmp/ahead.plg',
            '<?xml version="1.0"?>' . "\n"
            . '<PLUGIN name="ahead.plg" version="2025.06.21" min="6.0">'
            . '<CHANGES>### 2025.06.21</CHANGES></PLUGIN>');
        [$state] = self::run($dir);

        T::eq(false, $state['plugins']['ahead.plg']['available'] ?? null,
            'an older upstream is not an update');
        T::eq(gmmktime(0, 0, 0, 1, 1, 2026), $state['plugins']['ahead.plg']['releaseTs'] ?? null,
            'the age is the installed version\'s, not the lagging upstream\'s');
        threeu_rrmdir($dir);
    }

    public static function testPhaseThatResolvesNothingIsStillPartial(): void {
        $dir = self::fixture(['alpha.plg' => false, 'beta.plg' => false]);
        [$state, $code] = self::run($dir);

        T::eq(3, $code, 'a plugin phase that resolved nothing exits 3 (partial failures)');
        T::eq('partial', $state['lastError'] ?? null,
            'the genuine phase failure still reports partial');
        threeu_rrmdir($dir);
    }

    public static function testAllUpstreamsResolvingKeepsTheRunClean(): void {
        $dir = self::fixture(['alpha.plg' => true, 'beta.plg' => true]);
        [$state, $code] = self::run($dir);

        T::eq(0, $code, 'a healthy phase exits 0');
        T::eq(null, $state['lastError'], 'a healthy phase writes no error state');
        threeu_rrmdir($dir);
    }

    /** A run announces every phase before it starts, heartbeats the
     *  container loop, and says when the changelog pull begins. */
    public static function testTheRunNarratesItsPhases(): void {
        $dir = threeu_tmpdir('narrate');
        foreach (['varlog', 'tmp', 'flash', 'state'] as $d) { mkdir($dir . '/' . $d, 0777, true); }
        file_put_contents($dir . '/defaults.json', json_encode(['version' => 1]));
        file_put_contents($dir . '/docker.json', json_encode([
            'c1' => ['running' => true, 'template' => 'c1.xml', 'url' => 'http://x'],
        ]));
        file_put_contents($dir . '/update-status.json', json_encode([
            'acme/app:latest' => ['local' => 'aaa', 'remote' => 'bbb', 'status' => 'true'],
        ]));
        file_put_contents($dir . '/varlog/a.plg',
            '<?xml version="1.0"?>' . "\n"
            . '<PLUGIN name="a.plg" version="2026.01.01" pluginURL="https://example.invalid/a.plg" min="6.0">'
            . '<CHANGES>x</CHANGES></PLUGIN>');
        file_put_contents($dir . '/tmp/a.plg',
            '<?xml version="1.0"?>' . "\n"
            . '<PLUGIN name="a.plg" version="2026.01.01" min="6.0"><CHANGES>x</CHANGES></PLUGIN>');

        $inspect = json_encode([[ 'Name' => '/c1',
            'Config' => ['Image' => 'acme/app:latest', 'Labels' => [
                'net.unraid.docker.managed' => 'dockerman',
                'org.opencontainers.image.source' => 'https://github.com/acme/app',
            ]],
            'State' => ['Running' => true], 'HostConfig' => [],
            'NetworkSettings' => ['Networks' => []] ]]);
        $image = json_encode([[ 'Config' => ['Labels' => [
            'org.opencontainers.image.source' => 'https://github.com/acme/app'] ],
            'Created' => '2026-10-01T00:00:00Z' ]]);
        $exec = function (string $cmd) use ($inspect, $image) {
            if (str_contains($cmd, 'pgrep --ns')) return ["111\n222", 0];   // docker up
            if (str_contains($cmd, 'docker ps -aq')) return ["abc123", 0];
            if (str_contains($cmd, 'docker image inspect')) return [$image, 0];
            if (str_contains($cmd, 'docker inspect')) return [$inspect, 0];
            return ['', 0];
        };
        $fetcher = fn (string $url) => ['body' => '{}', 'code' => 200];
        $reg = fn (string $url, array $headers, string $method) => false;   // no registry answer
        $check = new Check([
            'stateDir'      => $dir . '/state',
            'stateFile'     => $dir . '/state/state.json',
            'lockFile'      => $dir . '/state/3u.lock',
            'settingsFile'  => $dir . '/flash/settings.json',
            'defaultsFile'  => $dir . '/defaults.json',
            'flashDir'      => $dir . '/flash',
            'cronFile'      => $dir . '/flash/3u.cron',
            'varLogPlugins' => $dir . '/varlog',
            'tmpPlugins'    => $dir . '/tmp',
            'dockerJson'    => $dir . '/docker.json',
            'updateStatus'  => $dir . '/update-status.json',
            'unraidVersion' => $dir . '/unraid-version',
            'pluginCli'     => $dir . '/plugin-cli',
            'dockerupdate'  => $dir . '/dockerupdate',
        ], $exec, $fetcher, null, $reg);

        ob_start();
        $check->run(false);
        $out = (string)ob_get_clean();
        threeu_rrmdir($dir);

        T::ok(str_contains($out, ':info:3u: checking 1 plugin'),
            'the plugin phase announces itself with the count');
        T::ok(str_contains($out, ':info:3u: checking 1 container...'),
            'the container phase announces itself, and ends in an ellipsis');
        T::ok(!str_contains($out, 'one registry read'),
            'with no parenthetical explanation of what a check reads');
        T::ok(str_contains($out, ':info:3u: checking 1 plugin...'),
            'the plugin phase ends in an ellipsis too');
        T::ok(str_contains($out, ':info:3u: plugins: fetching 1 upstream manifest'),
            'the plugin phase says what the staging call is doing');
        T::ok(str_contains($out, ':info:3u: plugins: 1 of 1'),
            'and the plugin loop prints its heartbeat');
        T::ok(str_contains($out, ':info:3u: containers: 1 of 1'),
            'the container loop prints its heartbeat');
        T::ok(strpos($out, 'checking 1 plugin') < strpos($out, 'plugins checked (1)')
            && strpos($out, 'checking 1 container') < strpos($out, 'containers checked (1)'),
            'an announcement precedes its result line');
        T::ok(str_contains($out, ':info:3u: refreshing changelogs for 1 container with an update available'),
            'the changelog pull announces its start');
        T::ok(str_contains($out, ':info:3u: changelog: fetching release list for acme/app'),
            'and names the repo it is pulling');
    }
}
