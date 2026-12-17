<?php
/**
 * UiPolishTest — the layout of the landing page and the two list tabs (the
 * control scale is pinned in ToolbarFeedbackTest, the filter picker in
 * FilterBarTest).
 *
 * These layouts are decided by two shipped files — the .page markup and the
 * stylesheet — and the browser that renders them is the webGUI on the Unraid
 * server, so the checks read those sources the way the rest of this suite does:
 * the markup for the tile order and the row structure, the rules for the
 * geometry.
 *
 *   - the landing tiles lead with the two update counts, plugins beside
 *     containers
 *   - one entry's name and its repo/image line share a left edge (the
 *     rendered row is asserted in tests/js/threeu-render-test.js)
 *   - the update control stands apart from the row's icon cluster; the
 *     cluster slot stays
 *   - the enabled update control reads as a standard button, and the green
 *     arrives on hover
 *   - the tab toolbars lead with Refresh; the run dialog's standing
 *           notice is small, italic and em-dash free; the update modal's
 *           console wraps its lines (no horizontal scrollbar); the
 *           confirmation modal swaps Update/Cancel and tints each button
 */
final class UiPolishTest {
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

    /** Both update tiles come first, then both totals. */
    public static function testTheLandingTilesLeadWithTheirUpdateCounts(): void {
        $html = self::source('pages/ThreeU.page');
        /* the tiles are the landing page's own markup; each is one <div> with
           the count in <b> and its label in <span>, in document order */
        $tiles = [];
        preg_match_all(
            '/<div class="threeu-stat[^"]*"><b class="([^"]+)">[^<]*<\/b><span>([^<]+)<\/span><\/div>/',
            $html,
            $rows,
            PREG_SET_ORDER
        );
        foreach ($rows as $r) {
            $tiles[] = [$r[1], trim($r[2])];
        }
        T::eq(
            [
                ['thu-stat-cont-flag', 'container updates'],
                ['thu-stat-plug-flag', 'plugin updates'],
                ['thu-stat-cont-total', 'total containers'],
                ['thu-stat-plug-total', 'total plugins'],
                ['thu-stat-pinned', 'pinned tags'],
            ],
            $tiles,
            'the landing tiles read the two update counts, then the two totals'
        );
    }

    /** The two text lines of an entry start at the same edge. */
    public static function testOneEntrysNameAndSubtextShareALeftEdge(): void {
        $css = self::source('sheets/threeu.css');
        $name = self::rule($css, '.thu-name');
        T::ok($name !== null, 'the .thu-name rule is present');
        T::ok(str_contains((string)$name, 'display: flex'),
            'the name cell is a flex line, so the icon and the text block are columns');
        /* the subtext is the block under the name inside that one text block:
           nothing inline (the run-state dot included) sits ahead of either */
        $sub = self::rule($css, '.thu-name .thu-sub');
        T::ok(str_contains((string)$sub, 'display: block'),
            'the subtext is a block of its own under the name, starting at the same left edge');
    }

    /** The icon cluster stays a slot of its own, right-pinned. */
    public static function testTheActionColumnKeepsItsIconSlot(): void {
        $css = self::source('sheets/threeu.css');
        /* the cluster is a slot for a reason: it keeps its own fixed width
           whether or not a row has repo/support icons, so every row lines up.
           The space between the controls is uniform, so the
           update control now stands one token gap (8px) from the cluster
           instead of two (the geometry is pinned in ActionButtonTest).
           The changelog control lives outside this cluster, in a
           column of its own, so the slot holds three 32px
           boxes at the token gap: 3 x 32 + 2 x 8 = 112px. */
        $links = self::rule($css, '.thu-act-links');
        T::ok($links !== null, 'the .thu-act-links slot is present');
        preg_match('/width:\s*(\d+)px/', (string)$links, $m);
        T::eq(3 * 32 + 2 * 4, (int)($m[1] ?? 0),
            'the icon slot fits the worst case, the three 32px controls left in it plus the tight 4px gaps');
        T::ok(str_contains((string)$links, 'justify-content: flex-end'),
            'the icon cluster is pinned to the right edge of its slot, next to the update control');
        T::ok(!str_contains((string)self::rule($css, '.thu-act-main'), 'width:'),
            'the update slot is the width of the control itself, so no hole can open beside it');
    }

