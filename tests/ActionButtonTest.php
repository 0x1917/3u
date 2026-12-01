<?php
/**
 * ActionButtonTest — the row action column:
 *
 *   - hovering the update control shows the green state, a green wash above
 *     the standard rest look, and never blacks it out
 *   - the ignore control's hover red is its BORDER alone, not the fill or glyph
 *   - the changelog control uses the less-rounded 6px row-control radius, not
 *     the 10px panel radius
 *   - the icon cluster is grouped, and the update control stands apart
 *   - every action button has room around it
 *   - a pinned-tag row renders a real (disabled) button in the action column,
 *     never the bare sentence "edit tag to update"
 *
 * The hover rules are read from the shipped stylesheet because the failure they
 * fix is a cascade fight with the webGUI's own sheet: its hover rule ends with
 * `background-color: var(--hover-button-background) !important` (and the black
 * theme points that variable at a red/orange gradient), so a payload hover
 * without !important is silently replaced. The rendered action cells are
 * asserted against the real module under node (tests/js/action-buttons-test.js).
 */
final class ActionButtonTest {
    private static function source(string $rel): string {
        return (string)file_get_contents(dirname(__DIR__) . '/source/' . $rel);
    }

    /** The body of the first rule whose selector is exactly $sel. */
    private static function rule(string $css, string $sel): ?string {
        if (!preg_match('/^' . preg_quote($sel, '/') . '\s*\{([^}]*)\}/m', $css, $m)) {
            return null;
        }
        return $m[1];
    }

    /**
     * The cascade half: every hover fill must answer the webGUI's
     * !important hover background, or the theme's gradient (not our tint) is
     * what the user sees.
     */
    public static function testEveryButtonHoverAnswersTheFrameworkFill(): void {
        $css = self::source('sheets/threeu.css');
        $hovers = [
            '.thu-iconbtn:hover',
            '.thu-btn:hover:not([disabled])',
            'button.thu-btn-primary:hover:not([disabled])',
            'button.thu-btn-sm.thu-updbtn:not([disabled]):hover',
            '.thu-btn.thu-coffee:hover',
            'button.thu-cl-btn:hover',
        ];
        foreach ($hovers as $sel) {
            $body = self::rule($css, $sel);
            T::ok($body !== null, "the hover rule for $sel is present");
            T::ok(preg_match('/background-color:\s*[^;]+!important/', (string)$body) === 1,
                "$sel sets its hover fill with !important — the webGUI declares its own hover "
                . 'background !important, so a plain declaration never reaches the screen');
        }
    }

    /**
     * The row update control is a
     * standard button at rest and steps to the update green ON HOVER — a
     * green wash, a green border, a green glyph. The wash is stated
     * !important because the webGUI's own hover background is !important and
     * would otherwise replace it with the theme's gradient.
     */
    public static function testTheUpdateControlHoverHighlightsGreen(): void {
        $css = self::source('sheets/threeu.css');
        $hover = (string)self::rule($css, 'button.thu-btn-sm.thu-updbtn:not([disabled]):hover');
        /* The green is a gradient-IMAGE wash over the solid
           panel fill — a bare 16%-alpha color is 84% transparent, and the
           framework's shorthand hover rule clears the fill under it. */
        T::ok(preg_match('/background-image:\s*linear-gradient\(rgba\(114,\s*183,\s*114,[^)]*\)/', $hover) === 1,
            'the hover wash is the update green as an image over the fill');
        T::ok(str_contains($hover, 'background-color: var(--tu-panel-2) !important'),
            '...and the solid fill is re-stated at hover specificity, so the button never reads transparent');
        T::ok(str_contains($hover, 'border-color: var(--tu-green)'),
            'the hover border is the update green');
        T::ok(str_contains($hover, 'color: var(--tu-green)'),
            'the hover glyph is the update green, so the whole control reads green under the pointer');
        T::ok(self::rule($css, 'button.thu-btn-sm.thu-updbtn:not([disabled])') === null,
            'the rest state carries no fill of its own — the standard button look stands');
    }

    /**
     * The red on the ignore control is its BORDER, on hover
     * only. The fill is the same accent wash every icon control takes, and the
     * glyph keeps its normal accent colour — the control must not turn into a
     * solid red state.
     */
    public static function testTheIgnoreControlHoverCarriesARedBorderOnly(): void {
        $css = self::source('sheets/threeu.css');
        $hover = (string)self::rule($css, 'button.thu-iconbtn[data-tu-ig]:hover');
        T::ok($hover !== '', 'the ignore control has a hover rule of its own');
        T::ok(str_contains($hover, 'border-color: var(--tu-red)'),
            'its border takes the error red on hover');
        T::ok(!str_contains($hover, 'background-color'),
            'the hover does not paint a red fill — the icon control keeps its normal hover wash');
        T::ok(!preg_match('/(?:^|;)\s*color:\s*var\(--tu-red\)/', $hover),
            'and the glyph keeps its normal colour, so the red is the border alone');
        $wash = (string)self::rule($css, '.thu-iconbtn:hover');
        T::ok(preg_match('/background-color:\s*rgba\(127,\s*178,\s*240,[^)]*\)\s*!important/', $wash) === 1,
            'the shared icon hover still supplies the accent wash the ignore control inherits');
    }

