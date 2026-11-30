<?php
/**
 * DonationButtonTest — the "Buy me a coffee" stub.
 *
 * One anchor, two sources: the landing page ships it as static markup in
 * ThreeU.page (that page is a thin shell) and the settings panel builds it in
 * threeu-settings.js. Both are read here so the two keep the same treatment,
 * the landing page carries exactly one, and the settings panel keeps a single
 * placement instead of two. What the settings panel renders is pinned by
 * tests/js/settings-test.js.
 */
final class DonationButtonTest {
    private static function source(string $rel): string {
        return (string)file_get_contents(dirname(__DIR__) . '/source/' . $rel);
    }

    /** The single treatment both sources must carry. */
    private static function assertSharedTreatment(string $tag, string $where): void {
        T::ok(str_contains($tag, 'class="thu-btn thu-coffee"'),
            "$where: the stub uses the shared button treatment");
        T::ok(str_contains($tag, 'href="https://www.buymeacoffee.com/0x1917"'),
            "$where: the button points at the project's Buy Me a Coffee page");
        T::ok(str_contains($tag, 'target="_blank"') && str_contains($tag, 'rel="noopener noreferrer"'),
            "$where: the stub opens in a new tab without a referrer");
        T::ok(str_contains($tag, '><i class="fa fa-coffee"></i> Buy me a coffee</a>'),
            "$where: the stub carries the shared glyph and label");
    }

    public static function testLandingCarriesExactlyOneDonationButton(): void {
        $html = self::source('pages/ThreeU.page');
        T::eq(1, preg_match_all('/data-tu-coffee="stub"/', $html),
            'the landing page carries exactly one buy-me-a-coffee stub');
        $tags = [];
        preg_match_all('/<a[^>]*thu-coffee[^>]*>[^<]*<i class="fa fa-coffee"><\/i>[^<]*<\/a>/', $html, $tags);
        T::eq(1, count($tags[0]), 'the landing stub is one complete anchor');
        self::assertSharedTreatment($tags[0][0] ?? '', 'landing page');
    }

    public static function testTheLandingButtonSitsAtTheFootOfThePage(): void {
        $html = self::source('pages/ThreeU.page');
        $coffee = strpos($html, 'data-tu-coffee');
        $donate = strpos($html, 'class="threeu-donate"');
        $stats = strpos($html, '<div class="threeu-stats">');
        $console = strpos($html, 'threeu-console-body');
        T::ok($donate !== false && $coffee !== false && $coffee > $donate,
            'the landing stub sits inside the donation row');
        T::ok($stats !== false && $coffee > $stats,
            'the landing stub comes after the stat tiles');
        T::ok($console !== false && $coffee > $console,
            'the landing stub is the last thing on the page, under the console card');
    }

    /** A full-width row at the foot, centered, in normal flow. */
    public static function testTheLandingDonationRowCentersTheStub(): void {
        $css = self::source('sheets/threeu.css');
        preg_match('/^\.threeu-donate\s*\{([^}]*)\}/m', $css, $m);
        $rule = $m[1] ?? '';
        T::ok(str_contains($rule, 'display: flex') && str_contains($rule, 'justify-content: center'),
            'the donation row centers the stub horizontally');
        T::ok(!str_contains($rule, 'position:'),
            'the donation row stays in normal flow, so it cannot cover the console card above it');
    }

    public static function testTheSettingsPanelKeepsOnePlacement(): void {
        $js = self::source('javascript/threeu-settings.js');
        T::eq(1, preg_match_all('/(?<!function )coffeeButton\(/', $js),
            'the settings panel renders the stub from one call site');
        /* The stub sits ALONE in the donation row above the save bar, and on
           this page the row is left-aligned (`--left`): the form it closes is
           left-aligned, so a centered control read as an orphan. */
        T::ok(str_contains($js, "'<div class=\"threeu-donate threeu-donate--left\">' + coffeeButton() + '</div>'"),
            'the settings stub sits in its own left-aligned donation row');
        $donateAt = strpos($js, "'<div class=\"threeu-donate threeu-donate--left\">' + coffeeButton()");
        $saveBarAt = strpos($js, 'id="threeu-savebar"');
        T::ok($donateAt !== false && $saveBarAt !== false && $donateAt < $saveBarAt,
            'the donation row comes first, and the save bar closes the panel');
    }

    /** The left alignment is a modifier on the shared row, not a second rule set. */
    public static function testTheSettingsRowAlignsLeft(): void {
        $css = self::source('sheets/threeu.css');
        preg_match('/^\.threeu-donate--left\s*\{([^}]*)\}/m', $css, $m);
        T::ok(str_contains((string)($m[1] ?? ''), 'justify-content: flex-start'),
            'the --left modifier aligns the stub with the form edge');
        preg_match('/^\.threeu-donate\s*\{([^}]*)\}/m', $css, $base);
        T::ok(str_contains((string)($base[1] ?? ''), 'justify-content: center'),
            'the base row stays centered for the landing page');
    }
}