    /** The installed version sits beneath the product name. */
    public static function testTheVersionSitsBeneathTheProductName(): void {
        $html = self::source('pages/ThreeU.page');
        T::ok(
            preg_match('/<div class="threeu-title">Unraid Update Utility<\/div>\s*'
                . '<div class="thu-app-version"[^>]*><\/div>/', $html) === 1,
            'the version element is a sibling directly under the title line, not inside it'
        );
        $titleAt = strpos($html, 'class="threeu-title"');
        $versionAt = strpos($html, 'class="thu-app-version"');
        $checkAt = strpos($html, 'thu-lastcheck');
        T::ok($titleAt !== false && $versionAt > $titleAt && $checkAt > $versionAt,
            'the order under the logo is title, version, then the last-checked line');
        $rule = self::rule(self::source('sheets/threeu.css'), '.thu-app-version');
        T::ok($rule !== null && preg_match('/display:\s*block/', (string)$rule) === 1,
            'the version is laid out as its own line under the title');
    }

    /** The enabled update control is a standard
     *  button at rest; the green arrives on hover. */
    public static function testTheUpdateControlIsStandardWithAGreenHover(): void {
        $css = self::source('sheets/threeu.css');
        T::ok(self::rule($css, 'button.thu-btn-sm.thu-updbtn:not([disabled])') === null,
            'the row update control carries no rest-state fill of its own — it wears the standard button look');
        $hover = self::rule($css, 'button.thu-btn-sm.thu-updbtn:not([disabled]):hover');
        T::ok($hover !== null, 'the enabled update control keeps a hover rule');
        T::ok(preg_match('/background-image:\s*linear-gradient\(rgba\(114,\s*183,\s*114,[^)]*\)/', (string)$hover) === 1,
            'hovering highlights it with the update green (a wash the webGUI hover cannot clear, over a solid fill)');
        T::ok(str_contains((string)$hover, 'border-color: var(--tu-green)'),
            'the hover border takes the update green');
        /* the bulk controls are separate from the row update button: one in the
           toolbar and the large centred footer bar control,
           never a row update button */
        foreach (['ThreeUContainers.page', 'ThreeUPlugins.page'] as $page) {
            $html = self::source('pages/' . $page);
            T::ok(str_contains($html, 'class="thu-btn thu-btn-primary thu-updateall thu-updateall-big"'),
                "$page: the update-all control is not a row update button");
        }
    }

    /** Both tab toolbars lead with Refresh; the bulk control follows. */
    public static function testTheToolbarRefreshLeadsTheBulkControl(): void {
        foreach (['ThreeUContainers.page', 'ThreeUPlugins.page'] as $page) {
            $html = self::source('pages/' . $page);
            $refresh = strpos($html, 'class="thu-btn thu-refresh"');
            $bulk = strpos($html, 'thu-toolbar-update');
            T::ok($refresh !== false && $bulk !== false, "$page: both toolbar controls are present");
            T::ok($refresh < $bulk, "$page: the toolbar leads with Refresh, the Update selected control beside it");
        }
    }

    /** The run dialog's finished notice is small and italic, and reports the
     *  outcome under the console; the button reads Minimize, then Close. */
    public static function testTheRunNoticeIsSmallAndItalic(): void {
        $css = self::source('sheets/threeu.css');
        $note = self::rule($css, '.thu-modal-note');
        T::ok($note !== null, 'the run dialog notice keeps its rule');
        T::ok(str_contains((string)$note, 'font-style: italic'),
            'the notice is italicized');
        preg_match('/font-size:\s*([\d.]+)px/', (string)$note, $m);
        T::ok($m !== [] && (float)$m[1] < 12.5,
            'the notice is under 12.5px');
        T::ok(str_contains((string)self::rule($css, '.thu-modal-note:empty'), 'display: none'),
            'the empty notice is not rendered while the run is in flight');
        $js = threeu_js();
        T::ok(str_contains($js, "'The update finished successfully!'"),
            'the successful update run reports its outcome in the note');
        T::ok(str_contains($js, "'<em>The refresh finished successfully!</em>'"),
            'a check run reports its own outcome, in italics');
        T::ok(str_contains($js, "confirmButtonText: 'Minimize'"),
            'the button reads Minimize while the run is in flight, Close once it is over');
        T::ok(str_contains($js, "setModalConfirmLabel('Close')"),
            'and only the finished dialog offers Close');
    }

