<?php
/**
 * FilterBarTest — the table bar's filter dropdown. The dropdown is rendered by the browser, so its two
 * sources are checked statically here: the .page markup (the label wording, and
 * no count line of its own) and the stylesheet (the box must be exactly as wide
 * as its own entries, and carry a visible dropdown indicator — see the
 * .thu-view comments for the webGUI rule that makes both necessary).
 */
final class FilterBarTest {
    private static function source(string $rel): string {
        return (string)file_get_contents(dirname(__DIR__) . '/source/' . $rel);
    }

    public static function testBothTabBarsOfferAFilterDropdown(): void {
        foreach (['ThreeUPlugins.page', 'ThreeUContainers.page'] as $name) {
            $html = self::source('pages/' . $name);
            /* The word "Filter" beside the dropdown said
               nothing the control did not — only the dropdown is shown. */
            T::ok(!str_contains($html, '<span class="threeu-sub">Filter</span>'),
                "$name: no redundant Filter label beside the dropdown");
            T::ok(str_contains($html, 'title="Which rows to list:'),
                "$name: the dropdown keeps its hover explanation");
            T::ok(!str_contains($html, 'thu-counts'),
                "$name: no separate count text beside the dropdown — the counts live in the options");
            T::ok(str_contains($html, '<label class="thu-view-wrap"'),
                "$name: the picker is the same labelled control as before");
            T::ok(str_contains($html, '<span class="threeu-sub thu-updated">Last updated at'),
                "$name: the bar dates the rows it lists");
            foreach (['updates', 'errors', 'ignored', 'all'] as $value) {
                T::ok(str_contains($html, '<option value="' . $value . '">'),
                    "$name: offers the $value filter");
            }
            /* Warnings are not a filter group. A row keeps its
               warning on its chip, so the picker must not offer a fifth
               entry; the runtime prunes any option outside VIEWS, and this
               pin keeps the markup from carrying one at all. */
            T::ok(!str_contains($html, '<option value="warnings">'),
                "$name: the retired Warnings filter is absent from the markup");
            /* The default filter's wording lives here in the markup —
               threeu.js only appends the count, and it keys every behavior off
               the value. The two alert filters are named by their
               plural nouns (Outdated -> Updates, Error -> Errors). */
            T::ok(str_contains($html, '<option value="updates">Updates</option>'),
                "$name: the default filter reads Updates");
            foreach (['errors' => 'Errors', 'ignored' => 'Ignored', 'all' => 'All'] as $value => $label) {
                T::ok(str_contains($html, '<option value="' . $value . '">' . $label . '</option>'),
                    "$name: the $value filter keeps its own wording");
            }
        }
    }

    public static function testThePickerIsAsWideAsItsOwnEntries(): void {
        $block = self::pickerBlock();
        if ($block === null) { return; }
        T::ok(str_contains($block, 'width: fit-content'),
            'the picker is sized to its own entries: fit-content follows the text in '
            . 'either box model, while width: auto resolves to the container width for a block-level box');
        T::ok(!preg_match('/[{;]\s*width\s*:\s*(?:auto|100%)/', $block),
            'the picker states no width that lets it fill its container');
        T::ok(str_contains($block, 'min-width: 0'),
            'the picker is not held open by an inherited min-width (the webGUI rule states width: 100%)');
        T::ok(str_contains($block, 'max-width: 100%'),
            'the picker caps at the bar width only — a cap can shrink it, never widen it');
        T::ok(str_contains($block, 'padding: 3px 17px 3px 7px'),
            'the padding is the entries plus room for the indicator, nothing more');
    }

    public static function testThePickerDrawsItsOwnIndicator(): void {
        $block = self::pickerBlock();
        if ($block === null) { return; }
        T::ok(str_contains($block, 'appearance: none'),
            'the picker controls its own appearance (the webGUI strips the native widget)');
        T::ok(str_contains($block, 'background-image:'),
            'the picker draws a dropdown indicator of its own');
        T::ok(!preg_match('/[{;]\s*background\s*:/', $block),
            'no background shorthand — it would wipe the indicator');
    }

    /** The .thu-view rule body, or null (already reported) when it is missing. */
    private static function pickerBlock(): ?string {
        $css = self::source('sheets/threeu.css');
        if (!preg_match('/^\.thu-view\s*\{([^}]*)\}/m', $css, $m)) {
            T::ok(false, 'the .thu-view rule is missing from threeu.css');
            return null;
        }
        return $m[1];
    }
}
