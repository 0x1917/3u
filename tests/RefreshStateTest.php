<?php
/**
 * RefreshStateTest — a refresh/check run is visible for as long
 * as it runs, and the landing panel never prints the previous check's timestamp
 * as if it were the current one. The stamp sits underneath the refresh control,
 * every refresh control is greyed while a run is in flight, a finished run
 * dates the list at once, and a sub-day age reads in hours.
 *
 * The behaviour (idle -> running -> done/failed, the exact wording of every
 * state, the busy control, the stale-stamp rule, an update run's own state) is
 * exercised against the real module in tests/js/refresh-state-test.js under
 * node. This class pins the shipped files the behaviour depends on: the page
 * markup the module writes into (the status line is an announced live region,
 * the stamp sits by the refresh control, and the control's idle label is the
 * one threeu.js restores) and the stylesheet rule that greys a running control.
 */
final class RefreshStateTest {
    private static function source(string $rel): string {
        return (string)file_get_contents(dirname(__DIR__) . '/source/' . $rel);
    }

    /** The whole node harness, reported as one assertion (node-gated). */
    public static function testTheRunStateTransitionsInTheModule(): void {
        $node = trim((string)shell_exec('command -v node 2>/dev/null'));
        if ($node === '') {
            echo "  SKIP tests/js/refresh-state-test.js (node unavailable)\n";
            return;
        }
        $out = [];
        $code = 0;
        exec(escapeshellarg($node) . ' ' . escapeshellarg(__DIR__ . '/js/refresh-state-test.js') . ' 2>&1', $out, $code);
        $text = trim(implode("\n", $out));
        if ($code !== 0) {
            fwrite(STDERR, $text . "\n");
        }
        T::ok($code === 0 && str_contains($text, '0 failed'),
            'threeu.js run state: idle -> running -> done/failed, the busy control, and the no-stale-stamp rule: ' . $text);
    }

    /** The landing line reports the run, so it has to be announced as one. */
    public static function testTheLandingStatusLineIsALiveRegion(): void {
        $html = self::source('pages/ThreeU.page');
        T::ok(str_contains($html, 'class="threeu-sub thu-lastcheck" role="status" aria-live="polite"'),
            'the landing status line is a polite live region, so a state change reaches a screen reader');
        T::ok(str_contains($html, 'class="thu-btn thu-btn-primary thu-check-now"'),
            'the check control keeps its own class, which is what threeu.js drives');
    }

    /** The module's idle label must be the label the page ships. */
    public static function testTheCheckControlLabelMatchesTheMarkup(): void {
        $html = self::source('pages/ThreeU.page');
        $js = threeu_js();
        T::ok(str_contains($html, '<i class="fa fa-refresh"></i> Check now'),
            'the page ships the check control with its idle label');
        T::ok(str_contains($js, "var CHECK_LABEL = '<i class=\"fa fa-refresh\"></i> Check now';"),
            'threeu.js restores exactly that markup when a run ends');
        T::ok(str_contains($js, "var CHECK_LABEL_BUSY = '<i class=\"fa fa-refresh thu-spin\"></i> Checking\\u2026';"),
            'and prints a spinning "Checking…" label while the run is in flight');
    }

    /**
     * A running refresh control is greyed out with a spinning
     * glyph — the waiting state, not a green "working" look — and it
     * keeps the progress cursor. The design is restored only when the run has
     * finished (the JS derives the state from the run, never a timer).
     */
    public static function testTheBusyRefreshControlIsGreyedAndSpinning(): void {
        $css = self::source('sheets/threeu.css');
        $selectors = [
            'button.thu-btn.thu-check-now[aria-busy="true"]',
            'button.thu-btn.thu-refresh[aria-busy="true"]',
        ];
        foreach ($selectors as $sel) {
            $at = strpos($css, $sel);
            T::ok($at !== false, "the stylesheet carries a rule for $sel");
            $body = $at === false ? '' : substr($css, $at, strpos($css, '}', $at) - $at);
            T::ok(preg_match('/opacity:\s*0?\.\d+/', $body) === 1,
                "$sel is greyed out (a reduced opacity, not a full-strength green)");
            T::ok(preg_match('/filter:\s*grayscale\(1\)/', $body) === 1,
                "$sel drops its colour while it works (grayscale)");
            T::ok(preg_match('/cursor:\s*progress/', $body) === 1,
                "$sel shows the progress cursor for the whole run");
        }
        T::ok(str_contains($css, 'button.thu-btn.thu-refresh[aria-busy="true"] i.fa'),
            'the glyph spin the busy state relies on is still declared (scoped to the refresh/check controls)');
    }

