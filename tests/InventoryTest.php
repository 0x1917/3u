<?php
/**
 * InventoryTest — image-key normalization against the OS rule
 * and docker.json ghost-row hygiene.
 *
 * Every vector comes from an on-box runtime probe of the OS's own
 * DockerUtil::ensureImageTag: a single-component reference is an implicit
 * Docker Hub official image and the update-status plane keys it as
 * library/<name>:tag.
 */
final class InventoryTest {
    /** Executor replaying canned [output, exit] responses. */
    private static function fake(array $responses, array &$cmds): callable {
        $cmds = [];
        return function (string $cmd) use (&$cmds, &$responses) {
            $cmds[] = $cmd;
            $r = array_shift($responses);
            return $r === null ? ['', 0] : $r;
        };
    }

    /**
     * One live container, as `docker inspect <id>` reports it. $hostConfig
     * and $networks override the WebUI-resolution facts (network mode,
     * port bindings, container address).
     */
    private static function inspectOne(string $name, string $image, array $labels = [],
                                       array $hostConfig = [], array $networks = []): string {
        return json_encode([[
            'Name' => '/' . $name,
            'Config' => ['Image' => $image, 'Labels' => $labels],
            'State' => ['Running' => true],
            'HostConfig' => $hostConfig ?: ['NetworkMode' => 'bridge', 'PortBindings' => []],
            'NetworkSettings' => ['Networks' => $networks ?: ['bridge' => ['IPAddress' => '']]],
        ]]);
    }

    public static function testImageInfoExtractsTheLocalRepoDigest(): void {
        $cmds = [];
        $ex = self::fake([
            [json_encode([[
                'Id' => 'sha256:24090a423f1f1d8ae8cd9551261ada5c653349fe4093798342704e3461d8ad4c',
                'Created' => '2026-01-01T00:00:00Z',
                'RepoDigests' => ['acme/app@sha256:e2e1b48c832f7705be915873f95de0d5114de573736441d7f2923a8a6293027c'],
                'Config' => ['Labels' => [
                    'org.opencontainers.image.source' => 'https://github.com/acme/app',
                    'org.opencontainers.image.version' => '1.2.3',
                ]],
            ]]), 0],
            [json_encode([[
                'Id' => 'sha256:24090a423f1f1d8ae8cd9551261ada5c653349fe4093798342704e3461d8ad4c',
                'Created' => '2026-01-01T00:00:00Z',
                'RepoDigests' => [],
                'Config' => ['Labels' => []],
            ]]), 0],
        ], $cmds);
        $inv = new Inventory([], $ex);
        T::eq('sha256:e2e1b48c832f7705be915873f95de0d5114de573736441d7f2923a8a6293027c',
            $inv->imageInfo('acme/app:latest')['digest'] ?? null,
            'the local repo digest comes from RepoDigests');
        T::eq(null, $inv->imageInfo('local/built:1')['digest'] ?? null,
            'a locally built image (no RepoDigests) has no digest');
    }

    public static function testNormalizeImageFollowsOsLibraryRule(): void {
        $v = [
            'adminer'                         => ['library/adminer:latest', 'latest', 'docker.io'],
            'adminer:latest'                  => ['library/adminer:latest', 'latest', 'docker.io'],
            'nginx:alpine'                    => ['library/nginx:alpine', 'alpine', 'docker.io'],
            'telegraf-hw:1.40.1'              => ['library/telegraf-hw:1.40.1', '1.40.1', 'docker.io'],
            'mysql:8.0.40'                    => ['library/mysql:8.0.40', '8.0.40', 'docker.io'],
            // multi-component references pass through unchanged
            'valkey/valkey:8'                 => ['valkey/valkey:8', '8', 'docker.io'],
            'ghcr.io/x/y:latest'              => ['ghcr.io/x/y:latest', 'latest', 'ghcr.io'],
            'docker.io/library/redis:8-alpine' => ['docker.io/library/redis:8-alpine', '8-alpine', 'docker.io'],
        ];
        foreach ($v as $ref => $want) {
            T::eq($want, Inventory::normalizeImage($ref), "normalizeImage({$ref})");
        }
        T::eq(['', 'latest', 'docker.io'], Inventory::normalizeImage(''), 'empty ref');
    }