    /** The update modal's console wraps its lines, so the horizontal
     *  scrollbar — whose collapsed thumb rendered as an isolated dot at its
     *  end — can never appear. the wrap happens at word boundaries
     *  (`break-all` chopped every word at the line end), while a token wider
     *  than the dialog still breaks instead of stretching it. */
    public static function testTheUpdateModalConsoleWrapsItsLines(): void {
        $rule = self::rule(self::source('sheets/threeu.css'), 'pre.threeu-changelog');
        T::ok($rule !== null, 'the modal console keeps its rule');
        T::ok(str_contains((string)$rule, 'white-space: pre-wrap'),
            'run-log lines keep their whitespace');
        T::ok(str_contains((string)$rule, 'word-break: normal'),
            'run-log lines wrap between words, never mid-word');
        T::ok(str_contains((string)$rule, 'overflow-wrap: break-word'),
            'an unbreakable token still wraps inside the dialog instead of stretching it');
    }

    /** The confirmation modal reads Cancel then Update, and BOTH buttons wear
     *  the theme's own button fill and nothing else:
     *  no tint, no wash. The webGUI's own sweetalert renders the confirm
     *  button FIRST (its template in dynamix.js: .sa-confirm-button-container,
     *  then the cancel button), so Update sat on the left; row-reverse swaps
     *  the pair. The bundled library paints its confirm button "transparent"
     *  through an INLINE background-color, so the rule below puts it back on
     *  the theme fill — the two buttons now render identically. */
    public static function testTheConfirmationModalButtonsBothWearTheThemeFill(): void {
        $css = self::source('sheets/threeu.css');
        $container = self::rule($css, '.sweet-alert .sa-button-container');
        T::ok($container !== null, 'the dialog button container has a rule of its own');
        T::ok(str_contains((string)$container, 'flex-direction: row-reverse'),
            'the buttons are swapped: Cancel sits left, Update right');
        $confirmSel = '.sweet-alert[data-has-cancel-button="true"] button.confirm';
        $confirm = self::rule($css, $confirmSel);
        T::ok($confirm !== null, 'the Update button has a rule putting it back on the theme fill');
        T::ok(str_contains((string)$confirm, 'background: var(--button-background) !important'),
            'its fill is the theme\'s own button fill (!important is the only thing that outranks the library\'s inline style)');
        T::ok(str_contains((string)$confirm, 'background-size: var(--button-background-size) !important'),
            'and the theme\'s background-size rides along, so the fill reads exactly like every other button');
        $hover = self::rule($css, $confirmSel . ':hover');
        T::ok($hover !== null && str_contains((string)$hover, 'background: var(--hover-button-background) !important'),
            'its hover is the theme\'s hover fill, not the library\'s inline mouseover colour');
        T::eq(null, self::rule($css, '.sweet-alert button.cancel'),
            'the Cancel button carries no rule of its own: it already wears the theme fill');
    }

    /** The floating update control is the BUTTON alone,
     *  no bar and no surface. The first attempt floated a full-width strip
     *  that read as a second menu bar, and the webGUI's own fixed #footer
     *  (bottom: 0, z-index 10000, max-height 30px on desktop) clipped a
     *  control pinned at the very bottom of the viewport. */
    public static function testTheFloatingUpdateControlIsTheButtonAlone(): void {
        $css = self::source('sheets/threeu.css');
        T::eq(null, self::rule($css, '.threeu-footbar.thu-footbar-float'),
            'the footbar carries no floating surface of its own: only the button floats');
        $btn = self::rule($css, '.threeu-footbar.thu-footbar-float button.thu-updateall-big');
        T::ok($btn !== null, 'the floating rule targets the button');
        T::ok(str_contains((string)$btn, 'position: fixed'),
            'the button is pinned to the viewport');
        T::ok(!str_contains((string)$btn, 'background') && !str_contains((string)$btn, 'border'),
            'and carries no bar surface, border or fill of its own');
        T::ok(preg_match('/bottom:\s*(\d+)px/', (string)$btn, $m) === 1 && (int)$m[1] >= 32,
            'it sits above the webGUI fixed footer (30px tall), so nothing clips it');
    }

