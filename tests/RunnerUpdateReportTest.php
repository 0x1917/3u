<?php
/**
 * RunnerUpdateReportTest — what a failed or stale update looks like to the
 * person reading the console, driven through the REAL scripts/3u as a child
 * process.
 *
 * The two local manifest trees (installed /var/log/plugins and staged
 * /tmp/plugins) and the OS `plugin` child are redirected to a scratch tree
 * through the runner's env hooks, and `logger` is a stub on PATH so the syslog
 * line can be read back. What it pins:
 *
 *  - a row that is already at the staged version is SKIPPED — the OS primitive
 *    is never invoked for it, the console says so, the run exits 0, and the
 *    stale `available:true` row is reconciled out of state.json,
 *  - a real failure is named with its exit code AND the child's own reason, its
 *    output is attributed to the id, syslog gets a line, and the reason lands
 *    in state.json.lastUpdate,
 *  - the RESULT line carries the run's status and is published BEFORE the DONE
 *    line the frontend treats as the end of the run (single and batch paths).
 */
final class RunnerUpdateReportTest {
    private static function plg(string $version): string {
        return '<?xml version="1.0" standalone="yes"?>' . "\n"
            . '<PLUGIN name="demo" version="' . $version . '"></PLUGIN>';
    }

    /**
     * Scratch tree + stubs.
     * @param array<string,string> $installed id => installed manifest version
     * @param array<string,string> $staged    id => staged manifest version
     * @return array{state:string,log:string,syslog:string,env:array<string,string>}
     */
    private static function boot(string $tag, array $installed = [], array $staged = []): array {
        $base = threeu_tmpdir('runner-report-' . $tag);
        foreach (['state', 'installed', 'staged', 'bin', 'plug'] as $d) { mkdir($base . '/' . $d, 0777, true); }
        foreach ($installed as $id => $v) { file_put_contents($base . '/installed/' . $id, self::plg($v)); }
        foreach ($staged as $id => $v) { file_put_contents($base . '/staged/' . $id, self::plg($v)); }

        file_put_contents($base . '/plugin-stub', <<<'SH'
#!/bin/sh
id="$2"
echo "plugin update $id" >> "$THREEU_STUB_LOG"
echo "plugin: $1 $id"
for f in ${THREEU_STUB_FAIL:-}; do
  if [ "$f" = "$id" ]; then echo "${THREEU_STUB_FAIL_TEXT:-run failed: install.sh returned 2}" >&2; exit 1; fi
done
exit 0
SH);
        chmod($base . '/plugin-stub', 0755);

        /* `logger -t 3u <msg>` must be readable back: a stub on PATH */
        file_put_contents($base . '/bin/logger', "#!/bin/sh\nprintf '%s\\n' \"\$*\" >> \"\$THREEU_LOGGER_LOG\"\n");
        chmod($base . '/bin/logger', 0755);

        file_put_contents($base . '/stub.log', '');
        file_put_contents($base . '/syslog.log', '');

        return [
            'state' => $base . '/state',
            'log' => $base . '/stub.log',
            'syslog' => $base . '/syslog.log',
            'env' => [
                'THREEU_STATE_DIR' => $base . '/state',
                'THREEU_FLASH_DIR' => $base . '/state',
                'THREEU_PLUGIN_DIR' => $base . '/plug',
                'THREEU_PLUGIN_CLI' => $base . '/plugin-stub',
                'THREEU_VARLOG_PLUGINS' => $base . '/installed',
                'THREEU_TMP_PLUGINS' => $base . '/staged',
                'THREEU_STUB_LOG' => $base . '/stub.log',
                'THREEU_LOGGER_LOG' => $base . '/syslog.log',
                'PATH' => $base . '/bin:' . getenv('PATH'),
            ],
        ];
    }

    /** @param array<string,array> $plugins state.json plugin rows */
    private static function seed(string $state, array $plugins): void {
        file_put_contents($state . '/state.json',
            json_encode(['schema' => 1, 'plugins' => $plugins], JSON_PRETTY_PRINT));
    }

    private static function row(string $id): array {
        return ['id' => $id, 'name' => pathinfo($id, PATHINFO_FILENAME),
                'installedVersion' => '2026.10.14', 'upstreamVersion' => '2026.10.15.07',
                'scheme' => 'calver', 'available' => true, 'actionable' => true,
                'releaseTs' => 123, 'firstSeenTs' => 456, 'minGatePass' => true, 'error' => null];
    }

