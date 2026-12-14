<?php
/**
 * DonationButtonTest — the "Buy me a coffee" stub.
 *
 * The landing page ships the pair in ThreeU.page; the settings page carries
 * none. Both sources are read here so the placement stays that way.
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
        T::ok(str_contains($tag, 'aria-label="Buy me a coffee"'),
            "$where: the icon-only stub keeps an accessible name");
        T::ok((bool)preg_match('/>\s*<i class="fa fa-coffee" aria-hidden="true"><\/i>\s*<\/a>/', $tag),
            "$where: the stub shows only the coffee glyph, no visible label");
    }

    public static function testLandingCarriesExactlyOneDonationButton(): void {
        $html = self::source('pages/ThreeU.page');
        T::eq(1, preg_match_all('/data-tu-coffee="stub"/', $html),
            'the landing page carries exactly one buy-me-a-coffee stub');
        $tags = [];
        preg_match_all('/<a[^>]*thu-coffee[^>]*>.*?<\/a>/s', $html, $tags);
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

    /** The pair floats at the bottom center of the viewport. */
    public static function testTheDonationPairIsPinnedToTheBottomCenter(): void {
        $css = self::source('sheets/threeu.css');
        preg_match('/^\.threeu-donate\s*\{([^}]*)\}/m', $css, $m);
        $rule = $m[1] ?? '';
        T::ok(preg_match('/position:\s*fixed/', $rule) === 1,
            'the donation row leaves the flow and pins itself to the viewport');
        T::ok(preg_match('/left:\s*50%/', $rule) === 1 && str_contains($rule, 'translateX(-50%)'),
            'the donation row is centered horizontally');
        T::ok(preg_match('/bottom:\s*\d+px/', $rule) === 1 && !preg_match('/\bright:\s*\d/', $rule),
            'the donation row sits at the bottom, above the webGUI footer');
        T::ok(preg_match('/z-index:\s*900/', $rule) === 1,
            'the donation row stays under the webGUI tray, scroll buttons, and floating action bars');
    }

    /** Much smaller than the page buttons, and faint until the pointer or focus arrives. */
    public static function testTheDonationPairIsCompactAndFaint(): void {
        $css = self::source('sheets/threeu.css');
        preg_match('/^\.threeu-donate\s*\{([^}]*)\}/m', $css, $m);
        $row = $m[1] ?? '';
        T::ok(preg_match('/opacity:\s*0\.\d+/', $row) === 1,
            'the donation row rests below full opacity');
        T::ok(str_contains($css, '.threeu-donate:hover') && str_contains($css, '.threeu-donate:focus-within'),
            'hover and keyboard focus bring the pair to full opacity');
        preg_match('/^\.threeu-donate \.thu-btn\s*\{([^}]*)\}/m', $css, $m);
        $btn = $m[1] ?? '';
        $small = preg_match('/width:\s*(\d+)px/', $btn, $w) === 1
            && preg_match('/height:\s*(\d+)px/', $btn, $h) === 1
            && (int)$w[1] <= 34 && (int)$h[1] <= 34;
        T::ok($small, 'each donation stub is at most 34px square');
        T::ok(str_contains($btn, 'padding: 0') && str_contains($btn, 'gap: 0'),
            'the compact stub holds nothing but its glyph');
    }

    /** The settings page carries no donation stubs at all. */
    public static function testTheSettingsPageCarriesNoDonationStubs(): void {
        $html = self::source('pages/ThreeUSettings.page');
        T::ok(!str_contains($html, 'thu-coffee') && !str_contains($html, 'data-tu-coffee'),
            'the settings page carries no buy-me-a-coffee stub');
        T::ok(!str_contains($html, 'thu-bitcoin') && !str_contains($html, 'data-tu-bitcoin'),
            'the settings page carries no bitcoin stub');
        T::ok(!str_contains($html, 'threeu-donate'),
            'the settings page carries no donation row');
    }

    /** The bottom-center floating placement belongs to the landing page alone. */
    public static function testOnlyTheLandingRowFloats(): void {
        $landing = self::source('pages/ThreeU.page');
        T::ok(str_contains($landing, 'class="threeu-donate"'),
            'the landing pair uses the donation row');
    }

    /** The bitcoin stub sits on the landing page only, beside the coffee stub. */
    public static function testLandingCarriesOneBitcoinStub(): void {
        $html = self::source('pages/ThreeU.page');
        T::eq(1, preg_match_all('/data-tu-bitcoin="stub"/', $html),
            'the landing page carries exactly one bitcoin stub');
        preg_match('/<a[^>]*thu-bitcoin[^>]*>.*?<\/a>/s', $html, $m);
        $tag = $m[0] ?? '';
        T::ok(str_contains($tag, 'class="thu-btn thu-bitcoin"'),
            'the bitcoin stub uses the shared button treatment');
        T::ok(str_contains($tag, 'href="https://mempool.space/address/bc1'),
            'the bitcoin stub points at the project\'s address');
        T::ok(str_contains($tag, 'target="_blank"') && str_contains($tag, 'rel="noopener noreferrer"'),
            'the bitcoin stub opens in a new tab without a referrer');
        T::ok(str_contains($tag, 'aria-label="Bitcoin"'),
            'the icon-only bitcoin stub keeps an accessible name');
        T::ok((bool)preg_match('/>\s*<i class="fa fa-btc" aria-hidden="true"><\/i>\s*<\/a>/', $tag),
            'the bitcoin stub shows only the glyph, no visible label');
    }
}
