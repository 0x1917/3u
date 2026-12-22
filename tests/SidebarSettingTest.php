<?php
/**
 * SidebarSettingTest — the optional 3U icon in the Unraid sidebar.
 *
 * Two conditional pages carry it:
 *  - ThreeUNav.page is the Tasks entry (the primary sidebar navigation list,
 *    Tasks:86 after ImpactGuard at 85 and before Tools at 90); it redirects to
 *    the tabbed /ThreeU page.
 *  - ThreeUSidebar.page is a head-only Buttons asset page: it paints the 3U
 *    icon on that entry, and the entry's click opens /ThreeU directly.
 * Both check settings.json's sidebar.enabled and stay hidden when it is false,
 * while a missing key keeps the shipped default (on).
 */
final class SidebarSettingTest {

    private const COND = "((json_decode((string)@file_get_contents('/boot/config/plugins/3u/settings.json'), true)['sidebar']['enabled'] ?? null) !== false)";

    /** The shipped default is on and validates. */
    public static function testDefaultIsOn(): void {
        $d = threeu_json_read(dirname(__DIR__) . '/source/default-settings.json');
        T::eq(true, $d['sidebar']['enabled'] ?? null, 'sidebar.enabled defaults to true');
        $v = Config::validate($d);
        T::eq([], $v['errors'], 'the defaults validate with the sidebar section');
        $bad = $d;
        $bad['sidebar']['enabled'] = 'yes';
        T::eq(['sidebar.enabled' => 'must be boolean'], Config::validate($bad)['errors'],
            'a non-boolean sidebar.enabled is refused');
    }

    /** The Tasks entry sits between ImpactGuard and Tools and redirects to /ThreeU. */
    public static function testNavEntry(): void {
        $file = dirname(__DIR__) . '/source/pages/ThreeUNav.page';
        T::ok(is_file($file), 'the sidebar nav page ships');
        [$header, $body] = explode("\n---\n", (string)file_get_contents($file), 2);
        $page = @parse_ini_string($header);
        T::ok(is_array($page), 'the page header parses');
        T::eq('Tasks:86', $page['Menu'] ?? null, 'it is a primary sidebar Tasks entry after ImpactGuard at 85');
        T::eq('3U', $page['Name'] ?? null, 'its label is 3U');
        T::eq('3U', $page['Title'] ?? null, 'its title is 3U');
        T::eq(self::COND, $page['Cond'] ?? null, 'Cond hides it only when sidebar.enabled is false');
        T::ok(str_contains($body, "header('Location: /ThreeU')")
            && str_contains($body, "location.replace('/ThreeU')"),
            'it redirects to the real /ThreeU page');
    }

    /** The head asset page paints the 3U icon and wires the entry to /ThreeU. */
    public static function testSidebarAssets(): void {
        $file = dirname(__DIR__) . '/source/pages/ThreeUSidebar.page';
        T::ok(is_file($file), 'the sidebar asset page ships');
        [$header, $body] = explode("\n---\n", (string)file_get_contents($file), 2);
        $page = @parse_ini_string($header);
        T::ok(is_array($page), 'the page header parses');
        T::eq('Buttons', $page['Menu'] ?? null, 'it is a head-only Buttons asset page');
        T::eq('3u-navigation-assets', $page['Link'] ?? null, 'with a Link so it renders no utility button');
        T::eq(self::COND, $page['Cond'] ?? null, 'Cond follows sidebar.enabled');
        T::ok(str_contains($body, "#menu .nav-item a[href^='/ThreeU']:before")
            && str_contains($body, "url('/plugins/3u/3u.png')")
            && str_contains($body, 'background-color: currentColor')
            && str_contains($body, '-webkit-mask: url'),
            'it paints the 3U icon on the Tasks entry in the link colour');
        T::ok(str_contains($body, "a.attr('href', '/ThreeU')"), 'and points the entry click at /ThreeU');
    }
}
