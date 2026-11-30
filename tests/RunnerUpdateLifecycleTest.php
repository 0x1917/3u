<?php
/**
 * RunnerUpdateLifecycleTest — the post-update path of the REAL scripts/3u
 * run as a child process, like the batch-exit-code regression in
 * RunnerUpdatePluginsTest.
 *
 * What it pins:
 *  - a UI-triggered update re-checks NOTHING: no `dockerupdate`
 *    digest pass, no walk of the container inventory, and therefore no
 *    `[3u] containers checked (n)` narration. What it DOES do is reconcile the
 *    container rows it updated in the same write that records the run: the updated row stops being `available` in state.json, so a page
 *    loaded after the run no longer paints the entry as outdated. The
 *    scheduled check keeps the full refresh.
 *  - the runner narrates the id of every entry whose update returned 0, which
 *    is the line the GUI keys its removal on.
 *  - `update-all <tab> --force` attempts EVERY entry of the tab's
 *    stored list — not-available, ignored, held, unmanaged — while the plain
 *    form keeps the flagged∩actionable selection.
 *  - `update-all <tab> --only <ids>` attempts exactly
 *    the named entries — the GUI's checked set, or the entries a filter lists
 *    — and drops any id this tab does not hold.
 *
 * The two OS primitives that only exist on an Unraid box (`dockerupdate`,
 * `update_container`) are redirected to logging stubs in a scratch copy of the
 * payload, the same idea as the THREEU_PLUGIN_CLI hook the older runner test
 * uses. The copy is what makes the counts measurable: the stub log is the
 * census of what the run actually invoked.
 */
final class RunnerUpdateLifecycleTest {
    private static function root(): string { return dirname(__DIR__); }

    /**
     * Scratch payload: scripts/3u + include/*.php copied out, with the two
     * docker primitives pointed at counting stubs. Returns the payload root.
     */
    private static function scaffold(string $base): array {
        $src = self::root() . '/source';
        @mkdir($base . '/payload/scripts', 0777, true);
        @mkdir($base . '/payload/include', 0777, true);
        @mkdir($base . '/payload/plugin', 0777, true);
        @mkdir($base . '/stubs', 0777, true);
        copy($src . '/scripts/3u', $base . '/payload/scripts/3u');
        foreach (glob($src . '/include/*.php') as $f) {
            copy($f, $base . '/payload/include/' . basename($f));
        }
        copy($src . '/default-settings.json', $base . '/payload/plugin/default-settings.json');

        /* redirect the two hardcoded docker primitives at the stubs */
        $helpers = file_get_contents($base . '/payload/include/helpers.php');
        $helpers = str_replace(
            "'/usr/local/emhttp/plugins/dynamix.docker.manager/scripts/dockerupdate'",
            "'" . $base . "/stubs/dockerupdate'", $helpers);
        $helpers = str_replace(
            "'/usr/local/emhttp/plugins/dynamix.docker.manager/scripts/update_container'",
            "'" . $base . "/stubs/update_container'", $helpers);
        file_put_contents($base . '/payload/include/helpers.php', $helpers);

        self::stub($base . '/stubs/dockerupdate', 'dockerupdate');
        self::stub($base . '/stubs/update_container', 'update_container');
        return ['payload' => $base . '/payload', 'log' => $base . '/stub.log'];
    }

    /** A stub that logs "<its own name> <args>" and exits as $THREEU_STUB_FAIL says. */
    private static function stub(string $path, string $name): void {
        file_put_contents($path, <<<SH
#!/bin/sh
if [ -n "\$*" ]; then echo "{$name} \$*" >> "\$THREEU_STUB_LOG"; else echo "{$name}" >> "\$THREEU_STUB_LOG"; fi
for f in \${THREEU_STUB_FAIL:-}; do
  if [ "\$f" = "\$1" ]; then exit 1; fi
done
exit 0
SH);
        chmod($path, 0755);
    }

    /** @param array<string,array> $rows state.json rows for one scope */
    private static function seedState(string $base, array $plugins, array $containers = [],
                                       ?array $settings = null): void {
        $state = ['schema' => 1, 'lastCheck' => '2026-10-13T00:00:00-04:00',
                  'plugins' => $plugins, 'containers' => $containers];
        file_put_contents($base . '/state.json', json_encode($state, JSON_PRETTY_PRINT));
        if ($settings !== null) {
            @mkdir($base, 0777, true);
            file_put_contents($base . '/settings.json', json_encode($settings, JSON_PRETTY_PRINT));
        }
    }

