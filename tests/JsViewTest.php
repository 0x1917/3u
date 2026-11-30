<?php
/**
 * JsViewTest — frontend behavior that lives in threeu.js: the view filter
 * (Updates default / Errors / All), the age formatting, the single null
 * placeholder, and the rendered table itself. The checks live in
 * tests/js/threeu-test.js (pure logic) and tests/js/threeu-render-test.js
 * (stub DOM + canned API), run under node — the repo has no JS test framework,
 * and node is the same tool the lint pass already requires. Skipped when node
 * is absent.
 */
final class JsViewTest {
    /** Run one node harness; returns [exit code, combined output]. */
    private static function runNode(string $node, string $script): array {
        $out = [];
        $code = 0;
        exec(escapeshellarg($node) . ' ' . escapeshellarg($script) . ' 2>&1', $out, $code);
        return [$code, trim(implode("\n", $out))];
    }

    public static function testFrontendViewAndFormatting(): void {
        $node = trim((string)shell_exec('command -v node 2>/dev/null'));
        if ($node === '') {
            echo "  SKIP tests/js/threeu-test.js (node unavailable)\n";
            return;
        }
        [$code, $text] = self::runNode($node, __DIR__ . '/js/threeu-test.js');
        if ($code !== 0) {
            fwrite(STDERR, $text . "\n");
        }
        T::ok($code === 0 && str_contains($text, '0 failed'),
            'threeu.js view filter, age formatting, null placeholder: ' . $text);
    }

    public static function testFrontendTableRendering(): void {
        $node = trim((string)shell_exec('command -v node 2>/dev/null'));
        if ($node === '') {
            echo "  SKIP tests/js/threeu-render-test.js (node unavailable)\n";
            return;
        }
        [$code, $text] = self::runNode($node, __DIR__ . '/js/threeu-render-test.js');
        if ($code !== 0) {
            fwrite(STDERR, $text . "\n");
        }
        T::ok($code === 0 && str_contains($text, '0 failed'),
            'threeu.js rendered table (view filter, age cell, chips): ' . $text);
    }

    public static function testFrontendChangelogRendering(): void {
        $node = trim((string)shell_exec('command -v node 2>/dev/null'));
        if ($node === '') {
            echo "  SKIP tests/js/changelog-render-test.js (node unavailable)\n";
            return;
        }
        [$code, $text] = self::runNode($node, __DIR__ . '/js/changelog-render-test.js');
        if ($code !== 0) {
            fwrite(STDERR, $text . "\n");
        }
        T::ok($code === 0 && str_contains($text, '0 failed'),
            'threeu.js changelog rendering (blocks, preamble, escaping): ' . $text);
    }

    /**
     * The settings panel itself: rendered order and subtext placement, the
     * rounded schedule presets, the donation stub, the unsaved-changes state
     * and the test-notification path — asserted against the real module with a
     * stub DOM (tests/js/settings-test.js).
     */
    public static function testSettingsPanelBehaviour(): void {
        $node = trim((string)shell_exec('command -v node 2>/dev/null'));
        if ($node === '') {
            echo "  SKIP tests/js/settings-test.js (node unavailable)\n";
            return;
        }
        [$code, $text] = self::runNode($node, __DIR__ . '/js/settings-test.js');
        if ($code !== 0) {
            fwrite(STDERR, $text . "\n");
        }
        T::ok($code === 0 && str_contains($text, '0 failed'),
            'threeu-settings.js panel (key subtext, rounded presets, donation stub, dirty state, test notification): ' . $text);
    }
}
