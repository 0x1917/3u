<?php
/**
 * StatusPillTest - the status column's pills.
 *
 * The pill set is a small vocabulary, and a user reads it at a glance, so two
 * things are pinned here that no single rendered scenario can:
 *
 *   1. one colour per status family, with no colour shared between two
 *      different meanings. The old sheet painted "too new" and "can't check"
 *      the same amber and "up to date", "ignored" and "not offered" the same
 *      grey, so a reader could not tell those rows apart without hovering.
 *      The colours are resolved through their tokens, so a rename or a
 *      re-theme cannot quietly collapse two families onto one hue.
 *   2. every pill the renderer can emit exists in the stylesheet, and every
 *      hover sentence says what the pill means for the reader, in plain words.
 *      A colour the module invents at the call site would render as an
 *      unstyled pill; a tooltip naming "digest" or "the plane" leaves the
 *      reader where they started.
 *
 * The rendered shapes themselves (labels, plugin/container parity, the red
 * entry name) are asserted against the real module in
 * tests/js/threeu-render-test.js.
 */
final class StatusPillTest {
    /** One colour per status family, in the order the stylesheet lists them. */
    private const FAMILIES = ['update', 'held', 'pending', 'unknown', 'pinned', 'error', 'ok', 'ignored', 'warning', 'major'];

    private static function source(string $rel): string {
        return (string)file_get_contents(dirname(__DIR__) . '/source/' . $rel);
    }

    /** The colour tokens of the .threeu block, resolved to #rrggbb. */
    private static function tokens(string $css): array {
        preg_match_all('/--tu-([a-z0-9-]+)\s*:\s*([^;]+);/', $css, $m, PREG_SET_ORDER);
        $out = [];
        foreach ($m as $t) {
            $value = trim($t[2]);
            if (preg_match('/^#[0-9a-fA-F]{3,8}$/', $value)) {
                $out[$t[1]] = strtolower($value);
            } elseif (preg_match('/var\(--[^,]+,\s*(#[0-9a-fA-F]{3,8})\)/', $value, $fb)) {
                $out[$t[1]] = strtolower($fb[1]);
            }
        }
        return $out;
    }

    /** Resolve a declaration's colour (a token, or a literal) to #rrggbb. */
    private static function colourOf(string $decl, array $tokens): ?string {
        if (preg_match('/var\(--tu-([a-z0-9-]+)\)/', $decl, $v)) {
            return $tokens[$v[1]] ?? null;
        }
        if (preg_match('/#[0-9a-fA-F]{3,8}/', $decl, $lit)) {
            return strtolower($lit[0]);
        }
        return null;
    }

    /** Every `.thu-chip-<family>` rule, as family => colour. */
    private static function chipColours(string $css): array {
        $tokens = self::tokens($css);
        preg_match_all('/\.thu-chip-([a-z-]+)\s*\{([^}]*)\}/', $css, $m, PREG_SET_ORDER);
        $out = [];
        foreach ($m as $rule) {
            if (preg_match('/(?:^|[;{\s])color\s*:\s*([^;]+);/', $rule[2], $c)) {
                $out[$rule[1]] = self::colourOf(trim($c[1]), $tokens);
            }
        }
        return $out;
    }

    /** Every pill class the renderer can emit: chip('<class>' and PILL cls values. */
    private static function emittedFamilies(string $js): array {
        preg_match_all("/chip[(][ ]*'([a-z-]+)'/", $js, $direct);
        preg_match_all("/cls:[ ]*'([a-z-]+)'/", $js, $table);
        $all = array_values(array_unique(array_merge($direct[1], $table[1])));
        sort($all);
        return $all;
    }

    /**
     * One colour per STATUS family, and no colour used twice among them. Two
     * status pills of different meanings that resolve to the same hex are the
     * regression this pins.
     */
    public static function testEveryStatusFamilyHasItsOwnColour(): void {
        $css = self::source('sheets/threeu.css');
        $colours = self::chipColours($css);
        foreach (self::FAMILIES as $family) {
            T::ok(isset($colours[$family]), "the stylesheet defines .thu-chip-{$family}");
            T::ok(($colours[$family] ?? null) !== null,
                ".thu-chip-{$family} resolves to a real colour (not an unknown token)");
        }
        T::eq(self::FAMILIES, array_keys($colours),
            'the chip rules are exactly the documented families, in one block');

        $used = array_intersect_key($colours, array_flip(self::FAMILIES));
        T::eq(count($used), count(array_unique(array_values($used))),
            'no two status families share a colour (got ' . implode(', ', array_map(
                fn ($f, $c) => "$f=$c", array_keys($used), array_values($used)
            )) . ')');
    }