    /** A docker.json base row with no live container is a ghost when the
     *  daemon answered `docker ps -aq` — dropped, never projected as an error. */
    public static function testGhostRowsDroppedWhenDockerAnswers(): void {
        $cmds = [];
        $ex = self::fake([
            ["id1\n", 0],                                   // docker ps -aq
            [self::inspectOne('prowlarr', 'ghcr.io/hotio/prowlarr:latest',
                ['net.unraid.docker.managed' => 'dockerman']), 0],
        ], $cmds);
        $inv = new Inventory(['dockerJson' => __DIR__ . '/fixtures/docker-state-ghost.sample.json'], $ex);
        $rows = $inv->containers();

        T::ok(isset($rows['prowlarr']), 'live container kept');
        T::eq(false, isset($rows['ghost-removed-1']), 'ghost row dropped (absent from docker ps)');
        T::eq(1, count($rows), 'only the live container survives');
        T::eq('ghcr.io/hotio/prowlarr:latest', $rows['prowlarr']['image'], 'multi-component image unchanged');
        T::eq('dockerman', $rows['prowlarr']['manager'], 'manager from the Unraid label');
    }

    /** With the daemon silent the base rows stay: the pipeline stamps them. */
    public static function testGhostRowsKeptWhenDockerSilent(): void {
        $cmds = [];
        $ex = self::fake([['', 1]], $cmds);   // `docker ps -aq` fails ⇒ no answer
        $inv = new Inventory(['dockerJson' => __DIR__ . '/fixtures/docker-state-ghost.sample.json'], $ex);
        $rows = $inv->containers();

        T::ok(isset($rows['ghost-removed-1']), 'base row kept while docker is silent');
        T::eq(4, count($rows), 'every docker.json row survives a silent daemon');
        T::eq('none', $rows['ghost-removed-1']['manager'], 'no template ⇒ manager none');
        T::eq('dockerman', $rows['prowlarr']['manager'], 'template fallback ⇒ dockerman');
    }

    /** Single-component live image normalizes to the library/ key. */
    public static function testLiveSingleComponentImageGetsLibraryKey(): void {
        $cmds = [];
        $ex = self::fake([
            ["id1\n", 0],
            [self::inspectOne('adminer', 'adminer', ['net.unraid.docker.managed' => 'dockerman']), 0],
        ], $cmds);
        $inv = new Inventory(['dockerJson' => __DIR__ . '/fixtures/docker-state-ghost.sample.json'], $ex);
        $rows = $inv->containers();

        T::eq('library/adminer:latest', $rows['adminer']['image'], 'adminer ⇒ library/adminer:latest');
        T::eq('latest', $rows['adminer']['tag'], 'implicit :latest tag');
        T::eq(false, isset($rows['ghost-removed-1']), 'ghosts dropped in the same pass');
    }

    /** One `docker inspect` response over a batch of ids: the single-container
     *  bodies joined into one JSON array, as the daemon reports them. */
    private static function inspectBatch(array $entries): string {
        return '[' . implode(',', array_map(fn ($s) => substr($s, 1, -1), $entries)) . ']';
    }

