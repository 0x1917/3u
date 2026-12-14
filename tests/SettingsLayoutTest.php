<?php
/**
 * SettingsLayoutTest — on the settings tab the space between
 * a key and its value, and between one setting's row and the next, was wide
 * enough that tracing a line across a long form lost the pairing. The panel is
 * laid out by two shipped files (threeu-settings.js emits one key cell and one
 * value cell per setting; threeu.css places them), so the geometry is checked
 * in the stylesheet and the row shape in the module.
 */
final class SettingsLayoutTest {
    private static function rule(string $css, string $sel): ?string {
        if (!preg_match('/^' . preg_quote($sel, '/') . '\s*\{([^}]*)\}/m', $css, $m)) {
            return null;
        }
        return $m[1];
    }

    /** The raw `gap:` shorthand value of a rule, or null. */
    private static function gapValue(string $body): ?string {
        return preg_match('/gap\s*:\s*([^;]+);/', $body, $m) ? trim($m[1]) : null;
    }

    /** The shorthand's first value (the row gap), where both tracks are calc(). */
    private static function rowGap(string $body): ?string {
        $value = self::gapValue($body);
        if ($value === null) {
            return null;
        }
        $pos = strpos($value, ' calc(');
        return $pos !== false ? substr($value, 0, $pos) : $value;
    }

    /** The shorthand's second value (the column gap). A calc() carries spaces
     *  and nests parentheses (var()), so the value is read from the LAST
     *  calc( to the end, or as one run of non-space characters. */
    private static function columnGap(string $body): ?string {
        $value = self::gapValue($body);
        if ($value === null) {
            return null;
        }
        $pos = strrpos($value, 'calc(');
        if ($pos !== false) {
            return substr($value, $pos);
        }
        return preg_match('/(\S+)\s*$/', $value, $m) ? $m[1] : null;
    }

    public static function testTheKeyValueGridKeepsAKeyAndItsValueTogether(): void {
        $css = (string)file_get_contents(dirname(__DIR__) . '/source/sheets/threeu.css');
        $grid = self::rule($css, '.thu-grid');
        T::ok($grid !== null, 'the settings panel\'s key/value grid is present');
        T::eq('calc(4 * var(--tu-space))', self::columnGap((string)$grid),
            'the column gap — the space between a key and its value — is four spaces');
        T::eq('calc(1.25 * var(--tu-space))', self::rowGap((string)$grid),
            'the base row gap separates settings without subtext');
        /* the fix is spacing: the grid stays a two-column key/value layout */
        T::ok(str_contains((string)$grid, 'grid-template-columns:'),
            'the panel keeps its key/value column layout');
        T::ok(str_contains((string)$grid, 'display: grid'),
            'the panel is still one grid, one row per setting');
    }

    /** The key cell is wide enough that its subtext reads as prose, not a
     *  narrow block; the value column starts further right accordingly. */
    public static function testTheKeyCellIsWideSoTheSubtextFlows(): void {
        $css = (string)file_get_contents(dirname(__DIR__) . '/source/sheets/threeu.css');
        $grid = (string)self::rule($css, '.thu-grid');
        preg_match('/grid-template-columns\s*:\s*([^;]+);/', $grid, $m);
        $tracks = trim($m[1] ?? '');
        T::ok(preg_match('/^minmax\(\s*\d+px\s*,\s*(\d+)px\s*\)\s/', $tracks, $k) === 1,
            'the key cell is bounded on both sides');
        T::ok((int)($k[1] ?? 0) >= 360,
            'the key cell is 360px or wider, so its subtext flows instead of stacking into a block');
        T::ok(preg_match('/\sminmax\(\s*0\s*,\s*1fr\s*\)$/', $tracks) === 1,
            'the value cell takes the width the key cell leaves');
    }

