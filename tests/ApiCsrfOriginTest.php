<?php
/**
 * ApiCsrfOriginTest — the frontend keeps its data plane on the page's own
 * origin. The documented ?threeu-api= dev fixture is refused unless it
 * resolves there (10-core.js), so a crafted page URL cannot repoint
 * get-status, changelogs and settings at an attacker-run API and forge the
 * rows the page paints and the ids it posts to StartCommand. The
 * X-CSRF-Token header follows the same resolved-origin test, as defense in
 * depth. The check lives in tests/js/api-origin-test.js, run under node like
 * the other frontend harnesses; skipped when node is absent.
 */
final class ApiCsrfOriginTest {
    public static function testCsrfTokenStaysOnOrigin(): void {
        $node = trim((string)shell_exec('command -v node 2>/dev/null'));
        if ($node === '') {
            echo "  SKIP tests/js/api-origin-test.js (node unavailable)\n";
            return;
        }
        $out = [];
        $code = 0;
        exec(escapeshellarg($node) . ' ' . escapeshellarg(__DIR__ . '/js/api-origin-test.js') . ' 2>&1', $out, $code);
        $text = trim(implode("\n", $out));
        if ($code !== 0) {
            fwrite(STDERR, $text . "\n");
        }
        T::ok($code === 0 && str_contains($text, '0 failed'),
            'threeu.js keeps its data plane and CSRF header on origin: ' . $text);
    }
}