    /** The acceptance vectors against the pure expander: [IP] and [PORT:n]
     *  resolve like the OS docker page links them, an absolute URL passes
     *  through, unresolvable cases suppress the link. */
    public static function testExpandWebuiVectors(): void {
        $bridge = ['network' => 'bridge', 'bindings' => ['8000' => '8993'], 'ip' => null];
        T::eq('http://192.0.2.10:8993',
            Inventory::expandWebui('http://[IP]:[PORT:8000]', $bridge, '192.0.2.10'),
            'http://[IP]:[PORT:8000] → server address + published port');
        T::eq('https://192.0.2.10:8443',
            Inventory::expandWebui('https://[IP]:[PORT:8443]', $bridge, '192.0.2.10'),
            'https://[IP]:[PORT:8443] → port without a binding keeps the template port');
        T::eq('http://192.0.2.10:8993/',
            Inventory::expandWebui('http://[IP]:[PORT:8000]/', $bridge, '192.0.2.10'),
            'trailing slash survives the expansion');
        T::eq('http://192.0.2.10:13378/',
            Inventory::expandWebui('http://192.0.2.10:13378/', $bridge, '192.0.2.10'),
            'already-absolute URL unchanged');
        T::eq(null, Inventory::expandWebui('http://[IP]:[PORT:8000]', null, '192.0.2.10'),
            'no inspect facts → suppressed');
        T::eq(null, Inventory::expandWebui('http://[IP]:[PORT:8000]',
            ['network' => 'bridge', 'bindings' => [], 'ip' => null], null),
            'no resolvable address → suppressed');
        $vlan = ['network' => 'macnet0', 'bindings' => [], 'ip' => '192.0.2.50'];
        T::eq('http://192.0.2.50:8096',
            Inventory::expandWebui('http://[IP]:[PORT:8096]', $vlan, '192.0.2.10'),
            'vlan container links its own address, template port');
    }

    /** Full containers() pass with live docker state: the template WebUI
     *  placeholders expand before the value reaches the projection — vectors
     *  from the live rows that motivated the fix (the template port can be
     *  remapped, e.g. [PORT:8000] published on host port 8993). */
    public static function testWebuiPlaceholdersExpandedLikeTheOs(): void {
        $dm = ['net.unraid.docker.managed' => 'dockerman'];
        $bind = fn (string $p, string $h) => ['NetworkMode' => 'bridge',
            'PortBindings' => ["$p/tcp" => [['HostIp' => '', 'HostPort' => $h]]]];
        $cmds = [];
        $ex = self::fake([
            ["id1\n", 0],                                        // docker ps -aq
            [self::inspectBatch([
                self::inspectOne('a-eye', 'ghcr.io/example/a-eye:latest', $dm, $bind('8000', '8993')),
                self::inspectOne('audiobookshelf', 'ghcr.io/example/audiobookshelf:latest', $dm, $bind('13378', '13378')),
                self::inspectOne('crafty', 'craftycontroller/crafty:latest', $dm, $bind('8443', '8443')),
                self::inspectOne('frigate', 'ghcr.io/example/frigate:latest', $dm, $bind('8971', '5318')),
                self::inspectOne('homarr', 'ghcr.io/example/homarr:latest', $dm,
                    ['NetworkMode' => 'host', 'PortBindings' => []]),
                self::inspectOne('peer', 'example/peer:latest', [],
                    ['NetworkMode' => 'container:abc123', 'PortBindings' => []]),
                self::inspectOne('vllm', 'vllm/vllm-openai:latest', $dm, $bind('8000', '11435')),
                self::inspectOne('websrv', 'example/websrv:latest', $dm, $bind('8000', '8993')),
            ]), 0],
            ["br0            UP             192.0.2.10/24\n", 0], // ip -br -4 addr show <lan>
        ], $cmds);
        /* the LAN interface the probe looks for, independent of the host's own NIC names */
        $net = threeu_tmpdir('sysnet');
        mkdir($net . '/br0');
        file_put_contents($net . '/br0/carrier', "1\n");
        $inv = new Inventory(['dockerJson' => __DIR__ . '/fixtures/docker-state-webui.sample.json',
                              'sysNet' => $net], $ex);
        $rows = $inv->containers();

        T::eq('http://192.0.2.10:8993', $rows['a-eye']['webui'], '[IP]+[PORT:8000] → server address + published port');
        T::eq('http://192.0.2.10:13378', $rows['audiobookshelf']['webui'], 'already-absolute URL unchanged');
        T::eq('https://192.0.2.10:8443', $rows['crafty']['webui'], 'identity mapping keeps scheme and port');
        T::eq('http://192.0.2.10:5318', $rows['frigate']['webui'], 'remapped container port resolves to the host port');
        T::eq('http://192.0.2.10:7575', $rows['homarr']['webui'], 'host network → template port on the server address');
        T::eq(null, $rows['peer']['webui'], 'container: network peer → link suppressed');
        T::eq('http://192.0.2.10:11435/', $rows['vllm']['webui'], 'trailing slash survives the expansion');
        T::eq(null, $rows['websrv']['webui'], 'unknown token left → link suppressed');
        T::eq(1, count(array_filter($cmds, fn ($c) => str_starts_with($c, 'ip '))),
            'one server-address probe serves every placeholder row');
        threeu_rrmdir($net);
    }

