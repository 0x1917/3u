<?php
/**
 * CaTemplateTest — ca_profile.xml, the Community Applications listing, agrees with
 * the manifest it lists: the same pluginURL (and minimum Unraid version, when listed), and
 * every repository link it carries points at a file the repository has.
 */
final class CaTemplateTest {
    public static function testTheListingMatchesTheManifest(): void {
        $root = dirname(__DIR__);
        $ca = @simplexml_load_file($root . '/ca_profile.xml');
        T::ok($ca !== false, 'ca_profile.xml is well-formed XML');
        if ($ca === false) return;
        T::eq('Plugin', $ca->getName(), 'the root element is <Plugin>');

        // the manifest's attributes with its entities expanded, as Unraid reads them
        $plg = simplexml_load_file($root . '/3u.plg', null, LIBXML_NOENT);
        T::eq((string)$plg['pluginURL'], (string)$ca->PluginURL, 'the listing installs the manifest the plugin updates from');
        if (isset($ca->MinVer)) T::eq((string)$plg['min'], (string)$ca->MinVer, 'the same minimum Unraid version');
        T::eq((string)$plg['author'], (string)$ca->PluginAuthor, 'the same author');

        foreach (['Name', 'Support', 'Project', 'Profile', 'Overview', 'Category', 'Icon', 'ReadMe', 'License'] as $f) {
            T::ok(trim((string)$ca->$f) !== '', "<$f> is filled in");
        }
        T::ok(preg_match('/^[A-Za-z]+:[A-Za-z]+$/', (string)$ca->Category) === 1, 'the category reads Group:Sub');

        $raw = 'https://raw.githubusercontent.com/0x1917/3u/master/';
        foreach (['Icon', 'ReadMe'] as $f) {
            $url = (string)$ca->$f;
            T::ok(str_starts_with($url, $raw), "<$f> links into this repository's master branch");
            T::ok(is_file($root . '/' . substr($url, strlen($raw))), "and the file behind <$f> exists");
        }
    }
}