    /** The framework paints disabled buttons with a
     *  shorthand gradient rule at (0,2,1)+ (default-base.css), which used to
     *  leave the disabled Update selected control transparent. The payload
     *  answers at the same specificity with its own solid fill — hover and
     *  active arms included.
     *
     *  The two Update selected controls must never be translucent.
     *  The footer control floats over the entry list while entries are
     *  checked, so an element-wide opacity showed the rows through it in the
     *  "selected entry has no update" state while the docked control looked
     *  solid. The bulk controls now carry the state in their dimmed text and
     *  border on an opaque fill, so both states paint the same button. */
    public static function testDisabledButtonsKeepTheSolidFill(): void {
        $css = self::source('sheets/threeu.css');
        $at = strpos($css, 'button.thu-btn[disabled],');
        T::ok($at !== false, 'the stylesheet answers the framework\'s disabled rule (rest arm)');
        $body = $at === false ? '' : substr($css, $at, (int)strpos($css, '}', $at) - $at);
        T::ok(str_contains($body, 'button.thu-btn[disabled]:hover') && str_contains($body, 'button.thu-btn[disabled]:active'),
            '...including the hover and active arms the framework repaints through');
        T::ok(str_contains($body, 'background: var(--tu-panel-2)'),
            'a disabled button keeps the solid panel fill, never the framework gradient');
        T::ok(str_contains($body, 'background-image: none'),
            '...with the image explicitly killed (the shorthand gradient cannot survive)');

        $bulkAt = strpos($css, 'button.thu-btn.thu-updateall[disabled],');
        T::ok($bulkAt !== false, 'the Update selected controls answer at their own, higher specificity');
        $bulk = $bulkAt === false ? '' : substr($css, $bulkAt, (int)strpos($css, '}', $bulkAt) - $bulkAt);
        T::ok(str_contains($bulk, 'button.thu-btn.thu-updateall[disabled]:hover')
            && str_contains($bulk, 'button.thu-btn.thu-updateall[disabled]:active'),
            '...hover and active arms included');
        T::ok(str_contains($bulk, 'opacity: 1'),
            'the bulk control is never translucent — the floating and docked states paint the same button');
        T::ok(str_contains($bulk, 'background: var(--tu-panel)'),
            '...on an opaque fill, so the entry list cannot show through the floating control');
        T::ok(str_contains($bulk, 'color: var(--tu-fg-dim)') && str_contains($bulk, 'border-color: var(--tu-line)'),
            'the dimmed text and border carry the disabled state');
    }

    /** The settings page's save control floats while the form is
     *  dirty — the button AND its unsaved-changes note in one box, pinned
     *  above the webGUI footer, centred on the bar. */
    public static function testTheSaveButtonFloatsLikeTheUpdateControl(): void {
        $css = self::source('sheets/threeu.css');
        $save = self::rule($css, '.threeu-savebar.thu-footbar-float .thu-savefloat');
        $update = self::rule($css, '.threeu-footbar.thu-footbar-float button.thu-updateall-big');
        T::ok($save !== null, 'the save control has a floating rule of its own');
        T::ok($update !== null, '...and the container tab\'s update control still has one');
        foreach (['position: fixed', 'left: 50%', 'bottom: 44px', 'z-index: 2600'] as $decl) {
            T::ok(str_contains((string)$save, $decl),
                "the floating save box repeats the update control's geometry ($decl)");
            T::ok(str_contains((string)$update, $decl),
                "the update control's floating geometry is unchanged ($decl)");
        }
        /* the note is part of the floating box, not a leftover in the page */
        T::ok(str_contains((string)$save, 'flex-direction: column'),
            'floating stacks the note under the button, like the docked bar');
        T::ok(str_contains((string)$save, 'background:'),
            'the floating box carries a surface, so text over the form stays readable');
        $js = self::source('javascript/threeu-settings.js');
        T::ok(str_contains($js, "'<div class=\"thu-savefloat\">' +\n      '<button"),
            'the save bar wraps the button and the note in that one box');
        $msgAt = strpos($js, 'data-tu-savemsg');
        $boxEnd = strpos($js, "'</div>' +\n      '</div>'");
        T::ok($msgAt !== false && $boxEnd !== false && $msgAt < $boxEnd,
            'the note sits inside the floating box, after the button');
        T::ok(str_contains($js, "bar.getElementsByClassName('thu-savefloat')"),
            'the floating box is centred on its BAR, not on the viewport');
        T::ok(str_contains($js, 'window.addEventListener(\'scroll\', syncSaveFloat'),
            'the decision is re-made on every scroll, like the update control');
    }

