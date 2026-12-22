<?php
/**
 * SettingsEntryTest — the Settings page's "User Utilities" entry: "a 3U entry
 * should exist on the settings page under the 'user utilities' section".
 *
 * The webGUI groups Settings entries in webGui/include/PageBuilder.php, read
 * from a stock Unraid server (read-only) to copy it exactly:
 *
 *   build_pages(<glob>)   glob a plugin's *.page, split the file on "\n---\n",
 *                         parse_ini_string() the header. The page's NAME is the
 *                         file basename and its Menu the registration.
 *   find_pages($item)     every page whose Menu holds $item as a space-separated
 *                         token, optionally suffixed ":rank" for ordering.
 *
 * A Settings section is a page of its own: the OS ships dynamix/Utilities.page
 * with Menu="Settings", Title="User Utilities", Type="menu" — so the section's
 * children are exactly the pages whose Menu holds the token "Utilities". The
 * Settings page (Menu="Tasks:4", Type="xmenu") collects the sections with
 * find_pages('Settings'); each section with Type="menu" renders one panel per
 * child (MainContent.php generatePanels()/generatePanel()), linking to
 * "/<current path>/<page name>". The router then resolves a page from the LAST
 * path segment (template.php: $myPage = $site[basename($path)]), so the panel
 * link "/Settings/ThreeU" opens ThreeU.page — the 3U page, tabs and all.
 *
 * The OS attributes below are transcribed from a stock Unraid server's own page files
 * (dynamix/*.page); they are not part of this repository's payload. Everything
 * this test asserts about 3U is read from source/pages/*.page.
 *
 * Off-box limits, to re-check after deploy: the fixture headers above are
 * copies, not the live files (a renamed or re-sectioned OS page would move the
 * entry); the panel's own markup and CSS, and the click that follows the link,
 * are the framework's, not ours.
 */
final class SettingsEntryTest {
    /** The OS Settings sections: name => header, verbatim (dynamix/<name>.page). */
    private const OS_SECTIONS = [
        'OtherSettings'   => ['Menu' => 'Settings:1', 'Type' => 'menu', 'Title' => 'System Settings', 'Tag' => 'cog'],
        'NetworkServices' => ['Menu' => 'Settings:2', 'Type' => 'menu', 'Title' => 'Network Services', 'Tag' => 'globe'],
        'UserPreferences' => ['Menu' => 'Settings:3', 'Type' => 'menu', 'Title' => 'User Preferences', 'Tag' => 'star'],
        'Utilities'       => ['Menu' => 'Settings', 'Type' => 'menu', 'Title' => 'User Utilities', 'Tag' => 'cogs'],
    ];

    /** The Settings page itself, verbatim (dynamix/Settings.page). */
    private const OS_SETTINGS_PAGE = ['Menu' => 'Tasks:4', 'Type' => 'xmenu', 'Tabs' => 'false'];

    /** The OS's Settings > User Utilities section may be renamed upstream; pin the name we register under. */
    private const SECTION = 'Utilities';

    // The webGUI
    /** build_pages(): the payload's page headers, keyed by page name. */
    private static function payloadPages(): array {
        $pages = [];
        foreach (glob(dirname(__DIR__) . '/source/pages/*.page') ?: [] as $file) {
            $name = basename($file, '.page');
            $parts = explode("\n---\n", (string)file_get_contents($file), 2);
            $header = @parse_ini_string($parts[0]) ?: [];
            $pages[$name] = ['name' => $name] + $header;
        }
        return $pages;
    }

    /** The box's page map: the OS Settings sections and page, plus our payload. */
    private static function site(): array {
        $site = ['Settings' => ['name' => 'Settings'] + self::OS_SETTINGS_PAGE];
        foreach (self::OS_SECTIONS as $name => $header) {
            $site[$name] = ['name' => $name] + $header;
        }
        return $site + self::payloadPages();
    }

    /**
     * find_pages(): the pages whose Menu names $item, ordered by the token's
     * ":rank" and then naturally by page name. The OS walks the tokens with
     * strtok(); splitting on whitespace is the same walk without its state.
     * Dynamic tokens ('$cfg[...]' or a config-file path) are not used by any
     * page here.
     */
    private static function findPages(array $site, string $item): array {
        $pages = [];
        foreach ($site as $page) {
            if (empty($page['Menu'])) continue;
            foreach (preg_split('/\s+/', trim((string)$page['Menu'])) as $token) {
                [$menu, $rank] = array_pad(explode(':', $token, 2), 2, '');
                if ($menu === $item) {
                    $pages[$rank . $page['name']] = $page;
                    break;
                }
            }
        }
        ksort($pages, SORT_NATURAL);
        return $pages;
    }

    /** generatePanel(): the panel link "/<path>/<page name>" and its label. */
    private static function panel(array $page, string $path): array {
        return ['href' => '/' . trim($path, '/') . '/' . $page['name'], 'label' => (string)($page['Title'] ?? '')];
    }

