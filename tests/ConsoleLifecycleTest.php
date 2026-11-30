<?php
/**
 * ConsoleLifecycleTest — the console pane's scope and lifetime in threeu.js,
 * asserted against the real module with a stub DOM.
 *
 * The checks live in tests/js/console-lifecycle-test.js and run under node,
 * the same way JsViewTest drives the other frontend harnesses. Skipped when
 * node is absent.
 *
 * What it pins: the tail trim is announced instead of silently dropping the
 * front of the log; a reload starts an empty pane (nothing is persisted); a
 * deliberate Clear stays clean; only 3U's own DONE line ends a 3U run; and the
 * dialog's title answers the runner's RESULT line rather than always painting
 * a green "Finished".
 */
final class ConsoleLifecycleTest {
    public static function testConsoleLifecycle(): void {
        $node = trim((string)shell_exec('command -v node 2>/dev/null'));
        if ($node === '') {
            echo "  SKIP tests/js/console-lifecycle-test.js (node unavailable)\n";
            return;
        }
        $out = [];
        $code = 0;
        exec(escapeshellarg($node) . ' ' . escapeshellarg(__DIR__ . '/js/console-lifecycle-test.js') . ' 2>&1', $out, $code);
        $text = trim(implode("\n", $out));
        if ($code !== 0) {
            fwrite(STDERR, $text . "\n");
        }
        T::ok($code === 0 && str_contains($text, '0 failed'),
            'threeu.js console lifecycle (loud trim, persistence, own-DONE, RESULT status): ' . $text);
    }
}