    /**
    /**
     * The changelog control uses the plugin's less-rounded
     * control template: the 6px radius of the row's other quiet controls, not
     * the 10px panel radius that read as a pill on a short button.
     * The button grew from 26px to 30px (requested: a bit
     * taller), still under the 32px row control scale.
     */
    public static function testTheChangelogButtonUsesTheLessRoundedTemplate(): void {
        $css = self::source('sheets/threeu.css');
        $cl = (string)self::rule($css, 'button.thu-cl-btn');
        T::ok($cl !== '', 'the changelog button has a rule of its own');
        T::ok(preg_match('/border-radius:\s*(\d+)px/', $cl, $m) === 1,
            'the changelog button states its radius as a concrete value');
        $radius = (int)($m[1] ?? 0);
        $iconRadius = (int)(preg_match('/border-radius:\s*(\d+)px/',
            (string)self::rule($css, 'button.thu-iconbtn'), $im) === 1 ? $im[1] : 0);
        T::eq($iconRadius, $radius,
            'it shares the 6px radius of the row\'s other quiet controls (the icon buttons)');
        T::ok($radius < 10,
            "the changelog control is less rounded than the 10px panel radius ({$radius}px)");
        T::ok(preg_match('/height:\s*(\d+)px/', $cl, $hm) === 1, 'it keeps a compact height');
        T::eq(30, (int)($hm[1] ?? 0),
            'the 30px height (a bit taller than 26px) still fits the row');
    }

    /**
     * The right-hand action column reads as one evenly spaced
     * run of controls. The icon cluster used to sit at 8px while the update
     * control was pushed 16px away from it, so the column had two different
     * gaps (it was separated on purpose; the layout has since asked
     * for uniform spacing). Both gaps are now the app's one spacing token.
     */
    public static function testTheRightHandColumnButtonsAreUniformlySpaced(): void {
        $css = self::source('sheets/threeu.css');
        $links = (string)self::rule($css, '.thu-act-links');
        T::ok(preg_match('/gap:\s*([^;]+);/', $links, $m) === 1, 'the icon cluster states its gap');
        $gap = trim($m[1] ?? '');
        T::eq('4px', $gap,
            'the buttons sit one tight 4px step apart (the padding between the action buttons was reduced from the 8px token)');

        $main = (string)self::rule($css, '.thu-act-main');
        T::ok(preg_match('/padding-left:\s*([^;]+);/', $main, $mm) === 1,
            'the update control states its separation from the icon cluster');
        T::eq($gap, trim($mm[1] ?? ''),
            'the update control stands exactly as far from the cluster as the icons stand from each other — one uniform gap for the whole column');

        preg_match('/width:\s*(\d+)px/', $links, $w);
        T::eq(3 * 32 + 2 * 4, (int)($w[1] ?? 0),
            'the icon slot still fits the worst case — three 32px controls at the 4px gap (the changelog control left the cluster for its own column)');
        T::ok(!str_contains($main, 'width:'),
            'the update slot is still the width of the control itself, so the margin is the only separation');
    }

    /** The action column renders buttons (or nothing), never raw text. */
    public static function testTheWatchRowRendersAButtonNotRawActionText(): void {
        $js = threeu_js();
        T::ok(!str_contains($js, '>edit tag to update<'),
            'no action cell prints the sentence "edit tag to update" as visible text');

        $node = trim((string)shell_exec('command -v node 2>/dev/null'));
        if ($node === '') {
            echo "  SKIP tests/js/action-buttons-test.js (node unavailable)\n";
            return;
        }
        $out = [];
        $code = 0;
        exec(escapeshellarg($node) . ' ' . escapeshellarg(__DIR__ . '/js/action-buttons-test.js') . ' 2>&1', $out, $code);
        $text = trim(implode("\n", $out));
        if ($code !== 0) {
            fwrite(STDERR, $text . "\n");
        }
        T::ok($code === 0 && str_contains($text, '0 failed'),
            'the rendered action column carries only buttons: ' . $text);
    }