    private static function row(string $id, array $over = []): array {
        return $over + [
            'id' => $id, 'name' => pathinfo($id, PATHINFO_FILENAME),
            'installedVersion' => '2026.01.01', 'upstreamVersion' => '2026.02.02',
            'scheme' => 'calver', 'available' => true, 'actionable' => true,
            'releaseTs' => null, 'error' => null,
        ];
    }

    private static function container(string $name, array $over = []): array {
        return $over + [
            'name' => $name, 'image' => 'acme/' . $name . ':1', 'tag' => '1',
            'manager' => 'dockerman', 'hasTemplate' => true, 'available' => true,
            'localDigest' => 'sha256:aaa', 'remoteDigest' => 'sha256:bbb', 'error' => null,
        ];
    }

    /**
     * Run the scaffolded runner. $fail is the space-separated stub-fail list.
     * @return array{0:string,1:int,2:array<int,string>} output, exit code, stub log
     */
    private static function run(array $args, string $state, string $log, string $fail = ''): array {
        $base = dirname($state);
        $env = [
            'THREEU_STATE_DIR'  => $state,
            'THREEU_FLASH_DIR'  => $state,
            'THREEU_PLUGIN_DIR' => $base . '/payload/plugin',
            'THREEU_PLUGIN_CLI' => $base . '/stubs/plugin',
            'THREEU_STUB_LOG'   => $log,
            'THREEU_STUB_FAIL'  => $fail,
        ];
        $saved = [];
        foreach ($env as $k => $v) { $saved[$k] = getenv($k); putenv("$k=$v"); }
        $cmd = '';
        foreach ($args as $a) { $cmd .= ' ' . escapeshellarg($a); }
        exec(escapeshellarg(self::root() . '/tools/php') . ' '
            . escapeshellarg($base . '/payload/scripts/3u') . $cmd . ' 2>&1', $out, $code);
        foreach ($saved as $k => $v) { putenv($v === false ? $k : "$k=$v"); }
        $lines = is_file($log) ? array_values(array_filter(explode("\n", (string)file_get_contents($log)))) : [];
        return [implode("\n", $out), $code, $lines];
    }

    /** Fresh scaffold + state dir; clears the stub log. */
    private static function boot(string $tag): array {
        $base = threeu_tmpdir('runner-lifecycle-' . $tag);
        $s = self::scaffold($base);
        @mkdir($base . '/state', 0777, true);
        file_put_contents($s['log'], '');
        /* the plugin CLI stub: succeeds unless listed in THREEU_STUB_FAIL */
        self::stub($base . '/stubs/plugin', 'plugin');
        return [$base . '/state', $s['log'], $s['payload']];
    }

    /**
     * one container update, start to finish, invokes exactly
     * `update_container <name>` — nothing walks the inventory afterwards — and
     * the row it updated leaves the update list in state.json, so the entry is
     * not painted as outdated by the next page load.
     */
    public static function testSingleContainerUpdateClearsTheRowAndRechecksNothing(): void {
        [$state, $log] = self::boot('single');
        self::seedState($state, [], ['c1' => self::container('c1'), 'c2' => self::container('c2')]);

        [$out, $code, $calls] = self::run(['update', 'container', 'c1'], $state, $log);

        T::eq(0, $code, 'the update run succeeds');
        T::ok(in_array('updated c1', T::logMsgs($out), true),
            'the run narrates the updated id — the line the GUI removes the row on');
        T::eq(['update_container c1'], $calls,
            'the run invokes the update primitive for that container and nothing else');
        T::ok(!str_contains($out, 'containers checked'),
            'no container check runs after the update');
        $after = json_decode((string)file_get_contents($state . '/state.json'), true);
        T::eq(false, $after['containers']['c1']['available'] ?? null,
            'the updated container stops being available in state.json — a page loaded '
            . 'after the run no longer shows it as outdated');
        T::eq(null, $after['containers']['c1']['firstSeenTs'] ?? null,
            'and its age stamp is recalculated (cleared) immediately');
        T::eq(true, $after['containers']['c2']['available'] ?? null,
            'the container the run did not touch keeps its update');
        T::eq(['c1'], $after['lastUpdate']['updated'] ?? null,
            'the run record still names what it updated');
    }

