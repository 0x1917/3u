<?php
/**
 * RunnerNchanTest — nchan narration. The CLI runner is
 * driven exactly as StartCommand drives it: with a trailing `nchan` token,
 * against a publish.php stub under THREEU_DOCROOT. Narration must reach
 * channel 'plugins' (every `ts:level:3u: …` line, including the terminal
 * `…:3u: DONE <mode>`); without the token it must stay on stdout.
 */
final class RunnerNchanTest {
    /** Stub docroot exposing a publish() that records calls to a log file. */
    private static function stubDocroot(): string {
        $docroot = threeu_tmpdir('nchan-doc');
        mkdir($docroot . '/webGui/include', 0777, true);
        file_put_contents($docroot . '/webGui/include/publish.php',
            "<?php\n" .
            "function publish(\$channel, \$message) {\n" .
            "    file_put_contents(getenv('THREEU_TEST_PUBLOG'),\n" .
            "        \$channel . \"\\t\" . str_replace(\"\\n\", '\\\\n', \$message) . \"\\n\", FILE_APPEND);\n" .
            "}\n");
        return $docroot;
    }

    /**
     * Run scripts/3u in a child process with the runner's path constants
     * redirected to a scratch tree (env hook added for this suite).
     * @return array{0:string,1:int} combined output, exit code
     */
    private static function run(array $args, string $docroot, string $state, string $log): array {
        $root   = dirname(__DIR__);
        $php    = $root . '/tools/php';
        $runner = $root . '/source/scripts/3u';

        $env = [
            'THREEU_DOCROOT'     => $docroot,
            'THREEU_STATE_DIR'   => $state,
            'THREEU_FLASH_DIR'   => $state . '/flash',
            'THREEU_PLUGIN_DIR'  => $state . '/plug',
            'THREEU_TEST_PUBLOG' => $log,
        ];
        $saved = [];
        foreach ($env as $k => $v) { $saved[$k] = getenv($k); putenv("$k=$v"); }
        $cmdArgs = '';
        foreach ($args as $a) { $cmdArgs .= ' ' . escapeshellarg($a); }
        exec(escapeshellarg($php) . ' ' . escapeshellarg($runner) . $cmdArgs . ' 2>&1', $out, $code);
        foreach ($saved as $k => $v) { putenv($v === false ? $k : "$k=$v"); }
        return [implode("\n", $out), $code];
    }

    /**
     * The published messages, oldest first: the stub records one
     * `channel\tmessage` row per publish() call with the trailing newline
     * escaped, so the escape is trimmed back off before parsing.
     */
    private static function published(string $log): array {
        $msgs = [];
        foreach (explode("\n", (string)file_get_contents($log)) as $row) {
            if ($row === '') { continue; }
            $parts = explode("\t", $row, 2);
            $msgs[] = rtrim($parts[1] ?? '', "\\n");
        }
        return $msgs;
    }

    public static function testTrailingNchanPublishesNarrationAndDone(): void {
        $docroot = self::stubDocroot();
        $state   = threeu_tmpdir('nchan-state');
        $log     = $state . '/publish.log';
        file_put_contents($log, '');

        [$out, $code] = self::run(['update-all', 'plugins', 'nchan'], $docroot, $state, $log);

        T::eq(0, $code, 'runner exits 0 (nothing to update)');
        $msgs = self::published($log);
        T::ok($msgs !== []
              && count($msgs) === count(array_filter($msgs, fn ($m) => (bool)preg_match(T::LOG_META, $m))),
            "publish('plugins', …) received only `ts:level:3u: …` log lines");
        $parsed = T::logMsgs(implode("\n", $msgs));
        T::ok(count(array_filter($parsed, fn ($m) => str_starts_with($m, 'nothing to update'))) === 1,
            'summary line reached the channel');
        T::ok(str_starts_with($parsed[count($parsed) - 1] ?? '', 'DONE update-all'),
            'terminal DONE line reached the channel');
        T::ok(!str_contains($out, ':3u: '), 'nothing narrated to stdout in nchan mode');
        $stored = (string)@file_get_contents($state . '/console.log');
        T::ok(str_contains($stored, 'DONE update-all'), 'the run is recorded in the persistent console file');
        $rows = array_values(array_filter(explode("\n", trim($stored)),
            fn ($l) => (bool)preg_match(T::LOG_META, $l)));
        T::eq(count($rows), count(array_filter(explode("\n", trim($stored)), fn ($l) => $l !== '')),
            'every stored console line carries the 3U log shape');
    }

    public static function testWithoutNchanStaysOnStdout(): void {
        $docroot = self::stubDocroot();
        $state   = threeu_tmpdir('nchan-state');
        $log     = $state . '/publish.log';
        file_put_contents($log, '');

        [$out, $code] = self::run(['update-all', 'plugins'], $docroot, $state, $log);

        T::eq(0, $code, 'runner exits 0');
        T::ok(count(array_filter(T::logMsgs($out), fn ($m) => str_starts_with($m, 'DONE update-all'))) === 1,
            'DONE stays on stdout without the token');
        T::eq('', (string)file_get_contents($log), 'publish() never called without the token');
        $stored = (string)@file_get_contents($state . '/console.log');
        T::ok(str_contains($stored, 'DONE update-all'),
            'a scheduled run without nchan still records the console file');
    }

    public static function testNchanPublishesSingleLine(): void {
        $docroot = self::stubDocroot();
        $state   = threeu_tmpdir('nchan-state');
        $log     = $state . '/publish.log';
        file_put_contents($log, '');

        [$out, $code] = self::run(['version', 'nchan'], $docroot, $state, $log);

        T::eq(0, $code, 'version exits 0');
        $logged = (string)file_get_contents($log);
        T::ok(str_contains($logged, "plugins\t3u "), 'version line published to channel plugins');
        T::ok(!str_contains($out, '2026.10.12'), 'version did not go to stdout in nchan mode');
    }
}