    /** template.php: the page is resolved from the last segment of the path. */
    private static function route(array $site, string $href): array {
        return $site[basename($href)] ?? [];
    }

    private static function menuTokens(array $page): array {
        $menu = trim((string)($page['Menu'] ?? ''));
        return $menu === '' ? [] : preg_split('/\s+/', $menu);
    }

    // The checks
    public static function testTheUserUtilitiesSectionIsWhereWeRegister(): void {
        $sections = self::findPages(self::site(), 'Settings');
        T::ok(isset($sections[self::SECTION]),
            'the OS Settings section "' . self::SECTION . '" is collected by find_pages(\'Settings\')');
        T::eq('User Utilities', $sections[self::SECTION]['Title'] ?? null,
            'the section we register under is titled "User Utilities"');
        T::eq('menu', $sections[self::SECTION]['Type'] ?? null,
            'the section is Type="menu", so it renders a panel per child page');
    }

    /** The landing tab reads Home while the Settings entry stays labelled 3U. */
    public static function testTheLandingTabIsRelabelledHome(): void {
        $file = dirname(__DIR__) . '/source/pages/ThreeU.page';
        [$header, $body] = explode("\n---\n", (string)file_get_contents($file), 2);
        $page = @parse_ini_string($header);
        T::eq('3U', $page['Title'] ?? null, 'the page Title stays 3U for the Settings entry');
        T::ok(str_contains($body, "nodeValue.trim() === '3U'")
            && str_contains($body, "replace('3U', 'Home')"),
            'the tab bar label is renamed to Home');
    }

    public static function testThe3uEntryIsUnderUserUtilities(): void {
        $site = self::site();
        $children = self::findPages($site, self::SECTION);
        T::ok(isset($children['ThreeU']), 'the 3U page is a child of the "User Utilities" section');
        T::eq('3U', $children['ThreeU']['Title'] ?? null, 'the entry is labelled "3U"');
        T::eq('xmenu', $children['ThreeU']['Type'] ?? null,
            'the entry is the /ThreeU group parent, so it renders the 3U page with its tabs');
    }

    public static function testNoSecondRegistrationPageDuplicatesTheEntry(): void {
        $registered = [];
        foreach (self::payloadPages() as $name => $page) {
            foreach (self::menuTokens($page) as $token) {
                if (explode(':', $token, 2)[0] === self::SECTION) $registered[] = $name;
            }
        }
        T::eq(['ThreeU'], $registered,
            'exactly one payload page carries the "' . self::SECTION . '" token — the entry extends the 3U page instead of duplicating it');
    }

    public static function testTheEntryLinkOpensThe3uPage(): void {
        $site = self::site();
        // The section renders at /Settings, so generatePanel() prefixes that path.
        $panel = self::panel(self::findPages($site, self::SECTION)['ThreeU'], 'Settings');
        T::eq('/Settings/ThreeU', $panel['href'], 'the panel links to /Settings/ThreeU');
        T::eq('3U', $panel['label'], 'the panel is labelled 3U');
        $target = self::route($site, $panel['href']);
        T::eq('xmenu', $target['Type'] ?? null, 'the link resolves to the 3U page (Type="xmenu")');
        T::eq(3, count(self::findPages($site, 'ThreeU')),
            'and that page still hosts its three tabs (Containers, Plugins, Settings)');
    }

    public static function testTheEntryAddsNothingToTheUnraidNavigation(): void {
        $site = self::site();
        foreach (['Tasks', 'Buttons'] as $nav) {
            $names = array_map(fn($p) => $p['name'], self::findPages($site, $nav));
            T::ok(!in_array('ThreeU', $names, true),
                "no 3U page is collected by find_pages('{$nav}') — the Unraid navigation is unchanged");
        }
    }

    public static function testTheEntryIsOnlyInUserUtilities(): void {
        $site = self::site();
        T::eq([self::SECTION], self::menuTokens($site['ThreeU']),
            'the 3U page names exactly the one section token, so it cannot appear in another Settings section');
        foreach (array_keys(self::OS_SECTIONS) as $section) {
            if ($section === self::SECTION) continue;
            T::ok(!isset(self::findPages($site, $section)['ThreeU']),
                "3U is not listed in the \"{$section}\" section");
        }
    }

    public static function testThePanelIconResolvesFromThePayload(): void {
        $icon = (string)(self::payloadPages()['ThreeU']['Icon'] ?? '');
        /* The owner asked for the mark on the Settings entry (2026-11-05),
           rather than the update-action glyph. dynamix's
           process_icon() renders a .png Icon as <img> and looks for it at
           <root>/images/<icon> then <root>/<icon>, so the value names the file
           the payload ships at the plugin root — the same one the Plugins row
           resolves to. */
        T::eq('3u.png', $icon, 'the panel icon is the mark itself, named by its payload file');
        T::ok(is_file(dirname(__DIR__) . '/assets/icons/icon-48.png'),
            'and that file ships at the plugin root, the path process_icon() falls to');
    }
}