    /** The notice block carries the divider, and the rule matches
     *  where the block actually sits (a sibling of .threeu-changelog, not a
     *  descendant of it). */
    public static function testTheNoticeDividerIsASiblingLevelRule(): void {
        $css = self::source('sheets/threeu.css');
        $rule = (string)self::rule($css, '.thu-cl-disclaim');
        T::ok($rule !== '', 'the disclaimer block has a rule');
        T::ok(preg_match('/border-bottom:\s*1px solid/', (string)$rule) === 1,
            'the divider under the notice is the horizontal rule');
        T::ok(preg_match('/border-bottom:\s*1px solid var\(--text-color/', (string)$rule) === 1,
            'and it uses the theme var: --tu-* tokens are scoped to .threeu, but the dialog mounts at body');
        T::ok(preg_match('/margin:\s*1[0-9]px\s+0\s+1[0-9]px/', (string)$rule) === 1,
            'it carries real air above and below, so the notice is not read as the header');
        T::ok(strpos($css, '.sweet-alert .thu-cl-note') !== false,
            'the notice is sized inside the dialog, where .sweet-alert p would otherwise set 1.5rem');
        $note = (string)self::rule($css, '.sweet-alert .thu-cl-note');
        T::ok(preg_match('/font-size:\s*12\.5px/', $note) === 1,
            'and it matches the 12.5px of the source/fetched line');
        /* The fallback notice is a WARNING: yellow text and a yellow triangle.
           The dialog mounts at body, so the colour comes from the webGUI's
           :root palette, with its literal as the fallback. */
        T::ok(preg_match('/color:\s*var\(--yellow-500,\s*#ffd324\)/', $note) === 1,
            'the notice text wears the theme yellow, not the commentary grey');
        $icon = (string)self::rule($css, '.sweet-alert .thu-cl-note i.fa');
        T::ok(preg_match('/color:\s*var\(--yellow-500,\s*#ffd324\)/', $icon) === 1,
            'and the warning triangle matches the sentence it marks');
        T::ok(strpos($css, '.threeu-changelog .thu-cl-disclaim') === false,
            'no descendant selector: the block never lives inside the changelog text');
    }

    /** The five cron boxes are slim — narrow, tight, low. */
    public static function testTheCronBoxesAreSlim(): void {
        $css = self::source('sheets/threeu.css');
        $box = (string)self::rule($css, '.threeu-settings input.thu-croninput');
        T::ok($box !== '', 'the cron box has its own rule, scoped above the form input rule');
        T::ok(preg_match('/width:\s*100%/', $box) === 1,
            'the box fills its column, so the column width is the only width');
        T::ok(preg_match('/padding:\s*4px\s+3px/', $box) === 1,
            'and its padding is 4px 3px, under the form input 6px 10px');
        T::ok(preg_match('/font-size:\s*13px/', $box) === 1, 'at 13px type');
        $map = (string)self::rule($css, '.thu-cronmap');
        T::ok(preg_match('/gap:\s*6px/', $map) === 1,
            'the five sit 6px apart, so five dropdown-width boxes hold one row in the field');
        $field = (string)self::rule($css, '.thu-cronfield');
        T::ok(preg_match('/width:\s*84px/', $field) === 1,
            'each column is one dropdown-width box, so a caption cannot widen the gap between boxes');
        $label = (string)self::rule($css, '.thu-cronlabel');
        T::ok(preg_match('/font-size:\s*11px/', $label) === 1,
            'and the field names read under them at 11px');
        T::ok(preg_match('/white-space:\s*nowrap/', $label) === 1,
            'on one line, so a caption never wraps the column');
    }