    /**
     * Run scripts/3u in a child process against the scratch tree.
     * @param array<string,string> $extraEnv stub-fail lists etc.
     * @return array{0:string,1:int}
     */
    private static function run(array $args, array $tree, array $extraEnv = []): array {
        $root = dirname(__DIR__);
        $env = array_merge($tree['env'], $extraEnv);
        $saved = [];
        foreach ($env as $k => $v) { $saved[$k] = getenv($k); putenv("$k=$v"); }
        $cmdArgs = '';
        foreach ($args as $a) { $cmdArgs .= ' ' . escapeshellarg($a); }
        exec(escapeshellarg($root . '/tools/php') . ' ' . escapeshellarg($root . '/source/scripts/3u') . $cmdArgs . ' 2>&1',
             $out, $code);
        foreach ($saved as $k => $v) { putenv($v === false ? $k : "$k=$v"); }
        return [implode("\n", $out), $code];
    }

    /**
     * The common case: the advertised row is already at
     * the staged version. It is skipped, the OS primitive is not invoked, and
     * the row leaves the list.
     */
    public static function testAlreadyCurrentRowIsSkippedAndReconciled(): void {
        $tree = self::boot('stale', ['x.plg' => '2026.10.15.07'], ['x.plg' => '2026.10.15.07']);
        self::seed($tree['state'], ['x.plg' => self::row('x.plg')]);

        [$out, $code] = self::run(['update-all', 'plugins'], $tree);

        T::eq(0, $code, 'an already-current row does not make the run exit 3');
        $msgs = T::logMsgs($out);
        T::eq(1, count(array_filter($msgs, fn ($m) => $m === 'skipped x.plg: already up to date')),
            'the console says the row is current, exactly once — the run-level report owns the line, the updater stays silent');
        T::eq('', trim((string)file_get_contents($tree['log'])),
            'the OS primitive is never invoked for a row it can only refuse');
        T::ok(in_array('RESULT ok 0/1 (1 already up to date)', $msgs, true),
            'the run reports an ok result with the skip counted');
        /* The closing line says what happened in words — the
           bare `DONE update-all` token told the reader nothing. */
        T::ok(in_array('DONE update-all: 0 of 1 updated, 1 already up to date. Nothing else to do.', $msgs, true),
            'the closing line counts the outcome instead of stopping at the mode');

        $state = threeu_json_read($tree['state'] . '/state.json');
        T::eq(['x.plg'], $state['lastUpdate']['skipped'] ?? null,
            'state.json.lastUpdate records the skip');
        T::eq([], $state['lastUpdate']['failures'] ?? null, 'and no failure');
        T::eq(false, $state['plugins']['x.plg']['available'],
            'the stale row is reconciled out of the update list');
        T::eq('2026.10.15.07', $state['plugins']['x.plg']['upstreamVersion'],
            'with the staged version it now matches');
    }

    /**
     * a genuine failure names the exit code and the child's own
     * reason, publishes the child's output attributed to the id, writes the
     * syslog line, and persists the outcome.
     */
    public static function testBatchFailureIsNamedAndRecorded(): void {
        $tree = self::boot('failure');
        self::seed($tree['state'], ['a.plg' => self::row('a.plg'), 'b.plg' => self::row('b.plg')]);
        $failText = "run failed: '/usr/local/emhttp/plugins/demo/scripts/install.sh' returned 2";

        [$out, $code] = self::run(['update-all', 'plugins'], $tree,
            ['THREEU_STUB_FAIL' => 'b.plg', 'THREEU_STUB_FAIL_TEXT' => $failText]);

        T::eq(3, $code, 'a failed item still exits 3 (partial failures)');
        $lines = T::logLines($out);
        $msgs = array_column($lines, 'msg');
        $levelOf = [];
        foreach ($lines as $l) { $levelOf[$l['msg']] = $l['level']; }
        $updatedLine = null;
        foreach ($lines as $l) { if (str_starts_with($l['msg'], 'updated a.plg')) { $updatedLine = $l; break; } }
        T::ok($updatedLine !== null, 'the succeeding item is reported updated');
        T::eq('info', $updatedLine['level'] ?? null, 'at info level — a success is narration');
        T::ok(in_array("failed b.plg exit=1: {$failText}", $msgs, true),
            'the failure names the id, its exit code and the child\'s own reason');
        T::eq('error', $levelOf["failed b.plg exit=1: {$failText}"] ?? null,
            'and the failure line is logged at error level');
        T::ok(in_array("b.plg: {$failText}", $msgs, true),
            'the child\'s output reaches the console attributed to the id');
        T::eq('error', $levelOf["b.plg: {$failText}"] ?? null,
            'the attributed child output is error level too');
        T::ok(str_contains($out, '1 failed (b.plg)'), 'the run summary still names the failing id');
        T::ok(in_array('RESULT partial 1/2 failed=1', $msgs, true),
            'the RESULT line carries the partial status the dialog paints');
        $result = array_search('RESULT partial 1/2 failed=1', $msgs, true);
        $done = null;
        foreach ($msgs as $i => $m) { if (str_starts_with($m, 'DONE update-all')) { $done = $i; break; } }
        T::ok($result !== false && $done !== null && $result < $done,
            'RESULT is published before DONE — the DONE line ends the run in the GUI');
        /* Counts, and the next action, on the closing line. */
        T::ok(in_array('DONE update-all: 1 of 2 updated, 1 failed. See the failure reason above, then retry that item.', $msgs, true),
            'the closing line counts the failure and names the next action');
        T::ok(!str_contains($out, 'Warning:') && !str_contains($out, 'PHP Warning'),
            'the run produces no PHP notice on the way');

        $syslog = (string)file_get_contents($tree['syslog']);
        T::ok(str_contains($syslog, "3u update failed b.plg exit=1: {$failText}"),
            'one syslog line per failure, so it survives the page');
        T::ok(str_contains($syslog, '3u updated a.plg'), 'and one per item updated');
        T::ok(str_contains($syslog, '3u update run: 1 of 2 updated, 1 failed.'),
            'and the run summary, the record of an unattended run');

        $state = threeu_json_read($tree['state'] . '/state.json');
        T::eq([['id' => 'b.plg', 'exit' => 1, 'reason' => $failText]],
            $state['lastUpdate']['failures'] ?? null,
            'the failure is persisted with its reason in state.json.lastUpdate');
        T::eq(['a.plg'], $state['lastUpdate']['updated'] ?? null, 'as is the success');
        T::eq('update-all', $state['lastUpdate']['mode'] ?? null, 'and the run mode');
    }