    /** With the daemon silent there are no inspect facts: a placeholder link
     *  is suppressed, an absolute one passes through untouched. */
    public static function testWebuiPlaceholdersSuppressedWhenDockerSilent(): void {
        $cmds = [];
        $ex = self::fake([['', 1]], $cmds);   // `docker ps -aq` fails ⇒ no answer
        $inv = new Inventory(['dockerJson' => __DIR__ . '/fixtures/docker-state-webui.sample.json'], $ex);
        $rows = $inv->containers();

        T::eq(null, $rows['a-eye']['webui'], 'placeholder suppressed without inspect facts');
        T::eq('http://192.0.2.10:13378', $rows['audiobookshelf']['webui'], 'absolute URL unchanged');
        T::eq(0, count(array_filter($cmds, fn ($c) => str_starts_with($c, 'ip '))),
            'no server-address probe when nothing can expand');
    }

    /**
     * The row's name is the manifest's, like the OS Plugins page reads it
     *  (plugin('name') ?: basename($file,'.plg')) — the plugin's own identity,
     *  which is also the name of its directory under plugins/. api.php titles
     *  the row from the installed README's heading, falling back to
     *  threeu_pretty_plugin_name of this raw value, and resolves the icon
     *  against this raw value. */
    public static function testPluginRowNameComesFromTheManifest(): void {
        $dir = threeu_tmpdir('plgnames');
        file_put_contents($dir . '/named.thing.plg',
            '<?xml version="1.0"?><PLUGIN name="Named Thing" version="1.0"/>');
        file_put_contents($dir . '/bare.plg', '<?xml version="1.0"?><PLUGIN version="1.0"/>');
        file_put_contents($dir . '/launching.plg',
            '<?xml version="1.0"?><PLUGIN name="Launching" version="1.0" launch="Settings/Thing"/>');
        $rows = (new Inventory(['varLogPlugins' => $dir]))->plugins();

        T::ok(isset($rows['named.thing.plg']), 'rows stay keyed by the .plg file (actions use the id)');
        T::eq('Named Thing', $rows['named.thing.plg']['name'], 'the manifest name is the display name');
        T::eq('bare', $rows['bare.plg']['name'], 'no name attribute → the file name, the OS fallback');
        T::eq('Settings/Thing', $rows['launching.plg']['launch'],
            'the manifest launch page rides the row — the destination the Plugins-page icon opens');
        T::eq(null, $rows['bare.plg']['launch'], 'a manifest with no launch page carries none');
        threeu_rrmdir($dir);
    }

    /**
     * The row subtext's repository link: a manifest URL names <owner>/<repo>
     * whether it is served from raw.githubusercontent.com or github.com. */
    public static function testPluginTitleFromTheInstalledReadme(): void {
        $root = threeu_tmpdir('plgtitles');
        mkdir($root . '/ca.mover.tuning', 0777, true);
        file_put_contents($root . '/ca.mover.tuning/README.md',
            "####CA Mover Tuning###\nA simple plugin to fine-tune the mover\n");
        mkdir($root . '/plain.head', 0777, true);
        file_put_contents($root . '/plain.head/README.md', "# Mover Tuning\r\n\r\nBody\n");
        mkdir($root . '/no.heading', 0777, true);
        file_put_contents($root . '/no.heading/README.md', "Just a paragraph.\n");
        mkdir($root . '/empty', 0777, true);
        file_put_contents($root . '/empty/README.md', '');

        T::eq('CA Mover Tuning', Inventory::pluginTitle('ca.mover.tuning', $root),
            'the OS Plugins page titles a plugin by its README heading — hashes need no trailing space');
        T::eq('Mover Tuning', Inventory::pluginTitle('plain.head', $root),
            'a plain ATX heading is the title, and a CRLF file still reads');
        T::eq(null, Inventory::pluginTitle('no.heading', $root),
            'a README without a heading has no title to take');
        T::eq(null, Inventory::pluginTitle('empty', $root), 'an empty README has none either');
        T::eq(null, Inventory::pluginTitle('not.installed', $root),
            'a plugin with no README has no title');
        T::eq(null, Inventory::pluginTitle('../etc', $root),
            'a name that walks up the tree is refused');
        T::eq('CA Mover Tuning', Inventory::readmeTitle("####CA Mover Tuning###\n"),
            'the heading parse is exposed for a raw document');
        T::eq('Mover Tuning', Inventory::readmeTitle("# **Mover Tuning**\n"),
            'emphasis in the heading is formatting, not part of the name');
        T::eq('Mover Tuning', Inventory::readmeTitle("# [Mover Tuning](https://example.test/)\n"),
            'a heading that is one link reads as its text');
        threeu_rrmdir($root);
    }

