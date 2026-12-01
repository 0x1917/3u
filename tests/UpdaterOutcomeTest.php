<?php
/**
 * UpdaterOutcomeTest — the outcomes an update attempt can now end in, and the
 * run record behind them.
 *
 * What it pins:
 *  - the preflight: an installed manifest that already matches the staged one
 *    is a SKIP, and the OS primitive is never invoked for a row the OS's
 *    same-version gate (plugin:881-887) can only refuse,
 *  - the same refusal caught mid-flight (no local manifests to compare) is
 *    classified as the same skip, on the OS's own words,
 *  - a real failure keeps the child's reason, and the child's output reaches
 *    the console attributed to the item it belongs to,
 *  - a batch splits into updated / skipped / failed, with per-id reasons,
 *  - the post-run reconciliation rewrites attempted rows from the local
 *    manifest pair (installed vs staged), so a stale `available:true` stops,
 *  - recordRun writes state.json.lastUpdate and reconciles in the same write.
 */
final class UpdaterOutcomeTest {
    /** A minimal .plg: Inventory::plgAttrs only needs the PLUGIN root + version. */
    private static function plg(string $version, ?string $min = null): string {
        return '<?xml version="1.0" standalone="yes"?>' . "\n"
            . '<PLUGIN name="demo" version="' . $version . '"'
            . ($min === null ? '' : ' min="' . $min . '"') . '></PLUGIN>';
    }

    /**
     * Scratch dirs for the two manifest trees plus a state dir.
     * @return array{installed:string,staged:string,state:string}
     */
    private static function tree(string $tag): array {
        $base = threeu_tmpdir('updater-outcome-' . $tag);
        foreach (['installed', 'staged', 'state'] as $d) { mkdir($base . '/' . $d, 0777, true); }
        return ['installed' => $base . '/installed', 'staged' => $base . '/staged', 'state' => $base . '/state'];
    }

    /**
     * Updater over a scratch tree, with canned child responses and a narration
     * sink that records every line.
     */
    private static function fake(array $tree, array $responses, array &$cmds, array &$said): Updater {
        $cmds = [];
        $said = [];
        return new Updater([
            'pluginCli' => '/stub/plugin',
            'updateContainer' => '/stub/update_container',
            'varLogPlugins' => $tree['installed'],
            'tmpPlugins' => $tree['staged'],
            'stateFile' => $tree['state'] . '/state.json',
            'historyFile' => $tree['state'] . '/history.json',
        ], function (string $cmd) use (&$cmds, &$responses) {
            $cmds[] = $cmd;
            return array_shift($responses) ?? ['', 0];
        }, function (string $line) use (&$said) {
            $said[] = $line;
        });
    }

    /**
     * The recorded narration parsed: one ['level' => …, 'msg' => …] per line,
     * so an assertion pins the metadata block as well as the message.
     */
    private static function said(array $lines): array {
        $parsed = [];
        foreach ($lines as $line) { $parsed = array_merge($parsed, T::logLines($line)); }
        return $parsed;
    }

    /** installed == staged is a skip, and no child process runs. */
    public static function testPreflightSkipsAnAlreadyCurrentPlugin(): void {
        $t = self::tree('preflight');
        file_put_contents($t['installed'] . '/a.plg', self::plg('2026.10.15.07'));
        file_put_contents($t['staged'] . '/a.plg', self::plg('2026.10.15.07'));
        $cmds = []; $said = [];
        $u = self::fake($t, [], $cmds, $said);

        $r = $u->updatePlugin('a.plg');

        T::ok($r['ok'], 'the attempt reports ok: the plugin is up to date, nothing failed');
        T::ok($r['skipped'], 'and it reports the skip');
        T::eq('already-current', $r['reason'], 'with the machine-readable reason');
        T::eq(0, count($cmds), 'the OS primitive is NOT invoked for a row it can only refuse');
        T::eq([], $said,
            'the preflight is silent: the run-level report owns the line the user sees');
    }

    /** the OS's own same-version refusal is the same skip. */
    public static function testSameVersionRefusalFromTheOsIsASkip(): void {
        $t = self::tree('same-version');
        $cmds = []; $said = [];
        $u = self::fake($t, [["plugin: updating: b.plg\nNot reinstalling same version\n", 1]], $cmds, $said);

        $r = $u->updatePlugin('b.plg');

        T::ok($r['ok'] && $r['skipped'],
            'exit 1 with the OS\'s same-version message is a stale row, not a failure');
        T::eq(1, count($cmds), 'the primitive was invoked (there was nothing local to preflight against)');
        T::eq([['level' => 'info', 'msg' => 'updating plugin b.plg …']], self::said($said),
            'the refusal is not published as a failure — the run-level report says it was a skip');
    }

