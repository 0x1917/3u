<?php
/**
 * CaTemplateTest — the Community Applications files. ca_profile.xml is the
 * repository profile (<CommunityApplications> with a non-empty <Profile>, and
 * either this repository's icon or the shared author icon);
 * 3u.xml is the plugin entry, and it agrees with the manifest it lists. The
 * submission scan reads every XML file in the repository, so no other XML
 * file may look like an app, and no placeholder text may ship.
 */
final class CaTemplateTest {
    private static function root(): string { return dirname(__DIR__); }

    /** The author icon in unraid-templates that the repository profile may use. */
    private const AUTHOR_ICON = 'https://raw.githubusercontent.com/0x1917/unraid-templates/main/icon.png';

    /** Every repository link points at a file this repository has. */
    private static function linksResolve(SimpleXMLElement $x, array $fields, string $file): void {
        $raw = 'https://raw.githubusercontent.com/0x1917/3u/master/';
        foreach ($fields as $f) {
            $url = (string)$x->$f;
            T::ok(str_starts_with($url, $raw), "$file <$f> links into this repository's master branch");
            T::ok(is_file(self::root() . '/' . substr($url, strlen($raw))), "and the file behind $file <$f> exists");
        }
    }

    public static function testTheProfileIsTheRepositoryProfile(): void {
        $ca = @simplexml_load_file(self::root() . '/ca_profile.xml');
        T::ok($ca !== false, 'ca_profile.xml is well-formed XML');
        if ($ca === false) return;
        T::eq('CommunityApplications', $ca->getName(), 'the root element is <CommunityApplications>');
        T::ok(trim((string)$ca->Profile) !== '', '<Profile> is filled in: an empty one blocks submission');
        T::ok(!isset($ca->PluginURL) && !isset($ca->Repository), 'the profile is not an app entry');
        // the profile stands for the author across repositories, so its icon
        // may be the shared author icon in unraid-templates
        if ((string)$ca->Icon === self::AUTHOR_ICON) {
            T::ok(true, 'ca_profile.xml <Icon> is the shared author icon');
        } else {
            self::linksResolve($ca, ['Icon'], 'ca_profile.xml');
        }
    }

    public static function testThePluginEntryMatchesTheManifest(): void {
        $ca = @simplexml_load_file(self::root() . '/3u.xml');
        T::ok($ca !== false, '3u.xml is well-formed XML');
        if ($ca === false) return;
        T::eq('Plugin', $ca->getName(), 'the root element is <Plugin>');
        // the manifest's attributes with its entities expanded, as Unraid reads them
        $plg = simplexml_load_file(self::root() . '/3u.plg', null, LIBXML_NOENT);
        T::eq((string)$plg['pluginURL'], (string)$ca->PluginURL, 'the entry installs the manifest the plugin updates from');
        if (isset($ca->MinVer)) T::eq((string)$plg['min'], (string)$ca->MinVer, 'the same minimum Unraid version');
        T::eq((string)$plg['author'], (string)$ca->PluginAuthor, 'the same author');
        foreach (['Name', 'Support', 'Project', 'Overview', 'Category', 'Icon', 'ReadMe', 'License'] as $f) {
            T::ok(trim((string)$ca->$f) !== '', "<$f> is filled in");
        }
        T::ok(preg_match('/^[A-Za-z]+:[A-Za-z]+$/', (string)$ca->Category) === 1, 'the category reads Group:Sub');
        self::linksResolve($ca, ['Icon', 'ReadMe'], '3u.xml');
    }

    /** The scan reads every tracked XML file: only the two CA files may be XML, and none carries a placeholder. */
    public static function testTheScanSeesOnlyTheRealEntries(): void {
        $tracked = array_filter(explode("\n", (string)shell_exec('git -C ' . escapeshellarg(self::root()) . ' ls-files 2>/dev/null')));
        if ($tracked === []) return; // not a checkout (a release tarball): nothing to scan
        $xml = array_values(array_filter($tracked, fn ($f) => str_ends_with(strtolower($f), '.xml')));
        sort($xml);
        T::eq(['3u.xml', 'ca_profile.xml'], $xml, 'no other XML file for the scan to mistake for an app (fixtures are .txt)');
        foreach ($xml as $f) {
            $body = (string)file_get_contents(self::root() . '/' . $f);
            T::ok(preg_match('/YOUR_[A-Z_]+|example\.(com|org)|PLACEHOLDER|TODO/i', $body) !== 1, "$f carries no placeholder text");
        }
    }
}
