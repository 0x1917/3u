<?php
/**
 * ConsoleHistoryTest — the persistent console log.
 *
 * Every 3U narration line goes through threeu_pub, which records it in the
 * state dir's console.log. The API serves the stored tail (get-console) so a
 * new tab opens on the history, and Clear empties the stored log (clear-console)
 * together with its flash snapshot. Only 3U's own `ts:level:3u: message` lines
 * enter the file.
 */
final class ConsoleHistoryTest {

    private static function meta(string $msg, string $level = 'info'): string {
        return '2026-12-22 09:00:00:' . $level . ':3u: ' . $msg;
    }

    /** Only 3U's log lines enter the file; foreign text and the docker channel do not. */
    public static function testRecordKeepsOnly3uLogLines(): void {
        $dir = threeu_tmpdir('console-log');
        $file = $dir . '/console.log';
        threeu_console_log_file($file);
        ob_start();
        threeu_pub(self::meta('hello') . "\n");
        threeu_pub("foreign line\n");
        threeu_pub(self::meta('careful', 'warn') . "\n");
        threeu_pub(self::meta('docker line'), 'docker');
        ob_end_clean();
        $lines = @file($file, FILE_IGNORE_NEW_LINES) ?: [];
        T::eq([self::meta('hello'), self::meta('careful', 'warn')], $lines,
            'only the plugin-channel 3U log lines are stored');
        $read = threeu_console_read();
        T::eq(['lines' => $lines, 'total' => 2], $read, 'read returns the stored lines and total');
        threeu_console_log_file('');
        threeu_rrmdir($dir);
    }

    /** The file is capped: a large file is cut back to the last 1000 lines. */
    public static function testRecordCapsTheFile(): void {
        $dir = threeu_tmpdir('console-cap');
        $file = $dir . '/console.log';
        threeu_console_log_file($file);
        $rows = [];
        for ($i = 0; $i < 1200; $i++) {
            $rows[] = '2026-12-22 09:00:00:info:3u: line ' . $i . ' ' . str_repeat('x', 220);
        }
        threeu_console_record(implode("\n", $rows) . "\n");
        $lines = file($file, FILE_IGNORE_NEW_LINES) ?: [];
        T::eq(1000, count($lines), 'after the cap the file keeps the last 1000 lines');
        T::ok(str_contains($lines[count($lines) - 1] ?? '', 'line 1199 '), 'the newest line survives');
        T::ok(!str_contains($lines[0] ?? '', 'line 0 '), 'the oldest lines are gone');
        threeu_console_log_file('');
        threeu_rrmdir($dir);
    }

    /** read(tail) returns the newest tail and the true line count. */
    public static function testReadReturnsTailAndTotal(): void {
        $dir = threeu_tmpdir('console-tail');
        $file = $dir . '/console.log';
        threeu_console_log_file($file);
        $rows = [];
        for ($i = 0; $i < 510; $i++) { $rows[] = self::meta('line ' . $i); }
        threeu_console_record(implode("\n", $rows) . "\n");
        $read = threeu_console_read(500);
        T::eq(510, $read['total'], 'total is the file line count');
        T::eq(500, count($read['lines']), 'lines is the requested tail');
        T::eq(self::meta('line 10'), $read['lines'][0] ?? null, 'the tail starts at line 10');
        T::eq(self::meta('line 509'), $read['lines'][499] ?? null, 'and ends at the newest');
        threeu_console_log_file('');
        threeu_rrmdir($dir);
    }

    /** Every line of a runner run is recorded, scheduled (no nchan) runs included. */
    public static function testRunnerRecordsConsoleLog(): void {
        $root = dirname(__DIR__);
        $state = threeu_tmpdir('console-runner');
        $env = ['THREEU_STATE_DIR' => $state, 'THREEU_FLASH_DIR' => $state,
                'THREEU_PLUGIN_DIR' => $state . '/plug'];
        $saved = [];
        foreach ($env as $k => $v) { $saved[$k] = getenv($k); putenv("$k=$v"); }
        exec(escapeshellarg($root . '/tools/php') . ' ' . escapeshellarg($root . '/source/scripts/3u')
             . " update-all plugins 2>&1", $out, $code);
        foreach ($saved as $k => $v) { putenv($v === false ? $k : "$k=$v"); }
        T::eq(0, $code, 'the runner run succeeds');
        $raw = (string)@file_get_contents($state . '/console.log');
        $lines = $raw === '' ? [] : explode("\n", trim($raw));
        T::ok(count($lines) >= 3, 'the run lines are in the persistent console file');
        T::ok(str_contains($lines[count($lines) - 1] ?? '', 'DONE update-all'),
            'including its DONE line');
        T::ok($lines === array_values(array_filter($lines, fn ($l) => (bool)preg_match(T::LOG_META, $l))),
            'and every stored line has the 3U log shape');
        threeu_rrmdir($state);
    }

    /** get-console returns the stored tail; clear-console empties state and flash copies. */
    public static function testApiGetAndClearConsole(): void {
        $root = dirname(__DIR__);
        $dir = threeu_tmpdir('console-api');
        $state = $dir . '/state';
        $flash = $dir . '/flash';
        mkdir($state, 0777, true);
        mkdir($flash, 0777, true);
        $lines = self::meta('one') . "\n" . self::meta('two') . "\n";
        file_put_contents($state . '/console.log', $lines);
        file_put_contents($flash . '/console.log', $lines);
        $env = 'THREEU_API_TEST=1 THREEU_PLUGIN_DIR=' . escapeshellarg($root . '/source')
            . ' THREEU_STATE_DIR=' . escapeshellarg($state) . ' THREEU_FLASH_DIR=' . escapeshellarg($flash);
        $call = function (array $body) use ($env, $root, $dir): array {
            $p = proc_open($env . ' ' . escapeshellarg($root . '/tools/php') . ' ' . escapeshellarg($root . '/source/api.php'),
                [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', $dir . '/api.stderr', 'w']], $pipes);
            fwrite($pipes[0], (string)json_encode($body));
            fclose($pipes[0]);
            $out = (string)stream_get_contents($pipes[1]);
            fclose($pipes[1]);
            proc_close($p);
            $doc = json_decode($out, true);
            return is_array($doc) ? $doc : [];
        };
        $got = $call(['action' => 'get-console']);
        T::eq(true, $got['ok'] ?? null, 'get-console answers');
        T::eq([self::meta('one'), self::meta('two')], $got['data']['lines'] ?? null, 'with the stored lines');
        T::eq(2, $got['data']['total'] ?? null, 'and the total');

        $cleared = $call(['action' => 'clear-console']);
        T::eq(['cleared' => true], $cleared['data'] ?? null, 'clear-console reports cleared');
        T::ok(!file_exists($state . '/console.log'), 'the state console file is removed');
        T::ok(!file_exists($flash . '/console.log'), 'and the flash snapshot is removed');
        $after = $call(['action' => 'get-console']);
        T::eq(['lines' => [], 'total' => 0], $after['data'] ?? null, 'and the next read is empty');
        threeu_rrmdir($dir);
    }
}