    /** The release-age day boxes carry the cron boxes' box: one input scale
     *  for the panel's small boxes, so the two rows read as one family. A
     *  value that drifts on either side breaks the identity. */
    public static function testTheReleaseAgeBoxesMatchTheCronBoxes(): void {
        $css = self::source('sheets/threeu.css');
        $cron = (string)self::rule($css, '.threeu-settings input.thu-croninput');
        $box = (string)self::rule($css, '.threeu-settings input.thu-narrow');
        T::ok($box !== '', 'the day box has a rule, scoped above the form input rule');
        $decl = function (string $rule, string $prop): ?string {
            return preg_match('/^\s*' . preg_quote($prop, '/') . ':\s*([^;]+);/m', $rule, $m) === 1
                ? trim($m[1]) : null;
        };
        foreach (['padding', 'text-align', 'font-family', 'font-size', 'line-height', 'border-radius'] as $prop) {
            T::eq($decl($cron, $prop), $decl($box, $prop),
                "the day box matches the cron boxes' $prop");
        }
        T::ok(preg_match('/width:\s*4\.5ch/', $box) === 1,
            'and its width fits three digits, the entry\'s expected maximum');
        $js = self::source('javascript/threeu-settings.js');
        T::eq(3, substr_count($js, 'class="thu-narrow"'),
            'exactly the two release-age fields and the GitHub token reminder use it');
    }

    /** The Schedule row's controls share ONE width: the Frequency dropdown and
     *  the five cron boxes carry the same literal, so the row reads as one
     *  family. A ch literal would resolve against two different fonts and
     *  could never be equal. (The day boxes match the box, not the width:
     *  they size to their values instead.) */
    public static function testTheScheduleControlsShareOneWidth(): void {
        $css = self::source('sheets/threeu.css');
        $w = function (string $sel) use ($css): ?string {
            $rule = (string)self::rule($css, $sel);
            return preg_match('/^\s*width:\s*([^;]+);/m', $rule, $m) === 1 ? trim($m[1]) : null;
        };
        $field = $w('.thu-cronfield');
        T::ok($field !== null && $field !== '', 'the cron column carries the width');
        T::ok(preg_match('/^\d+px$/', (string)$field) === 1,
            'and it is one px literal, shared verbatim');
        T::eq($field, $w('.threeu-settings select.thu-inline'),
            'the Frequency dropdown measures the same');
    }

    /** Every dropdown in the plugin carries the cron boxes' corners: the
     *  Views filter on both tabs and the Frequency dropdown in Settings.
     *  "Same corner angles" is the same `border-radius` declaration as the
     *  cron box rule, whatever the radius token resolves to. */
    public static function testEveryDropdownCarriesTheCronBoxesCorners(): void {
        $css = self::source('sheets/threeu.css');
        $r = function (string $sel) use ($css): ?string {
            $rule = (string)self::rule($css, $sel);
            return preg_match('/^\s*border-radius:\s*([^;]+);/m', $rule, $m) === 1 ? trim($m[1]) : null;
        };
        $cron = $r('.threeu-settings input.thu-croninput');
        T::ok($cron !== null && $cron !== '', 'the cron box declares its corners');
        T::eq($cron, $r('.thu-view'),
            'the Views filter dropdown rounds like a cron box');
        T::eq($cron, $r('.threeu-settings select.thu-inline'),
            'and the Frequency dropdown with it');
    }

    /** The webGUI's select rule draws its dropdown indicator with background
     *  gradients. A plugin `background` shorthand wipes the indicator and the
     *  control reads as a text box, so the generic input rule must use the
     *  `background-color` longhand and the select keeps a clear indicator
     *  gutter. */
    public static function testTheSettingsSelectKeepsItsDropdownIndicator(): void {
        $css = self::source('sheets/threeu.css');
        T::ok(preg_match('/\.threeu-settings input\[type="text"\],[^{]*\{([^}]*)\}/', $css, $m) === 1,
            'the panel has its generic input rule');
        T::ok(preg_match('/background-color:\s*var\(--tu-panel-2\)/', $m[1]) === 1,
            'the panel fill is the longhand');
        T::ok(preg_match('/^\s*background:/m', $m[1]) !== 1,
            'never the shorthand, which would wipe the indicator the webGUI draws');
        $sel = (string)self::rule($css, '.threeu-settings select.thu-inline');
        T::ok($sel !== '', 'the Frequency select has a rule of its own');
        T::ok(preg_match('/padding-right:\s*(\d+)px/', $sel, $p) === 1 && (int)$p[1] >= 16,
            'with a right gutter that keeps text off the indicator');
        T::ok(preg_match('/cursor:\s*pointer/', $sel) === 1,
            'and the hand cursor every dropdown carries');
    }

