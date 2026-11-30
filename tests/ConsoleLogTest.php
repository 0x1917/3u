<?php
/**
 * ConsoleLogTest — the main-tab console reads the
 * docker channel's HTML payload as text instead of printing the markup, and a
 * run's dialog narrates only its own operation while the console pane keeps the
 * session history.
 *
 * The checks live in tests/js/console-log-test.js — a stub runtime + a stub
 * nchan stream, run under node. Skipped when node is absent.
 */
final class ConsoleLogTest {
    public static function testConsoleRenderingAndRunLogScope(): void {
        $node = trim((string)shell_exec('command -v node 2>/dev/null'));
        if ($node === '') {
            echo "  SKIP tests/js/console-log-test.js (node unavailable)\n";
            return;
        }
        $script = __DIR__ . '/js/console-log-test.js';
        $out = [];
        $code = 0;
        exec(escapeshellarg($node) . ' ' . escapeshellarg($script) . ' 2>&1', $out, $code);
        $text = trim(implode("\n", $out));
        if ($code !== 0) {
            fwrite(STDERR, $text . "\n");
        }
        T::ok($code === 0 && str_contains($text, '0 failed'),
            'threeu.js console text + run-dialog log scope: ' . $text);
    }
}