    /** A key and its value share the first-line baseline, so a long hint under
     *  the key (the Docker Hub Token row) still lines the input up with the key
     *  rather than dropping the value below it. */
    public static function testEveryKeyAndValueShareOneBaseline(): void {
        $css = (string)file_get_contents(dirname(__DIR__) . '/source/sheets/threeu.css');
        $grid = (string)self::rule($css, '.thu-grid');
        T::ok(preg_match('/align-items:\s*baseline\s*;/', $grid) === 1,
            'the settings grid aligns each key and its value on one baseline');
        T::ok(!preg_match('/align-items:\s*(start|center|end)\s*;/', $grid),
            'the row is not top-aligned, so the Docker Hub Token input sits on the key line');
    }

    /** Only a key with subtext gets the extra breathing room under its row. */
    public static function testOnlyKeysWithSubtextGetTheExtraRowStep(): void {
        $css = (string)file_get_contents(dirname(__DIR__) . '/source/sheets/threeu.css');
        $label = (string)self::rule($css, '.thu-grid > label:has(.thu-hint)');
        T::ok(preg_match('/margin-bottom:\s*calc\(1\.25 \* var\(--tu-space\)\)\s*;/', $label) === 1,
            'a key with a hint adds one base step below its row');
        $field = (string)self::rule($css, '.thu-grid > label:has(.thu-hint) + .thu-field');
        T::ok(preg_match('/margin-bottom:\s*calc\(1\.25 \* var\(--tu-space\)\)\s*;/', $field) === 1,
            'and its value cell carries the same step, so the row grows together');
    }

    /** The token keys start level with their input boxes, whatever the hint length. */
    public static function testTheTokenKeysStartLevelWithTheirInputBoxes(): void {
        $js = (string)file_get_contents(dirname(__DIR__) . '/source/javascript/threeu-settings.js');
        T::ok(str_contains($js, '<div class="thu-grid thu-grid-tokens">'),
            'the API Tokens grid opts into top alignment');

        $css = (string)file_get_contents(dirname(__DIR__) . '/source/sheets/threeu.css');
        $grid = (string)self::rule($css, '.thu-grid-tokens');
        T::ok(preg_match('/align-items:\s*start\s*;/', $grid) === 1,
            'every token row starts at the same top edge');
        $label = (string)self::rule($css, '.thu-grid-tokens > label');
        T::ok(preg_match('/padding-top:\s*0\s*;/', $label) === 1,
            'the token key keeps no top padding above its first line');
    }

    /** One key cell then one value cell per setting — the order the gap joins. */
    public static function testEachSettingIsOneKeyCellAndOneValueCell(): void {
        $js = (string)file_get_contents(dirname(__DIR__) . '/source/javascript/threeu-settings.js');
        T::ok(str_contains($js, "return '<label data-tu-key=\"' + esc(key) + '\">' + esc(key) +"),
            'a setting renders its key cell first');
        T::ok(str_contains($js, "'</label><div class=\"thu-field\">' + control + '</div>'"),
            'and its value cell immediately after the key cell');
        T::ok(!str_contains($js, 'data-tu-row'),
            'no conditional track-list row remains (every item is tracked)');
    }

    /** The key-cell hint AND the section footnote break at ONE
     *  column. The hints are capped by the key cell; the footnote used to run
     *  the full value-column width, so it now carries the same cap. */
    public static function testEverySubtextWrapsAtTheSameColumn(): void {
        $css = (string)file_get_contents(dirname(__DIR__) . '/source/sheets/threeu.css');
        $grid = (string)self::rule($css, '.thu-grid');
        preg_match('/grid-template-columns\s*:\s*([^;]+);/', $grid, $m);
        preg_match('/^minmax\(\s*\d+px\s*,\s*(\d+)px\)/', trim($m[1] ?? ''), $k);
        $cap = (int)($k[1] ?? 0);
        T::ok($cap > 0, 'the key cell, which sets the wrap column, is bounded');

        $note = (string)self::rule($css, '.thu-note');
        preg_match('/max-width:\s*(\d+)px/', $note, $n);
        T::ok($n !== [], 'the section footnote is width-capped, so it stops running wide');
        T::eq($cap, (int)($n[1] ?? -1),
            'the footnote wraps at the same column as the key-cell subtext');
    }

}
