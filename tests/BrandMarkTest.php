<?php
/**
 * BrandMarkTest: the mark is set on a 30-degree diagonal and is the one logo
 * across the plugin.
 *
 * Two things are pinned here that the asset lint cannot see:
 *
 *   1. the mark master carries the tilt: a pure rotation, 30 degrees
 *      counter-clockwise about the canvas centre. If the master were re-tilted
 *      or re-drawn upright the change would pass silently, because the
 *      rasters are exports and the lint only looks at their size and colour.
 *   2. the settings tab opens on the same brand lockup as the landing panel:
 *      the landing page's own `threeu-brand` / `thu-logo` treatment, above the
 *      container the form module repaints.
 *
 * The transform is read as a matrix rather than as a string so a master that
 * reaches the same rotation through a different (equivalent) transform list
 * still passes; only the geometry is the contract.
 */
final class BrandMarkTest {
    /** The mark master. */
    private const MASTER = '3u-icon.svg';

    /** The tilt: 30 degrees counter-clockwise, so -30 in SVG's y-down space. */
    private const ANGLE = -30.0;

    private static function brandDir(): string {
        return dirname(__DIR__) . '/assets/icons';
    }

    private static function pageBody(string $name): string {
        $raw = (string)file_get_contents(dirname(__DIR__) . '/source/pages/' . $name . '.page');
        $parts = explode("\n---\n", $raw, 2);
        return $parts[1] ?? '';
    }

    // The masters
    /** The affine matrix of one SVG transform attribute: [[a c e], [b d f]]. */
    private static function matrix(string $attr): array {
        $m = [1.0, 0.0, 0.0, 1.0, 0.0, 0.0]; // a b c d e f, identity
        preg_match_all('/(matrix|translate|scale|rotate)\s*\(([^)]*)\)/', $attr, $all, PREG_SET_ORDER);
        foreach ($all as $fn) {
            $n = array_map('floatval', preg_split('/[\s,]+/', trim($fn[2])));
            switch ($fn[1]) {
                case 'matrix':    $f = $n; break;
                case 'translate': $f = [1.0, 0.0, 0.0, 1.0, $n[0], $n[1] ?? 0.0]; break;
                case 'scale':     $f = [$n[0], 0.0, 0.0, $n[1] ?? $n[0], 0.0, 0.0]; break;
                default:          // rotate(angle [cx cy])
                    $t = deg2rad($n[0]);
                    $cx = $n[1] ?? 0.0;
                    $cy = $n[2] ?? 0.0;
                    $f = [cos($t), sin($t), -sin($t), cos($t), 0.0, 0.0];
                    if ($cx !== 0.0 || $cy !== 0.0) {
                        // T(cx,cy) . R . T(-cx,-cy)
                        $f = self::mul([1.0, 0.0, 0.0, 1.0, $cx, $cy],
                            self::mul($f, [1.0, 0.0, 0.0, 1.0, -$cx, -$cy]));
                    }
                    break;
            }
            $m = self::mul($m, $f); // the list applies left to right
        }
        return $m;
    }

    /** m1 . m2, with m2 applied to the point first. */
    private static function mul(array $m1, array $m2): array {
        [$a1, $b1, $c1, $d1, $e1, $f1] = $m1;
        [$a2, $b2, $c2, $d2, $e2, $f2] = $m2;
        return [
            $a1 * $a2 + $c1 * $b2,          // a
            $b1 * $a2 + $d1 * $b2,          // b
            $a1 * $c2 + $c1 * $d2,          // c
            $b1 * $c2 + $d1 * $d2,          // d
            $a1 * $e2 + $c1 * $f2 + $e1,    // e
            $b1 * $e2 + $d1 * $f2 + $f1,    // f
        ];
    }

    /** The transform that carries the master's <image> (the painted artwork). */
    private static function tiltOf(string $file): array {
        $svg = (string)file_get_contents(self::brandDir() . '/' . $file);
        // the image element, and every <g> opened before it
        $pos = strpos($svg, '<image');
        if ($pos === false) {
            return [];
        }
        preg_match_all('/<g\s+transform="([^"]*)"/', substr($svg, 0, $pos), $groups);
        $m = [1.0, 0.0, 0.0, 1.0, 0.0, 0.0];
        foreach ($groups[1] as $attr) {
            $m = self::mul($m, self::matrix($attr));
        }
        return $m;
    }

    public static function testTheMarkMasterIsTiltedOnTheDiagonal(): void {
        $file = self::MASTER;
        $m = self::tiltOf($file);
        T::ok($m !== [], "{$file}: the painted artwork sits in a <g transform> group");
        if ($m === []) {
            return;
        }
        [$a, $b, $c, $d] = $m;
        $sx = hypot($a, $b);
        $sy = hypot($c, $d);
        T::ok(abs($sx - $sy) < 1e-6 && abs($a * $c + $b * $d) < 1e-6,
            "{$file}: the transform is a rotation (no stretch, no shear)");
        $angle = rad2deg(atan2($b, $a));
        T::ok(abs($angle - self::ANGLE) < 0.01,
            "{$file}: the mark is tilted 30 degrees counter-clockwise (got {$angle})");
    }

    // The settings tab
    public static function testTheSettingsPageCarriesTheSameBrandLockup(): void {
        $landing = self::pageBody('ThreeU');
        $settings = self::pageBody('ThreeUSettings');

        T::ok(str_contains($landing, '<div class="threeu-brand">'),
            'the landing page has the brand lockup');
        T::ok(str_contains($settings, '<div class="threeu-brand">'),
            'the settings tab opens on the same brand lockup');
        T::ok(str_contains($settings, 'class="thu-logo"'),
            'and renders the mark with the landing page\'s thu-logo class');
        T::eq(self::logoSrc($landing), self::logoSrc($settings),
            'both pages render the logo element of the same payload icon');
        T::eq("<?php echo autov('/plugins/3u/3u.png'); ?>", self::logoSrc($settings),
            'the logo is the shipped payload icon, through autov() for cache-busting');
        T::ok(str_contains($settings, '<div class="threeu-title">'),
            'the lockup carries a title, like the landing panel\'s');
    }

    /** The src of the first `thu-logo` image in a page body. */
    private static function logoSrc(string $body): string {
        return preg_match('/class="thu-logo"\s+src="([^"]*)"/', $body, $m) ? $m[1] : '';
    }

    /** The form module repaints `#threeu-settings` from innerHTML, so a lockup
     *  inside that container would be wiped on the first paint. */
    public static function testTheLockupStaysOutOfTheRepaintedForm(): void {
        $settings = self::pageBody('ThreeUSettings');
        $logo = strpos($settings, 'class="thu-logo"');
        $form = strpos($settings, 'id="threeu-settings"');
        T::ok($logo !== false && $form !== false, 'the settings page has both the lockup and the form');
        T::ok($logo < $form, 'the lockup is above the container the form is built into');
        T::ok(!preg_match('/<div class="threeu threeu-settings" id="threeu-settings">.*thu-logo/s', $settings),
            'and not inside it');
    }

    /** The lockup is placed by the stylesheet, not by inline styles. */
    public static function testTheLockupsSpacingComesFromTheStylesheet(): void {
        $css = (string)file_get_contents(dirname(__DIR__) . '/source/sheets/threeu.css');
        T::ok(preg_match('/^\.threeu-settings-head\s*\{[^}]*margin:/m', $css) === 1,
            'the settings head takes its spacing from threeu.css');
        T::ok(str_contains($css, '.threeu-brand .thu-logo {'),
            'and the mark keeps the one .thu-logo size rule (no second style)');
    }
}