    /** the same for a whole-tab run — both updated rows leave the list. */
    public static function testUpdateAllContainersClearsTheRowsAndRechecksNothing(): void {
        [$state, $log] = self::boot('all');
        self::seedState($state, [], ['c1' => self::container('c1'), 'c2' => self::container('c2')]);

        [$out, $code, $calls] = self::run(['update-all', 'containers'], $state, $log);

        T::eq(0, $code, 'the update-all run succeeds');
        T::eq(['update_container c1', 'update_container c2'], $calls,
            'only the two eligible containers are updated, and no digest/check pass runs');
        T::ok(!str_contains($out, 'containers checked'), 'no container check runs after update-all');
        T::ok(str_contains($out, 'updated c1, c2'), 'both ids are narrated updated (the GUI keys its removal on this line)');
        $after = json_decode((string)file_get_contents($state . '/state.json'), true);
        T::eq(false, $after['containers']['c1']['available'] ?? null,
            'the first updated row leaves the update list');
        T::eq(false, $after['containers']['c2']['available'] ?? null,
            'as does the second');
        T::eq(['c1', 'c2'], $after['lastUpdate']['updated'] ?? null,
            'the run records its outcome');
    }

    /**
     * the scheduled path keeps its full refresh. `3u check --auto`
     * (what cron installs: the runner's `check --auto` line) still runs the
     * whole-inventory digest refresh before its container phase, and the
     * container phase still walks the inventory — StatusProjectionTest covers
     * that walk. What this pins is the primitive the auto phase depends on,
     * which the UI update path no longer touches.
     */
    public static function testScheduledRefreshPrimitiveIsIntact(): void {
        $calls = [];
        $up = new Updater([], function (string $cmd) use (&$calls) { $calls[] = $cmd; return ['', 0]; });
        $r = $up->refreshContainers();
        T::ok((bool)$r['ok'], 'refreshContainers() still reports its digest refresh');
        T::eq(1, count($calls), 'and still makes exactly one call');
        T::ok(str_contains((string)($calls[0] ?? ''), 'dockerupdate'),
            'the scheduled refresh still runs the whole-box dockerupdate pass');
    }

    /** --force attempts every entry; the plain form keeps the selection. */
    public static function testForceUpdatesEveryEntryOfTheTab(): void {
        [$state, $log, ] = self::boot('force');
        self::seedState($state,
            ['a.plg' => self::row('a.plg'),
             'c.plg' => self::row('c.plg', ['available' => false, 'upstreamVersion' => null]),
             'e.plg' => self::row('e.plg')],
            [], ['plugins' => ['ignored' => ['e.plg']]]);

        [$out, $code, $calls] = self::run(['update-all', 'plugins'], $state, $log);
        T::eq(0, $code, 'the filtered run succeeds');
        T::eq(['plugin update a.plg'], $calls,
            'without --force only the flagged, non-ignored entry is attempted');
        T::ok(str_contains($out, 'updated a.plg'), 'and that entry is reported updated');

        file_put_contents($log, '');
        [$out2, $code2, $calls2] = self::run(['update-all', 'plugins', '--force'], $state, $log);
        T::eq(0, $code2, 'the forced run succeeds');
        T::eq(['plugin update a.plg', 'plugin update c.plg', 'plugin update e.plg'], $calls2,
            '--force attempts every entry of the tab list: current, un-flagged and ignored alike');
        T::ok(str_contains($out2, 'updated a.plg, c.plg, e.plg'), 'every id is reported updated');
        T::ok(!str_contains($out2, 'skipped'),
            'nothing is quietly skipped in force mode — failures would be, but there are none');
    }

    /**
     * The release-age hold is an AUTO-UPDATE gate, nothing more. A manual bulk
     * run is the user's explicit choice, so a young release is attempted
     * exactly like a settled one, and nothing reports it as held back.
     */
    public static function testAHeldReleaseIsStillUpdatedByAHandRun(): void {
        [$state, $log, ] = self::boot('held');
        self::seedState($state,
            ['a.plg' => self::row('a.plg'),
             'y.plg' => self::row('y.plg', ['releaseTs' => time()])],
            [], ['releaseAge' => ['pluginMinDays' => 7]]);

        [$out, $code, $calls] = self::run(['update-all', 'plugins'], $state, $log);
        T::eq(0, $code, 'the run succeeds');
        T::eq(['plugin update a.plg', 'plugin update y.plg'], $calls,
            'the young release is attempted with the settled one');
        T::ok(!str_contains($out, '(held)'), 'and nothing is reported as held back');
    }