    /**
     * An entry with no changelog source shows a warning chip, not a
     * button (there is nothing to click) and not a silent placeholder.
     */
    public static function testTheNoSourceChipReadsAsAWarning(): void {
        $css = self::source('sheets/threeu.css');
        $rule = (string)self::rule($css, '.thu-cl-err');
        T::ok($rule !== '', 'the no-source chip has a rule of its own');
        T::ok(preg_match('/color:\s*var\(--tu-amber\)/', $rule) === 1,
            'it is drawn in the warning colour');
        T::ok(preg_match('/border:\s*1px dashed/', $rule) === 1,
            'and in a dashed border, so it does not read as a button');
        /* The chip opens the dialog that names the missing repository, so it
           wears the hand like every other control in the column. `help` made the
           column alternate between a hand and a question mark. */
        T::ok(preg_match('/cursor:\s*pointer/', $rule) === 1,
            'the cursor says it is pressable, the same hand the real button has');
        T::ok(preg_match('/height:\s*30px/', $rule) === 1,
            'it keeps the changelog control height, so the row stays aligned');
    }

    /**
     * The hand is declared on the control AND inherited by its descendants, and
     * the runner that holds a row's controls carries it too.
     *
     * A <button> that keeps the platform appearance can ignore its own `cursor`
     * declaration (reported on WebKit, and the same symptom reproduces on
     * Blink/Chromium): the element computes `pointer`, yet only the glyph inside
     * painted a hand while the padding answered with the arrow. So the sheet
     * clears the appearance AND paints a cursor-carrying `::after` overlay
     * across the whole button box — a pseudo element has no native appearance,
     * so its `cursor` is honoured in every engine and the hand covers the entire
     * face. The hand is also inherited by the `<i>`/`<svg>` glyph and declared
     * one level up on the wrappers.
     */
    public static function testTheHandIsDeclaredOnTheControlAndItsRunner(): void {
        $css = self::source('sheets/threeu.css');
        T::ok(preg_match('/button\.thu-btn:not\(\[disabled\]\), button\.thu-btn:not\(\[disabled\]\) \*/', $css) === 1,
            'the toolbar button declares the hand and inherits it into its glyph');
        T::ok(preg_match('/button\.thu-iconbtn:not\(\[disabled\]\) \*/', $css) === 1,
            'so does the row icon control');
        T::ok(preg_match('/button\.thu-cl-btn:not\(\[disabled\]\) \*/', $css) === 1,
            'and the changelog control');
        T::ok(preg_match('/\.thu-act-links,\s*\n\.thu-act-main,\s*\n\.thu-bar-actions/', $css) === 1,
            'the runner that holds a row\'s controls declares the hand as well');
        T::ok(preg_match('/\.thu-act-links \*|thu-actions \.thu-iconbtn \*/', $css) === 1,
            'with every descendant inheriting it');
        T::ok(preg_match('/cursor:\s*pointer\s*!important/', $css) === 1,
            'declared !important, so no framework rule can take it away unseen');
        T::ok(preg_match('/\[disabled\][^{]*\{[^}]*cursor:\s*default/', $css) === 1,
            'a disabled control keeps the plain arrow');
        T::ok(preg_match('/button\.thu-(?:btn|iconbtn|cl-btn)::after[^{]*\{[^}]*cursor:\s*pointer/', $css) === 1,
            'a cursor-carrying ::after overlay paints the hand across the whole button box');
        T::ok(preg_match('/inset:\s*0/', $css) === 1,
            'and the overlay covers the entire padding box');
        T::ok(preg_match('/button\.thu-(?:btn|iconbtn|cl-btn)[^{]*\{[^}]*position:\s*relative/', $css) === 1,
            'the button is the overlay\'s containing block');
        T::ok(preg_match('/button\.thu-(?:btn|iconbtn|cl-btn)[^{]*\{[^}]*-webkit-appearance:\s*none/', $css) === 1,
            'and the buttons clear their platform appearance');
        T::ok(preg_match('/appearance:\s*none/', $css) === 1,
            'the unprefixed appearance reset is present too');
        T::ok(strpos($css, 'button.thu-iconbtn i::before') !== false
            && strpos($css, 'pointer-events: none') !== false,
            'the icon glyph is transparent to the pointer, so the hand is the button alone');
    }

    /** A row's action strip is one hand from end to end: the gap before the update control and a disabled control included. */
    public static function testTheActionStripNeverDropsToTheArrow(): void {
        $css = (string)file_get_contents(dirname(__DIR__) . '/source/sheets/threeu.css');
        T::ok(preg_match('/\.thu-actions button::after\s*\{[^}]*cursor:\s*pointer\s*!important/', $css) === 1,
            'every row control\'s overlay carries the hand, disabled or not');
        T::ok(preg_match('/\.thu-actions \.thu-updbtn\[disabled\][^{]*\{[^}]*cursor:\s*pointer/', $css) === 1,
            'a disabled update control keeps the hand too');
        T::ok(!str_contains($css, '.thu-act-main .thu-updbtn[disabled]'),
            'no rule gives a row control the arrow back');
        T::ok(preg_match('/\.thu-updateall\[aria-busy="true"\]\s*\{[^}]*opacity:\s*1/', $css) === 1
            || preg_match('/thu-updateall\[aria-busy="true"\]\s*\{\s*opacity:\s*1/', $css) === 1,
            'a busy Update selected stays opaque: it floats over the rows');
    }
}