    /**
     * The title a plugin row wears in every human-facing surface (the webGUI
     * row, the notification bullets): the README heading first, else the
     * manifest name re-spaced out of dot notation — the raw name is the
     * plugin's identity, never the reader's title. */
    public static function testPluginDisplayNameIsTheUiTitle(): void {
        $root = threeu_tmpdir('plgdisplay');
        mkdir($root . '/ca.mover.tuning', 0777, true);
        file_put_contents($root . '/ca.mover.tuning/README.md',
            "####CA Mover Tuning###\nA simple plugin to fine-tune the mover\n");
        $bare = $root . '/no-such-plugins';

        T::eq('CA Mover Tuning',
            Inventory::pluginDisplayName('ca.mover.tuning.plg', 'ca.mover.tuning', $root),
            'the README heading is the title when the plugin ships one');
        T::eq('Ca Mover Tuning',
            Inventory::pluginDisplayName('ca.mover.tuning.plg', 'ca.mover.tuning', $bare),
            'without one the manifest name is re-spaced, never dot notation');
        T::eq('Named Thing',
            Inventory::pluginDisplayName('named.thing.plg', 'Named Thing', $bare),
            'a manifest name without a separator is already readable and passes through');
        T::eq('bare',
            Inventory::pluginDisplayName('bare.plg', null, $bare),
            'a row with no name at all is titled from its directory');
        threeu_rrmdir($root);
    }

    /**
     * The row subtext's repository link: a manifest URL names <owner>/<repo>
     * whether it is served from raw.githubusercontent.com or github.com. */
    public static function testRepoFromUrlVectors(): void {
        $v = [
            'https://raw.githubusercontent.com/alexphillips-dev/Appdata-Cleanup-Plus/main/plugins/appdata.cleanup.plus.plg'
                => 'https://github.com/alexphillips-dev/Appdata-Cleanup-Plus',
            'https://raw.githubusercontent.com/unraid/dynamix/master/unRAIDServer.plg'
                => 'https://github.com/unraid/dynamix',
            /* the manifest Unraid installs for Fix Common Problems: the row's
               repository button comes from this URL, and the manifest declares
               no `support`, so the repository control is the row's only one */
            'https://raw.githubusercontent.com/unraid/fix.common.problems/master/plugins/fix.common.problems.plg'
                => 'https://github.com/unraid/fix.common.problems',
            'https://github.com/acme/backup-tool/raw/main/scripts/backup-tool.plg'
                => 'https://github.com/acme/backup-tool',
            'https://github.com/jbrodriguez/unbalance/releases/latest/download/unbalance.plg'
                => 'https://github.com/jbrodriguez/unbalance',
        ];
        foreach ($v as $url => $want) T::eq($want, Inventory::repoFromUrl($url), "repoFromUrl({$url})");

        T::eq(null, Inventory::repoFromUrl('https://example.test/thing.plg'), 'a non-GitHub host has no repo');
        T::eq(null, Inventory::repoFromUrl(''), 'no URL → no repo');
        T::eq(null, Inventory::repoFromUrl(null), 'null URL → no repo');
    }