    /** Force reaches entries 3U cannot normally drive, and failures are named.
     *  A compose-managed entry is refused before the OS primitive — `update_container`
     *  needs a dockerMan template it does not have, and would otherwise narrate a
     *  false "updated" while changing nothing. */
    public static function testForceCoversUnmanagedAndReportsFailures(): void {
        [$state, $log] = self::boot('force-fail');
        self::seedState($state, [], [
            'c1' => self::container('c1'),
            'gz' => self::container('gz', ['manager' => 'composeman', 'hasTemplate' => false,
                                           'available' => false, 'localDigest' => null, 'remoteDigest' => null]),
        ]);
        [$out, $code, $calls] = self::run(['update-all', 'containers', '--force'], $state, $log, 'gz');
        T::eq(['update_container c1'], $calls,
            'the compose-managed entry is refused before the OS primitive, which cannot drive it');
        T::eq(3, $code, 'a refused item exits 3 (partial failures)');
        T::ok(str_contains($out, 'updated c1'), 'the succeeding container is reported updated');
        T::ok(str_contains($out, '1 failed (gz)'), 'and the refused one is named, never claimed as updated');
        T::ok(str_contains($out, 'compose-managed'), 'with the reason a compose row cannot be driven');
    }

    /**
     * `--only <ids>` attempts exactly the named entries. Those
     * are the GUI's checked set, or the entries a filter lists — including the
     * ignored ones, which the plain form's policy selection can never reach
     * (flagged excludes everything ignored).
     */
    public static function testOnlyAttemptsExactlyTheNamedEntries(): void {
        [$state, $log] = self::boot('only');
        self::seedState($state,
            ['a.plg' => self::row('a.plg'),
             'c.plg' => self::row('c.plg', ['available' => false, 'upstreamVersion' => null]),
             'e.plg' => self::row('e.plg')],
            [], ['plugins' => ['ignored' => ['e.plg']]]);

        [$out, $code, $calls] = self::run(['update-all', 'plugins', '--only', 'c.plg,e.plg'], $state, $log);

        T::eq(0, $code, 'the --only run succeeds');
        T::eq(['plugin update c.plg', 'plugin update e.plg'], $calls,
            '--only attempts exactly the named entries: the current and the ignored one, never the flagged sibling');
        T::ok(in_array('updated c.plg, e.plg', T::logMsgs($out), true),
            'and narrates exactly those as updated (the line the GUI drops the rows on)');
        T::ok(!str_contains($out, 'a.plg'), 'the entry nobody named is left alone');
    }

    /** an id this tab does not hold never reaches the OS primitives. */
    public static function testOnlyDropsIdsTheTabDoesNotHold(): void {
        [$state, $log] = self::boot('only-unknown');
        self::seedState($state, ['a.plg' => self::row('a.plg')]);

        [$out, $code, $calls] = self::run(
            ['update-all', 'plugins', '--only', 'a.plg,ghost.plg,a.plg;rm -rf /'], $state, $log);

        T::eq(0, $code, 'the run still succeeds');
        T::eq(['plugin update a.plg'], $calls,
            'only the entry the tab holds is attempted — a stale id and a forged one are both dropped');
        T::ok(str_contains($out, 'skipped 2 (not listed)'),
            'and the summary names how many it dropped instead of hiding it');
    }

    /** --force and --only name two different sets — refused together. */
    public static function testOnlyWithForceIsAUsageError(): void {
        [$state, $log] = self::boot('only-force');
        self::seedState($state, ['a.plg' => self::row('a.plg')]);

        [$out, $code, $calls] = self::run(['update-all', 'plugins', '--only', 'a.plg', '--force'], $state, $log);

        T::eq(1, $code, 'the contradictory pair is a usage error');
        T::ok(str_contains($out, 'usage:'), 'and says so on stderr');
        T::eq([], $calls, 'nothing is attempted');
    }
}