    /** a real failure keeps the child's reason and publishes its output. */
    public static function testFailureKeepsTheReasonAndPublishesTheChildOutput(): void {
        $t = self::tree('failure');
        $out = "plugin: updating: c.plg\n"
            . "run failed: '/usr/local/emhttp/plugins/demo/scripts/install.sh' returned 2\n";
        $cmds = []; $said = [];
        $u = self::fake($t, [[$out, 1]], $cmds, $said);

        $r = $u->updatePlugin('c.plg');

        T::ok(!$r['ok'], 'a non-zero child is a failure');
        T::eq(1, $r['exit'], 'the exit code is carried');
        T::eq("run failed: '/usr/local/emhttp/plugins/demo/scripts/install.sh' returned 2",
            $r['reason'], 'the reason is the child\'s own last line, not a generic sentence');
        T::eq($out, $r['output'], 'the whole captured output is still returned');
        T::eq([
            ['level' => 'info', 'msg' => 'updating plugin c.plg …'],
            ['level' => 'error', 'msg' => 'c.plg: plugin: updating: c.plg'],
            ['level' => 'error',
             'msg' => "c.plg: run failed: '/usr/local/emhttp/plugins/demo/scripts/install.sh' returned 2"],
        ], self::said($said),
            'the child\'s lines reach the console attributed to c.plg, at error level');
    }

    /** a batch reports three outcomes, each id in exactly one of them. */
    public static function testBatchSplitsUpdatedSkippedAndFailed(): void {
        $t = self::tree('batch');
        $cmds = []; $said = [];
        $u = self::fake($t, [
            ['installed ok', 0],
            ["Not reinstalling same version\n", 1],
            ["pull failed: manifest unknown\n", 1],
        ], $cmds, $said);

        $r = $u->updatePlugins(['a.plg', 'b.plg', 'c.plg']);

        T::eq(['a.plg'], $r['updated'], 'the item that exited 0 is updated');
        T::eq(['b.plg'], $r['skipped'], 'the already-current item is skipped, never failed');
        T::eq(['c.plg'], $r['failures'], 'the item that really failed is the only failure');
        T::eq(['exit' => 1, 'reason' => 'pull failed: manifest unknown'],
            $r['reasons']['c.plg'], 'the failure carries its exit code and reason');
        T::eq(3, $r['exit'], 'the aggregate contract code is still 3 on a failure');
        T::ok(!str_contains(implode('', $said), 'b.plg:'),
            'a skip publishes nothing as if it were an error (the runner reports it instead)');
    }

    /**
     * update_container exits 0 even when its pull fails: it skips the container
     * and reports only to the webGUI. An update that leaves the container on the
     * same image, without the offered build, is a failure, not "updated".
     */
    public static function testAContainerLeftOnTheSameImageIsAFailure(): void {
        $t = self::tree('same-image');
        $old = 'sha256:' . str_repeat('a', 64); $new = 'sha256:' . str_repeat('b', 64);
        $offered = 'sha256:' . str_repeat('c', 64);
        file_put_contents($t['state'] . '/state.json', json_encode(['containers' => ['plex' => [
            'manager' => 'dockerman', 'hasTemplate' => true, 'image' => 'lscr.io/linuxserver/plex:latest',
            'remoteDigest' => $offered]]]));
        $run = function (array $responses) use ($t) {
            $cmds = []; $said = [];
            $r = self::fake($t, $responses, $cmds, $said)->updateContainer('plex');
            return [$r, $cmds, implode('', $said)];
        };

        $pulled = ["pulling lscr.io/linuxserver/plex:latest\nStatus: Downloaded newer image", 0];
        // before, the pull, update_container, after (unchanged), the local image's digests (old build)
        [$r, $cmds, $said] = $run([[$old, 0], $pulled, ['', 0], [$old, 0],
            ['["lscr.io/linuxserver/plex@sha256:' . str_repeat('d', 64) . '"]', 0]]);
        T::eq(false, $r['ok'], 'the image did not change: not updated');
        T::ok(str_contains($r['reason'], 'still on the same image'), 'the reason says what was seen');
        T::ok(str_contains($said, 'plex: still on the same image'), 'and the console shows it');
        T::eq(5, count($cmds), 'image before, pull, update, image after, digests');
        T::ok(str_contains($cmds[1], 'pull-image') && str_contains($cmds[1], "'plex'"),
            'the pull runs for the container, before update_container');

        [$r] = $run([[$old, 0], $pulled, ['', 0], [$new, 0]]);
        T::eq(true, $r['ok'], 'a new image is an update');

        [$r] = $run([[$old, 0], $pulled, ['', 0], [$old, 0], ['["lscr.io/linuxserver/plex@' . $offered . '"]', 0]]);
        T::eq(true, $r['ok'], 'already on the offered build (a stale row): an update, not a failure');

        [$r] = $run([['Error: No such object', 1], $pulled, ['', 0]]);
        T::eq(true, $r['ok'], 'no image to compare before: the exit code decides, as before');
    }