    /**
     * The row's project URL is the template's <Project>, and docker.json is
     *  only the OS's CACHED copy of it: DockerClient::getAllInfo assigns
     *  `$tmp['Project'] = $tmp['Project'] ?? getTemplateValue(...)`, and `??`
     *  skips nothing but null — so a cached empty string is never refreshed,
     *  for the life of the row, however the template changes afterwards. A
     *  row whose cached value is empty therefore reads <Project> out of its
     *  own template file — the same file the changelog path already opens.
     *  Only that one element leaves the XML: a dockerMan template body can
     *  hold cleartext secrets.
     */
    public static function testProjectUrlFallsBackToTheTemplateFile(): void {
        $dir = threeu_tmpdir('tplproject');
        $tpl = fn (string $body) => '<?xml version="1.0"?>' . $body;
        file_put_contents($dir . '/my-with-project.xml', $tpl(
            '<Container><Name>x</Name><Repository>gitea/gitea:latest</Repository>' .
            '<Support>https://forums.example.test/thread</Support>' .
            '<Project>https://github.com/go-gitea/gitea</Project>' .
            '<Config Name="Password" Target="PASSWORD" Mask="true">SUPERSECRETPASSWORD</Config></Container>'));
        file_put_contents($dir . '/my-no-project.xml', $tpl(
            '<Container><Name>y</Name><Repository>nginx:alpine</Repository></Container>'));
        file_put_contents($dir . '/my-blank-project.xml', $tpl(
            '<Container><Project>   </Project></Container>'));
        file_put_contents($dir . '/docker.json', json_encode([
            'declared'        => ['Project' => 'https://github.com/owner/declared',
                                  'template' => $dir . '/my-with-project.xml'],
            'cached-empty'    => ['Project' => '',
                                  'template' => $dir . '/my-with-project.xml'],
            'absent-key'      => ['template' => $dir . '/my-with-project.xml'],
            'no-project'      => ['Project' => '',
                                  'template' => $dir . '/my-no-project.xml'],
            'blank-project'   => ['Project' => '',
                                  'template' => $dir . '/my-blank-project.xml'],
            'gone-template'   => ['Project' => '', 'template' => $dir . '/no-such.xml'],
            'no-template'     => ['Project' => ''],
        ]));
        $cmds = [];
        $ex = self::fake([['', 1]], $cmds);   // `docker ps -aq` fails ⇒ base rows kept
        $rows = (new Inventory(['dockerJson' => $dir . '/docker.json'], $ex))->containers();

        T::eq('https://github.com/owner/declared', $rows['declared']['projectUrl'],
            'a project URL docker.json already holds is kept — the cache wins while it says something');
        T::eq('https://github.com/go-gitea/gitea', $rows['cached-empty']['projectUrl'],
            'a cached empty string falls back to the template file');
        T::eq('https://github.com/go-gitea/gitea', $rows['absent-key']['projectUrl'],
            'a row whose key is absent falls back the same way');
        T::eq(null, $rows['no-project']['projectUrl'],
            'a template that declares no <Project> leaves the row without one — nothing is invented');
        T::eq(null, $rows['blank-project']['projectUrl'], 'a blank <Project> is not a project URL');
        T::eq(null, $rows['gone-template']['projectUrl'], 'a template path that no longer exists resolves nothing');
        T::eq(null, $rows['no-template']['projectUrl'], 'a row with no template reads nothing');
        threeu_rrmdir($dir);
    }