    /** The pending pill wears the orange token. */
    public static function testThePendingPillIsOrange(): void {
        $css = self::source('sheets/threeu.css');
        $tokens = self::tokens($css);
        T::ok(preg_match('/\.thu-chip-pending\s*\{([^}]*)\}/', $css, $m) === 1,
            'the stylesheet defines the pending pill');
        $colour = isset($m[1]) ? self::colourOf($m[1], $tokens) : null;
        T::ok($colour !== null, 'the pending pill resolves to a real colour');
        T::eq($tokens['orange'] ?? null, $colour, 'the pending pill wears the orange token');
        T::ok(($tokens['orange'] ?? null) !== ($tokens['amber'] ?? null),
            'orange is a token of its own, not the amber the not-offered pill wears (got '
            . ($tokens['orange'] ?? 'none') . ' vs ' . ($tokens['amber'] ?? 'none') . ')');
    }

    /** The renderer may only emit classes the stylesheet paints. */
    public static function testTheRendererOnlyEmitsStyledPills(): void {
        $css = self::source('sheets/threeu.css');
        $js = threeu_js();
        $emitted = self::emittedFamilies($js);
        T::ok(count($emitted) >= 6, 'the renderer emits a status vocabulary (' . implode(', ', $emitted) . ')');
        foreach ($emitted as $family) {
            T::ok(array_key_exists($family, self::chipColours($css)),
                "the .thu-chip-{$family} rule the renderer emits exists");
        }
        $unknown = array_diff($emitted, self::FAMILIES);
        T::eq([], array_values($unknown), 'every emitted class is one of the documented families');
    }

    /** A row with an update on offer paints its entry name red. */
    public static function testAnUpdateAvailableNameIsRed(): void {
        $css = self::source('sheets/threeu.css');
        $tokens = self::tokens($css);
        T::ok(preg_match('/\.thu-name\s+\.thu-label\.thu-update-name\s*\{([^}]*)\}/', $css, $m) === 1,
            'the stylesheet styles the update-available entry name');
        $colour = isset($m[1]) ? self::colourOf($m[1], $tokens) : null;
        T::eq($tokens['red'] ?? null, $colour,
            'the update-available name takes the red token, the same one the error pill uses');
        T::ok(str_contains(threeu_js(), "row.available ? ' thu-update-name' : ''"),
            'the renderer adds the class exactly when the row has an update on offer');
    }

    /**
     * Every error state wears the SAME pill. One word, one colour,
     * and the hover is the only part that differs — a reader scanning the
     * column sees that the row is in an error state and hovers for the reason.
     * A per-reason label at the call site is the regression this pins.
     */
    public static function testEveryErrorStateWearsTheOneErrorPill(): void {
        $js = threeu_js();
        T::ok(preg_match("/error:\\s*\\{\\s*cls:\\s*'error',\\s*label:\\s*'error',/", $js) === 1,
            'the pill table defines one error pill, labelled "error"');

        preg_match('/var ERROR_REASON = \{(.*?)\n  \};/s', $js, $m);
        $reasons = $m[1] ?? '';
        foreach (["'no-upstream':", "'plg-parse':", "'docker':", "'digest-unknown':"] as $code) {
            T::ok(str_contains($reasons, $code), "the {$code} failure keeps its own hover sentence");
        }
        T::ok(!str_contains($reasons, 'label:'),
            'no error reason prints a label of its own: the pill always reads "error"');
        T::ok(str_contains($reasons, 'The plugin download address did not answer'),
            'a reason still explains itself in its hover');

        T::ok(str_contains($js, 'function errorPill('),
            'one helper builds every error pill');
        T::eq(0, preg_match_all("/chip\\(\\s*'error'/", $js),
            'no call site builds an error pill with a label of its own');
    }
}