    /**
     * update_container keeps a refused pull's reason from everyone but the
     * webGUI, so 3U pulls first with the same code and keeps Docker's words.
     */
    public static function testARefusedPullKeepsDockersReason(): void {
        $t = self::tree('pull-refused');
        file_put_contents($t['state'] . '/state.json', json_encode(['containers' => ['bazarr' => [
            'manager' => 'dockerman', 'hasTemplate' => true, 'image' => 'lscr.io/linuxserver/bazarr:latest']]]));
        $cmds = []; $said = [];
        $r = self::fake($t, [['sha256:' . str_repeat('a', 64), 0],
            ["pulling lscr.io/linuxserver/bazarr:latest\npull failed: toomanyrequests: retry later", 1]],
            $cmds, $said)->updateContainer('bazarr');
        T::eq(false, $r['ok'], 'a refused pull is a failure');
        T::eq('pull failed: toomanyrequests: retry later', $r['reason'], "with Docker's reason");
        T::eq(2, count($cmds), 'update_container is not run after a refused pull');
        T::ok(str_contains(implode('', $said), 'bazarr: pull failed: toomanyrequests'), 'and the console shows it');

        // the helper cannot try (no template, no Docker manager): update_container decides, as before
        $cmds = []; $said = [];
        $r = self::fake($t, [['sha256:' . str_repeat('a', 64), 0], ['no Unraid template for bazarr', 2],
            ['', 0], ['sha256:' . str_repeat('b', 64), 0]], $cmds, $said)->updateContainer('bazarr');
        T::eq(true, $r['ok'], 'a pull it cannot try leaves the update to update_container');
        T::eq(4, count($cmds), 'which still runs');
    }

    /**
     * every narration line ends its own line. The progress
     * lines carried no newline, so `updating a.plg …` ran straight into the
     * next event in the console — two messages on one line.
     */
    public static function testEveryNarrationLineEndsWithANewline(): void {
        $t = self::tree('newlines');
        $cmds = []; $said = [];
        $u = self::fake($t, [['installed ok', 0], ["pull failed: manifest unknown\n", 1]], $cmds, $said);

        $u->updatePlugins(['a.plg', 'b.plg']);

        T::ok(count($said) > 1, 'the batch narrates more than one line');
        foreach ($said as $i => $line) {
            T::ok(str_ends_with($line, "\n"),
                'narration line ' . ($i + 1) . ' ends with a newline ("' . $line . '")');
        }
    }

    /** reconciliation rewrites attempted rows from the local pair. */
    public static function testReconcileClearsCaughtUpRowsAndKeepsPendingOnes(): void {
        $t = self::tree('reconcile');
        file_put_contents($t['installed'] . '/caught.up.plg', self::plg('2026.10.15.07'));
        file_put_contents($t['staged'] . '/caught.up.plg', self::plg('2026.10.15.07'));
        file_put_contents($t['installed'] . '/behind.plg', self::plg('2026.09.19'));
        file_put_contents($t['staged'] . '/behind.plg', self::plg('2026.10.17'));
        file_put_contents($t['installed'] . '/semver.plg', self::plg('1.3.0'));
        file_put_contents($t['staged'] . '/semver.plg', self::plg('1.3.0'));
        file_put_contents($t['installed'] . '/gated.plg', self::plg('2026.09.19'));
        file_put_contents($t['staged'] . '/gated.plg', self::plg('2026.10.17'));
        $cmds = []; $said = [];
        $u = self::fake($t, [], $cmds, $said);

        $rows = [
            'caught.up.plg' => ['id' => 'caught.up.plg', 'installedVersion' => '2026.10.14',
                                'upstreamVersion' => '2026.10.15.07', 'available' => true,
                                'releaseTs' => 123, 'firstSeenTs' => 99,
                                'minGatePass' => true, 'name' => 'Caught Up'],
            'behind.plg' => ['id' => 'behind.plg', 'installedVersion' => '2026.09.19',
                             'upstreamVersion' => '2026.10.17', 'available' => true,
                             'minGatePass' => true],
            'gated.plg' => ['id' => 'gated.plg', 'installedVersion' => '2026.09.19',
                            'upstreamVersion' => '2026.10.17', 'available' => false,
                            'minGatePass' => false],
            'semver.plg' => ['id' => 'semver.plg', 'installedVersion' => '1.2.0',
                             'upstreamVersion' => '1.3.0', 'available' => true,
                             'releaseTs' => 123, 'firstSeenTs' => 99, 'minGatePass' => true],
            'no.files.plg' => ['id' => 'no.files.plg', 'installedVersion' => '2026.01.01',
                               'upstreamVersion' => '2026.02.02', 'available' => true],
        ];

        $out = $u->reconcilePluginRows($rows, array_keys($rows));

        T::eq(false, $out['caught.up.plg']['available'],
            'a row whose installed manifest caught up with the staged one stops being available');
        T::eq('2026.10.15.07', $out['caught.up.plg']['installedVersion'],
            'and takes the installed manifest\'s version');
        T::eq(gmmktime(0, 0, 0, 10, 15, 2026), $out['caught.up.plg']['releaseTs'],
            'its release stamp dates the installed version, so the age column keeps it');
        T::eq(null, $out['caught.up.plg']['firstSeenTs'], 'and its first-seen stamp');
        T::eq('Caught Up', $out['caught.up.plg']['name'], 'no other field is touched');
        T::eq(null, $out['semver.plg']['releaseTs'],
            'a caught-up version that is not a date carries no release stamp');
        T::eq(null, $out['semver.plg']['firstSeenTs'], 'nor a first-seen stamp');
        T::eq(true, $out['behind.plg']['available'],
            'a row that is genuinely behind stays available');
        T::eq('2026.10.17', $out['behind.plg']['upstreamVersion'], 'with the staged version');
        T::eq(false, $out['gated.plg']['available'],
            'a newer staged version that fails the OS min gate stays unavailable');
        T::eq(true, $out['no.files.plg']['available'],
            'a row with no local manifests to read is left exactly as it was');
        T::eq('2026.01.01', $out['no.files.plg']['installedVersion'], 'including its versions');
    }

