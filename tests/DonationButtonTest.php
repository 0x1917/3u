<?php
/**
 * DonationButtonTest — the "Buy me a coffee" stub.
 *
 * One anchor, two static sources: the landing page ships it in ThreeU.page and
 * the settings page ships it in the ThreeUSettings.page header. Both are read
 * here so the two keep the same treatment and each carries exactly one.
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

    /** The settings stub is static in the page header, on the brand/title row. */
    public static function testTheSettingsPanelKeepsOnePlacement(): void {
        $html = self::source('pages/ThreeUSettings.page');
        T::eq(1, preg_match_all('/data-tu-coffee="stub"/', $html),
            'the settings page carries exactly one buy-me-a-coffee stub');
        preg_match('/<a[^>]*thu-coffee[^>]*>.*?<\/a>/s', $html, $m);
        self::assertSharedTreatment($m[0] ?? '', 'settings page');
        // it sits on the header row, after the brand/title
        $brand = strpos($html, 'threeu-brand');
        $coffee = strpos($html, 'data-tu-coffee');
        T::ok($brand !== false && $coffee !== false && $coffee > $brand,
            'the settings stub sits on the header row, after the brand');
    }

    /** The header row spreads the brand (left) and the stub (right) across one line. */
    public static function testTheSettingsHeaderSpreadsTheRow(): void {
        $css = self::source('sheets/threeu.css');
        preg_match('/^\.threeu-settings-head\s*\{([^}]*)\}/m', $css, $m);
        $rule = (string)($m[1] ?? '');
        T::ok(str_contains($rule, 'display: flex') && str_contains($rule, 'justify-content: space-between'),
            'the settings header puts the brand and the stub on one row, spread apart');
    }

    /** The bitcoin stub: one per page, the same treatment as the coffee stub. */
    public static function testBothPagesCarryOneBitcoinStub(): void {
        foreach (['pages/ThreeU.page', 'pages/ThreeUSettings.page'] as $page) {
            $html = self::source($page);
            T::eq(1, preg_match_all('/data-tu-bitcoin="stub"/', $html),
                "$page: carries exactly one bitcoin stub");
            preg_match('/<a[^>]*thu-bitcoin[^>]*>.*?<\/a>/s', $html, $m);
            $tag = $m[0] ?? '';
            T::ok(str_contains($tag, 'class="thu-btn thu-bitcoin"'),
                "$page: the bitcoin stub uses the shared button treatment");
            T::ok(str_contains($tag, 'href="https://mempool.space/address/bc1'),
                "$page: the bitcoin stub points at the project's address");
            T::ok(str_contains($tag, 'target="_blank"') && str_contains($tag, 'rel="noopener noreferrer"'),
                "$page: the bitcoin stub opens in a new tab without a referrer");
            T::ok(str_contains($tag, '><i class="fa fa-btc"></i> Donate Bitcoin</a>'),
                "$page: the bitcoin stub carries the shared glyph and label");
        }
    }
}