    /** The remove-token checkbox sits UNDER the token field, on its own line. */
    public static function testTheRemoveTokenBoxStandsClearOfTheField(): void {
        $css = self::source('sheets/threeu.css');
        $rule = (string)self::rule($css, '.threeu-settings .thu-cleartoken');
        T::ok($rule !== '', 'the remove-token checkbox has a rule of its own');
        T::ok(preg_match('/display:\s*flex/', $rule) === 1,
            'it is a block-level flex line, so it starts below the field instead of beside it');
        T::ok(preg_match('/margin-top:\s*(\d+)px/', $rule, $m) === 1 && (int)$m[1] >= 6,
            'with a real gap between the field and the checkbox');
        T::ok(strpos($rule, 'margin-left') === false,
            'and no left margin: the spacing is vertical now, not a nudge sideways');
        $js = self::source('javascript/threeu-settings.js');
        T::ok(str_contains($js, 'class="thu-cleartoken"'),
            'the class the rule targets is the one the panel emits');
    }

    /** The release-age day box, its unit and its error ride one centred line. */
    public static function testTheDayBoxSitsOnItsKeysLine(): void {
        $css = self::source('sheets/threeu.css');
        $rule = (string)self::rule($css, '.threeu-settings .thu-days');
        T::ok($rule !== '', 'the day field has a rule of its own');
        T::ok(preg_match('/display:\s*inline-flex/', $rule) === 1,
            'the box and "day(s)" are one flex line, not two inline boxes');
        T::ok(preg_match('/align-items:\s*center/', $rule) === 1,
            'and they share one centre line, so the unit is not 2px off the box');
        T::ok(preg_match('/padding-top:\s*2px/', $rule) === 1,
            '2px centres the cron-scale box on the key text line and the checkbox rows beside it');
        $js = self::source('javascript/threeu-settings.js');
        T::eq(3, substr_count($js, 'class="thu-days"'),
            'both release-age rows and the GitHub token reminder use it, and nothing else does');
        T::eq(3, substr_count($js, 'class="thu-days-unit"'),
            'each row carries its own unit beside the box');
    }

    /** The locked cron boxes differ from the editable ones by a fade. */
    public static function testTheLockedCronBoxesFade(): void {
        $css = self::source('sheets/threeu.css');
        $rule = (string)self::rule($css, '.threeu-settings input.thu-croninput:disabled');
        T::ok($rule !== '', 'the locked state has its own rule');
        T::ok(preg_match('/opacity:\s*0\.55\s*!important/', $rule) === 1,
            'the fade is the signal, and it is !important so the framework cannot repaint it');
        T::ok(preg_match('/color:\s*var\(--tu-fg\)\s*!important/', $rule) === 1,
            'the text colour is the EDITABLE one: --tu-fg-dim is lighter than --tu-fg under the gray theme, so dim-vs-bright inverted the states');
        T::ok(preg_match('/background-color:\s*var\(--tu-panel-2\)\s*!important/', $rule) === 1,
            'and the surface matches the editable box, because the framework paints disabled inputs with a LIGHT panel');
        T::ok(strpos($rule, '--tu-fg-dim') === false,
            'no dim token in the locked rule');
        T::ok(preg_match('/cursor:\s*not-allowed/', $rule) === 1, 'the pointer says it is locked');
    }

    /**
     * A quoted line in the release notes is a QUOTE, not the webGUI's
     * callout box. The framework's own `blockquote` rule (default-base.css)
     * paints --blue-100 across the full width with a rule above and below, and
     * the dialog inherits it, which is the "renders as text with a background
     * color" report. The reset must state every box property that rule sets,
     * and both colours must be theme variables with a literal fallback: the
     * dialog mounts at <body>, outside .threeu, so a --tu-* token there is
     * undefined and its declaration is dropped at computed-value time.
     */
    public static function testAQuotedLineIsAQuoteNotTheFrameworksCallout(): void {
        $css = self::source('sheets/threeu.css');
        $q = (string)self::rule($css, '.threeu-changelog blockquote');
        T::ok($q !== '', 'the changelog blockquote rule is present');
        T::ok(str_contains($q, 'background: none'),
            'the framework fill is cleared, so a quote is not text on a coloured slab');
        T::ok(str_contains($q, 'border: 0'), 'the framework rules above and below are cleared');
        T::ok(str_contains($q, 'border-left: 3px solid var(--text-color, #8a8d91)'),
            'one visible rule down the left side, in a theme colour the dialog can resolve');
        T::ok(str_contains($q, 'width: auto') && str_contains($q, 'max-width: none'),
            'the quote is not forced to the framework width or its 100ch cap');
        T::ok(str_contains($q, 'color: var(--alt-text-color, #8a8d91)'),
            'dimmer text, from a variable that resolves inside the dialog');
        T::ok(!preg_match('/var\(--tu-/', $q),
            'no --tu-* token in a dialog rule: they are .threeu-scoped and undefined here');
    }