    /**
     * On the landing panel and the list tabs alike, the stamp
     * always sits UNDERNEATH the control(s) it describes, on a line of its own.
     * On the tabs the two action buttons stay ADJACENT — the stamp is
     * no longer pulled into a per-control column beside Refresh, which is what
     * used to break the button pair apart.
     */
    public static function testTheStampSitsUnderItsRefreshControlOnEveryPage(): void {
        $landing = self::source('pages/ThreeU.page');
        $head = self::blockAfter($landing, 'id="threeu-head-controls"');
        $cluster = self::blockAfter($head, 'class="thu-refresh-control"');
        T::ok(str_contains($cluster, 'thu-check-now'),
            'the landing last-checked line shares one cluster with Check now');
        T::ok(str_contains($cluster, 'thu-lastcheck'),
            '...and the line is inside the wrapper under the control');
        T::ok(strpos($cluster, 'thu-check-now') < strpos($cluster, 'thu-lastcheck'),
            'the line comes after Check now, so it renders underneath it');

        foreach (['ThreeUPlugins.page', 'ThreeUContainers.page'] as $page) {
            $html = self::source('pages/' . $page);
            $bar = self::blockAfter($html, 'class="thu-bar-actions"');
            /* No per-control wrapper — the buttons are siblings
               in the bar, so Update selected and Refresh stay side by side */
            T::ok(!str_contains($bar, 'thu-refresh-control'),
                "$page: the stamp is no longer wrapped around Refresh (the buttons stay adjacent)");
            T::ok(str_contains($bar, 'thu-updateall') && str_contains($bar, 'thu-refresh'),
                "$page: both action buttons sit in the bar");
            T::ok(strpos($bar, 'thu-refresh') < strpos($bar, 'thu-updateall'),
                "$page: Refresh comes before Update selected");
            T::ok(strpos($bar, 'thu-updateall') < strpos($bar, 'thu-updated'),
                "$page: the stamp comes after the buttons, so it renders underneath them");
            /* the CSS puts it on its own line spanning the bar */
            $css = self::source('sheets/threeu.css');
            $stamp = self::rule($css, '.threeu-tablebar .thu-bar-actions .thu-updated');
            T::ok($stamp !== null && str_contains((string)$stamp, 'flex: 0 0 100%'),
                "$page: the stamp takes a full line of its own under the buttons");
            /* One 6px step between the bar's buttons, the
               same padding the settings action bar uses at the page bottom */
            $actions = self::rule($css, '.threeu-tablebar .thu-bar-actions');
            T::ok($actions !== null && preg_match('/gap:\s*6px/', (string)$actions) === 1,
                "$page: the toolbar's action buttons keep a 6px step between them");
            /* The bar's width is its max-content (buttons + the stamp inline),
               so with flex-start packing the buttons stopped where the stamp's
               text began. flex-end pins the button line to the page's right
               edge whatever the stamp's width. */
            T::ok($actions !== null && preg_match('/justify-content:\s*flex-end/', (string)$actions) === 1,
                "$page: the buttons are right-aligned to the page edge, past the stamp's text");
        }
    }

    /** The declaration body of the first CSS rule whose selector is $sel. */
    private static function rule(string $css, string $sel): ?string {
        $at = strpos($css, $sel . ' {');
        if ($at === false) {
            return null;
        }
        $end = strpos($css, '}', $at);
        return $end === false ? substr($css, $at) : substr($css, $at, $end - $at);
    }

    /** The markup from $marker to the next </div> (the element it opens). */
    private static function blockAfter(string $html, string $marker): string {
        $at = strpos($html, $marker);
        if ($at === false) {
            T::ok(false, "the markup marker $marker is present");
            return '';
        }
        $end = strpos($html, '</div>', $at);
        return $end === false ? substr($html, $at) : substr($html, $at, $end - $at);
    }
}