    /** the OS refusal caught mid-flight is a skip, on the batch path. */
    public static function testOsSameVersionRefusalIsASkipInTheBatchPath(): void {
        $tree = self::boot('midflight');
        self::seed($tree['state'], ['b.plg' => self::row('b.plg')]);

        [$out, $code] = self::run(['update-all', 'plugins'], $tree,
            ['THREEU_STUB_FAIL' => 'b.plg', 'THREEU_STUB_FAIL_TEXT' => 'Not reinstalling same version']);

        T::eq(0, $code, 'the refusal is not a partial failure');
        $msgs = T::logMsgs($out);
        T::ok(in_array('skipped b.plg: already up to date', $msgs, true),
            'it is narrated as a skip');
        T::ok(count(array_filter($msgs, fn ($m) => str_starts_with($m, 'failed b.plg'))) === 0,
            'and never as a failure, even though the child exited 1');
        $state = threeu_json_read($tree['state'] . '/state.json');
        T::eq([], $state['lastUpdate']['failures'] ?? null, 'state.json records no failure');
        T::eq(['b.plg'], $state['lastUpdate']['skipped'] ?? null, 'it records the skip instead');
    }

    /** the single-update path names its failure and its status too. */
    public static function testSingleUpdateFailureIsNamed(): void {
        $tree = self::boot('single');
        self::seed($tree['state'], ['c.plg' => self::row('c.plg')]);
        $failText = 'install step failed: not enough space';

        [$out, $code] = self::run(['update', 'plugin', 'c.plg'], $tree,
            ['THREEU_STUB_FAIL' => 'c.plg', 'THREEU_STUB_FAIL_TEXT' => $failText]);

        T::eq(3, $code, 'a failed single update exits 3');
        $msgs = T::logMsgs($out);
        T::ok(in_array("failed c.plg exit=1: {$failText}", $msgs, true),
            'the single-update failure names its reason (not just "(exit 1)")');
        T::ok(in_array('RESULT failed 0/1 failed=1', $msgs, true),
            'its RESULT line says the run failed');
        $result = array_search('RESULT failed 0/1 failed=1', $msgs, true);
        $done = null;
        foreach ($msgs as $i => $m) { if (str_starts_with($m, 'DONE update')) { $done = $i; break; } }
        T::ok($result !== false && $done !== null && $result < $done,
            'RESULT precedes the DONE line');
        T::ok(count(array_filter($msgs, fn ($m) => str_starts_with($m, 'DONE update: 0 of 1 updated, 1 failed.'))) === 1,
            'the single-update closing line carries the same human counts');
        $state = threeu_json_read($tree['state'] . '/state.json');
        T::eq('update', $state['lastUpdate']['mode'] ?? null, 'the record names the single-update mode');
        T::eq($failText, $state['lastUpdate']['failures'][0]['reason'] ?? null,
            'with the reason preserved');
    }

    /** An id the last check did not list never reaches the OS primitive. */
    public static function testSingleUpdateRefusesAnUnlistedId(): void {
        $tree = self::boot('unlisted');
        self::seed($tree['state'], ['c.plg' => self::row('c.plg')]);
        [$out, $code] = self::run(['update', 'plugin', 'ghost.plg'], $tree);
        T::eq(1, $code, 'an unlisted id exits 1');
        $msgs = T::logMsgs($out);
        T::ok(in_array("ghost.plg is not in the last check's plugin list; run a check first", $msgs, true),
            'the refusal says why');
        T::ok(in_array('DONE update: nothing was updated', $msgs, true), 'the run still ends on its DONE line');
        T::ok(!str_contains($out, 'updating plugin ghost.plg'), 'no update was started');
    }
}