    /** the RESULT line's three shapes, the one the GUI parses. */
    public static function testResultLineFormatsStatusAndCounts(): void {
        T::eq('RESULT ok 2/2', Updater::resultLine(['a', 'b'], ['a', 'b'], [], []),
            'a wholly successful run is ok with its counts');
        T::eq('RESULT partial 1/2 failed=1',
            Updater::resultLine(['a', 'b'], ['a'], [], ['b' => ['exit' => 1, 'reason' => 'x']]),
            'a run with a failure and a success is partial, and names the failure count');
        T::eq('RESULT failed 0/2 failed=2',
            Updater::resultLine(['a', 'b'], [], [], ['a' => [], 'b' => []]),
            'a run where everything failed says failed');
        T::eq('RESULT ok 0/1 (1 already up to date)',
            Updater::resultLine(['a'], [], ['a'], []),
            'an already-current run is ok and counts the skip');
        T::eq('RESULT ok 0/0', Updater::resultLine([], [], [], []),
            'nothing to update is still a well-formed line');
    }

    /** the run record is written and carries the failures. */
    public static function testRecordRunPersistsTheOutcomeAndReconcilesTheRows(): void {
        $t = self::tree('record');
        file_put_contents($t['installed'] . '/a.plg', self::plg('2026.10.15.07'));
        file_put_contents($t['staged'] . '/a.plg', self::plg('2026.10.15.07'));
        file_put_contents($t['state'] . '/state.json', json_encode([
            'schema' => 1,
            'plugins' => ['a.plg' => ['id' => 'a.plg', 'installedVersion' => '2026.10.14',
                                      'upstreamVersion' => '2026.10.15.07', 'available' => true]],
            'containers' => ['c1' => ['name' => 'c1']],
        ]));
        $cmds = []; $said = [];
        $u = self::fake($t, [], $cmds, $said);

        $rec = $u->recordRun('update-all', ['plugin' => ['a.plg', 'b.plg']],
                             ['a.plg'], [], ['b.plg' => ['exit' => 1, 'reason' => 'install step failed']]);

        $state = threeu_json_read($t['state'] . '/state.json');
        T::eq('update-all', $rec['mode'], 'the record names the run mode');
        T::eq(['a.plg', 'b.plg'], $rec['attempted'], 'and every id the run attempted');
        T::eq([['id' => 'b.plg', 'exit' => 1, 'reason' => 'install step failed']],
            $rec['failures'], 'a failure keeps its id, exit code and reason');
        T::eq($rec, $state['lastUpdate'] ?? null, 'the record is written to state.json');
        T::eq(false, $state['plugins']['a.plg']['available'],
            'the same write reconciles the rows the run attempted');
        T::eq(['name' => 'c1'], $state['containers']['c1'],
            'rows of another type are untouched');

        $hist = threeu_json_read($t['state'] . '/history.json');
        T::eq(['a.plg:updated', 'b.plg:failed'], array_map(fn ($h) => $h['id'] . ':' . $h['result'], $hist ?? []),
            'the run is added to the update history, one entry per item');
        T::eq(['2026.10.14', 'manual'], [$hist[0]['from'] ?? null, $hist[0]['trigger'] ?? null],
            'with the version the item came from and what started the run');
    }
}