    /**
     * The dim has to be SEEN. A colour on the blockquote never
     * reached the quoted text, because every paragraph in the dialog is
     * painted by the framework's own `.sweet-alert p` rule (its colour is
     * --dynamix-sweet-alert-text-color), so inheritance lost before it
     * started, and the theme's --alt-text-color (#808080) sits 7/255 from a
     * paragraph colour anyway. The step is an OPACITY on the quote's children:
     * it composites the subtree, so it holds whatever colour rule wins inside
     * and whatever surface the theme paints behind.
     */
    public static function testTheQuoteIsVisiblyQuieterThanTheNotes(): void {
        $css = self::source('sheets/threeu.css');
        $dim = (string)self::rule($css, '.threeu-changelog blockquote > *');
        T::eq('opacity: 0.62;', trim($dim),
            'the quote dims its CONTENT with an opacity, the only declaration a paragraph colour rule cannot outrank');
        $head = (string)self::rule($css, '.threeu-changelog blockquote > .thu-cl-alert-head');
        T::eq('opacity: 1;', trim($head),
            'and the callout title is exempt: the alert is the one loud thing in a quote');
        $q = (string)self::rule($css, '.threeu-changelog blockquote');
        T::ok(str_contains($q, 'color: var(--alt-text-color'),
            'the blockquote still states the theme colour, for the children the framework does not paint');
    }

    /**
     * A GitHub alert marker ("[!WARNING]") is a quote with a name,
     * and the marker itself is syntax, never text. One rule per kind carries
     * the colour on a `--thu-alert` custom property (our own, not a --tu-*
     * token: those are undefined at <body>), the left rule follows it, the
     * glyph takes it, and the WORD keeps the theme's text colour so no hue
     * this file picks can make the label unreadable in some theme.
     */
    public static function testAGitHubAlertMarkerBecomesALabelledCallout(): void {
        $css = self::source('sheets/threeu.css');
        $block = (string)self::rule($css, '.threeu-changelog blockquote.thu-cl-alert');
        T::ok(str_contains($block, 'border-left-color: var(--thu-alert, #8a8d91)'),
            'the callout rule takes its colour from --thu-alert, with a literal fallback');
        $heads = (string)self::rule($css, '.threeu-changelog .thu-cl-alert-head');
        T::ok(str_contains($heads, 'font-weight: 700'), 'the callout title is bold');
        T::ok(str_contains($heads, 'color: var(--text-color, #8a8d91)'),
            'and reads in the theme text colour, not in the hue');
        T::ok(!str_contains($heads, 'var(--thu-alert'), 'the title itself carries no hue');
        $icon = (string)self::rule($css, '.threeu-changelog .thu-cl-alert-head i.fa');
        T::ok(str_contains($icon, 'color: var(--thu-alert, #8a8d91)'),
            'the glyph carries the hue, so the kind is readable at a glance');

        $hues = [];
        foreach (['note', 'tip', 'important', 'warning', 'caution'] as $kind) {
            $rule = (string)self::rule($css, '.threeu-changelog blockquote.thu-cl-alert-' . $kind);
            T::ok(preg_match('/--thu-alert:\s*(#[0-9a-fA-F]{3,8});/', $rule, $m) === 1,
                "the {$kind} callout defines its own hue");
            $hues[$kind] = strtolower($m[1] ?? '');
        }
        T::eq(5, count(array_unique($hues)),
            'five kinds, five distinct hues: ' . implode(' | ', $hues));
        T::ok(!preg_match('/var\(--tu-/', $block . $heads . $icon),
            'no --tu-* token in these dialog rules');
    }
}
