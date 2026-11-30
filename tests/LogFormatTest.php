<?php
/**
 * LogFormatTest — the one 3U log-line shape.
 *
 * Every narrated line is `YYYY-MM-DD HH:MM:SS:<level>:3u: <message>`: the
 * timestamp and the metadata fields are colon-delimited, and the message
 * starts after the final colon. The frontend's console pane keys on exactly
 * this block (threeu.js META), so the shape is a contract, not decoration.
 * What it pins:
 *
 *  - threeu_log_line builds the block with the current box-local time, the
 *    level, and the source tag `3u`, then one space and the message,
 *  - threeu_log publishes that line through the narration sink,
 *  - a real runner run narrates NOTHING outside the shape: every stdout line
 *    of `3u update-all plugins` parses as one metadata block + message, and
 *    the run still closes on the DONE message the frontend ends runs on.
 *
 * The syslog side (threeu_logger) keeps its own envelope: `logger -t 3u`
 * already stamps the time and the `3u` tag with the colon boundary, so its
 * message stays bare instead of carrying a second metadata block
 * (docs/api.md, "Output format").
 */
final class LogFormatTest {
    /** The block carries the current time, the level, the source, and the message. */
    public static function testLogLineShape(): void {
        $before = time();
        $line = threeu_log_line('info', 'check starting');
        $after = time();
        T::ok((bool)preg_match(T::LOG_META, $line), 'the line matches the canonical shape');
        $ts = null;
        if (preg_match(T::LOG_META, $line, $m)) { $ts = $m[1]; }
        T::ok($ts !== null && strtotime($ts) !== false
              && strtotime($ts) >= $before && strtotime($ts) <= $after + 1,
            'the timestamp is the current box time');
        $lines = T::logLines($line);
        T::eq(['level' => 'info', 'msg' => 'check starting'], $lines[0] ?? null,
            'level and message parse out of the block');
        T::ok(str_contains($line, ':info:3u: check starting'),
            'the metadata block ends with a colon before the message');
    }

    /** A message with its own colons stays whole after the boundary. */
    public static function testTheMessageMayContainColons(): void {
        $line = threeu_log_line('error', 'failed b.plg exit=1: install.sh returned 2');
        $lines = T::logLines($line);
        T::eq('failed b.plg exit=1: install.sh returned 2', $lines[0]['msg'] ?? null,
            'only the metadata block is parsed; the message keeps every colon');
    }

    /** threeu_log goes through the narration sink: exactly one line on stdout. */
    public static function testLogPublishesOneWellFormedLine(): void {
        ob_start();
        threeu_log('warn', 'busy (pid 7)');
        $out = (string)ob_get_clean();
        $lines = T::logLines($out);
        T::eq(1, count($lines), 'exactly one well-formed line reaches stdout');
        T::eq(['level' => 'warn', 'msg' => 'busy (pid 7)'], $lines[0] ?? null,
            'with its level and message');
        T::ok(str_ends_with($out, "\n"), 'and it ends its own line');
    }

    /**
     * The acceptance case, against the REAL runner: whatever a run narrates,
     * every stdout line parses as `ts:level:3u: message` — nothing else is
     * narration. An empty scratch tree gives the whole line family in one
     * run: the summary, the RESULT, and the closing DONE.
     */
    public static function testEveryRunnerNarrationLineCarriesTheMetadata(): void {
        $root = dirname(__DIR__);
        $state = threeu_tmpdir('logformat-state');
        $env = ['THREEU_STATE_DIR' => $state, 'THREEU_FLASH_DIR' => $state,
                'THREEU_PLUGIN_DIR' => $state . '/plug'];
        $saved = [];
        foreach ($env as $k => $v) { $saved[$k] = getenv($k); putenv("$k=$v"); }
        exec(escapeshellarg($root . '/tools/php') . ' ' . escapeshellarg($root . '/source/scripts/3u')
             . " update-all plugins 2>&1", $out, $code);
        foreach ($saved as $k => $v) { putenv($v === false ? $k : "$k=$v"); }
        $text = implode("\n", $out);

        T::eq(0, $code, 'the empty run succeeds');
        $lines = array_values(array_filter(explode("\n", $text), fn ($l) => $l !== ''));
        T::ok(count($lines) >= 3, 'the run narrates its summary, RESULT and DONE');
        foreach ($lines as $i => $line) {
            T::ok((bool)preg_match(T::LOG_META, $line),
                'stdout line ' . ($i + 1) . ' carries the metadata block: ' . var_export($line, true));
        }
        $msgs = T::logMsgs($text);
        T::ok(str_starts_with($msgs[count($msgs) - 1] ?? '', 'DONE update-all'),
            'the run still closes on the DONE message (the frontend ends runs on it)');
    }
}