    /**
     * A template link the OS's docker.json lost is corroborated from the
     * template file itself. docker.json is a cache that is rewritten wholesale
     * by dockerMan and can be written without a container's template, icon or
     * Project (a container recreated between two generations of that file lands
     * thin), which used to make a perfectly managed container read as
     * unmanaged: no template, no icon, no changelog source. The template file
     * is the durable record; only its <Project>, <Icon> and <WebUI> are read,
     * never the body.
     */
    public static function testMissingTemplateLinkIsCorroboratedFromDisk(): void {
        $dir = threeu_tmpdir('tplcorroborate');
        @mkdir($dir . '/images', 0777, true);
        file_put_contents($dir . '/images/kept-icon.png', 'png');
        $tpl = fn (string $body) => '<?xml version="1.0"?>' . $body;
        file_put_contents($dir . '/my-on-disk.xml', $tpl(
            '<Container><Name>on-disk</Name><Repository>ghcr.io/acme/thing:latest</Repository>' .
            '<Project>https://github.com/acme/thing</Project>' .
            '<Icon>https://example.test/thing.png</Icon>' .
            '<WebUI>http://10.0.0.5:8080</WebUI>' .
            '<Config Name="Password" Target="PASSWORD" Mask="true">SUPERSECRETPASSWORD</Config></Container>'));
        file_put_contents($dir . '/my-kept.xml', $tpl(
            '<Container><Repository>ghcr.io/acme/kept:latest</Repository>' .
            '<Icon>https://example.test/kept.png</Icon></Container>'));
        file_put_contents($dir . '/my-no-icon.xml', $tpl(
            '<Container><Repository>ghcr.io/acme/plain:latest</Repository></Container>'));
        file_put_contents($dir . '/docker.json', json_encode([
            /* the OS's cache wrote all three rows thin */
            'on-disk'   => ['running' => true],
            'kept'      => ['running' => true],
            'no-icon'   => ['running' => true],
            'no-file'   => ['running' => true],
        ]));
        $cmds = [];
        $ex = self::fake([['', 1]], $cmds);   // docker silent ⇒ base rows kept
        $rows = (new Inventory(['dockerJson' => $dir . '/docker.json',
                                'templatesUser' => $dir], $ex))->containers();

        T::eq($dir . '/my-on-disk.xml', $rows['on-disk']['template'],
            'the template path comes back from the file on disk');
        T::eq(true, $rows['on-disk']['hasTemplate'], 'and the row reads as template-managed again');
        T::eq('dockerman', $rows['on-disk']['manager'], 'so its manager is dockerman, not none');
        T::eq('https://github.com/acme/thing', $rows['on-disk']['projectUrl'],
            'the Project the cache lost comes from the template');
        T::eq('https://example.test/thing.png', $rows['on-disk']['icon'],
            'the Icon the cache lost comes from the template');
        T::eq('http://10.0.0.5:8080', $rows['on-disk']['webui'],
            'the WebUI the cache lost comes from the template');
        T::eq($dir . '/images/kept-icon.png', $rows['kept']['icon'],
            'a cached icon image on disk wins over the template Icon, as the Docker page draws it');
        T::eq(null, $rows['no-icon']['icon'], 'a template that declares no Icon leaves the row without one');
        T::eq(null, $rows['no-file']['template'], 'no file on disk ⇒ nothing is invented');
        T::eq(false, $rows['no-file']['hasTemplate'], 'and the row stays template-less');
        T::eq('none', $rows['no-file']['manager'], 'a container nothing claims stays unmanaged');
        /* the body never reaches the row */
        T::eq(false, str_contains(json_encode($rows), 'SUPERSECRETPASSWORD'),
            'no template body — and no secret in it — is carried on a row');
        threeu_rrmdir($dir);
    }

