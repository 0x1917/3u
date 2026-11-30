<?php
/**
 * ToolbarFeedbackTest — the toolbar: the Refresh control's
 * in-progress state, the row action buttons (square icon controls, outward
 * buttons first, upload glyph on the update action), and the stylesheet
 * invariants behind them (one control height per scale, square icon box, no
 * red tint on the version columns).
 *
 * The checks live in tests/js/threeu-toolbar-test.js — a stub DOM + a
 * controllable API, run under node (the same tool the lint pass already
 * requires). Skipped when node is absent.
 */
final class ToolbarFeedbackTest {
    public static function testToolbarFeedbackAndButtonStyling(): void {
        $node = trim((string)shell_exec('command -v node 2>/dev/null'));
        if ($node === '') {
            echo "  SKIP tests/js/threeu-toolbar-test.js (node unavailable)\n";
            return;
        }
        $script = __DIR__ . '/js/threeu-toolbar-test.js';
        $out = [];
        $code = 0;
        exec(escapeshellarg($node) . ' ' . escapeshellarg($script) . ' 2>&1', $out, $code);
        $text = trim(implode("\n", $out));
        if ($code !== 0) {
            fwrite(STDERR, $text . "\n");
        }
        T::ok($code === 0 && str_contains($text, '0 failed'),
            'threeu.js refresh feedback + row/toolbar button styling: ' . $text);
    }
}
