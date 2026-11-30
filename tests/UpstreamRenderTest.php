<?php
/**
 * UpstreamRenderTest — the frontend side of the version columns: the
 * Upstream cell is never blank (resolved release → upstream digest → the ONE
 * em-dash placeholder), an error entry names the failure and says why, and the
 * landing banner states what the run-level code means. The checks live in
 * tests/js/threeu-upstream-test.js (stub DOM + canned API), run under node —
 * the same tool the lint pass requires. Skipped when node is absent.
 */
final class UpstreamRenderTest {
    public static function testUpstreamAndErrorRendering(): void {
        $node = trim((string)shell_exec('command -v node 2>/dev/null'));
        if ($node === '') {
            echo "  SKIP tests/js/threeu-upstream-test.js (node unavailable)\n";
            return;
        }
        $out = [];
        $code = 0;
        exec(escapeshellarg($node) . ' ' . escapeshellarg(__DIR__ . '/js/threeu-upstream-test.js') . ' 2>&1',
            $out, $code);
        $text = trim(implode("\n", $out));
        if ($code !== 0) {
            fwrite(STDERR, $text . "\n");
        }
        T::ok($code === 0 && str_contains($text, '0 failed'),
            'threeu.js upstream cell + error reason rendering: ' . $text);
    }
}