    /**
     * Plugin icon resolution, mirrored from the OS Plugins page
     * (ShowPlugins.php + PluginHelpers::icon) against a scratch plugins root:
     * the vector that motivated the fix is Appdata Cleanup Plus, whose
     * manifest names `appdata.cleanup.plus.png` — a file in the plugin's own
     * images/ directory, not a glyph name.
     */
    public static function testPluginIconResolution(): void {
        $root = threeu_tmpdir('plgroot');
        $ship = function (string $plugin, string $file) use ($root): void {
            @mkdir($root . '/' . $plugin . '/images', 0777, true);
            file_put_contents($root . '/' . $plugin . '/images/' . $file, 'png');
        };
        $ship('appdata.cleanup.plus', 'appdata.cleanup.plus.png');
        $ship('user.scripts.enhanced', 'icon.png');
        $ship('dynamix.system.temp', 'dynamix.system.temp.png');
        $ship('ca.turbo', 'ca.png');
        @mkdir($root . '/unbalanced', 0777, true);
        file_put_contents($root . '/unbalanced/unbalanced.png', 'png');

        T::eq('/plugins/appdata.cleanup.plus/images/appdata.cleanup.plus.png',
            Inventory::pluginIcon('appdata.cleanup.plus.png', 'appdata.cleanup.plus', $root),
            'a .png manifest icon resolves to the plugin\'s own images/ file');
        T::eq('/plugins/user.scripts.enhanced/images/icon.png',
            Inventory::pluginIcon('images/icon.png', 'user.scripts.enhanced', $root),
            'a png with a directory part resolves in the plugin root');
        T::eq('/plugins/dynamix.system.temp/images/dynamix.system.temp.png',
            Inventory::pluginIcon(null, 'dynamix.system.temp', $root),
            'no icon attribute → images/<name>.png');
        T::eq('/plugins/unbalanced/unbalanced.png',
            Inventory::pluginIcon('', 'unbalanced', $root),
            'no icon attribute → <name>.png in the plugin root');
        T::eq('/plugins/ca.turbo/images/ca.png',
            Inventory::pluginIcon(null, 'ca.turbo', $root),
            'no icon attribute → images/<first token>.png');
        T::eq(null, Inventory::pluginIcon(null, 'dlandon.cache.dirs', $root),
            'nothing on disk → null (the GUI paints its own generic glyph)');
        T::eq(null, Inventory::pluginIcon('missing.png', 'unbalanced', $root),
            'a .png the plugin does not ship resolves to null');
        T::eq(null, Inventory::pluginIcon('../../etc/passwd.png', 'unbalanced', $root),
            'a walking path is refused');
        T::eq('wrench', Inventory::pluginIcon('wrench', 'ca.mover.tuning', $root),
            'a Font Awesome name passes through');
        T::eq('fa-refresh', Inventory::pluginIcon('fa-refresh', 'ca.update.applications', $root),
            'an explicit fa- name keeps its prefix');
        T::eq('icon-preclear', Inventory::pluginIcon('icon-preclear', 'unassigned.devices.preclear', $root),
            'an icon- name addresses the Unraid icon font');
        threeu_rrmdir($root);
    }

    /** The existence probe: one docker ps list call, no inspect; a failed
     *  daemon is null (cannot disprove); varLogPlugins globs .plg names. */
    public static function testLiveExistenceProbes(): void {
        $cmds = [];
        $ex = self::fake([["alpha\nbeta\n", 0]], $cmds);
        $names = (new Inventory([], $ex))->liveContainerNames();
        T::eq(['alpha', 'beta'], $names, 'docker ps names are parsed one per line');
        T::ok(str_contains($cmds[0] ?? '', 'docker ps -a --format'),
            'the probe is one docker ps list call');
        T::ok(!str_contains($cmds[0] ?? '', 'inspect'),
            'the probe never calls docker inspect');

        $cmds = [];
        $ex = self::fake([['', 1]], $cmds);
        T::eq(null, (new Inventory([], $ex))->liveContainerNames(),
            'a silent daemon returns null, never an empty list');

        $dir = threeu_tmpdir('live');
        touch($dir . '/alpha.plg');
        touch($dir . '/beta.plg');
        touch($dir . '/notes.txt');
        $inv = new Inventory(['varLogPlugins' => $dir]);
        $ids = $inv->livePluginIds();
        sort($ids);
        T::eq(['alpha.plg', 'beta.plg'], $ids, 'only .plg files list as installed plugins');
        T::eq(null, (new Inventory(['varLogPlugins' => $dir . '/missing']))->livePluginIds(),
            'a missing varlog directory returns null (cannot disprove)');
        threeu_rrmdir($dir);

        // the pure drop helper keeps all rows when the probe could not answer
        $rows = ['a' => ['x' => 1], 'b' => ['x' => 2]];
        T::eq(['a' => ['x' => 1]], threeu_drop_removed($rows, ['a']),
            'rows absent from the live list are dropped');
        T::eq($rows, threeu_drop_removed($rows, null),
            'a null live list keeps every row');
        T::eq([], threeu_drop_removed($rows, []),
            'an empty live answer drops every row');
    }
}
