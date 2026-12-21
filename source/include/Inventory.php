<?php
/**
 * 3U — Inventory: plugins from /var/log/plugins, containers from the dockerman
 * docker.json, enriched with the docker CLI when docker is up.
 */
final class Inventory {
    private array $paths;
    /** @var ?callable fn(string $cmd): array{0:string output,1:int exit}|null */
    private $executor;
    /** @var array<string,array> per-run docker image inspect cache */
    private array $imageCache = [];
    /** True when `docker ps -aq` answered. */
    private bool $dockerListed = false;
    /** At most one `ip` probe per run. */
    private bool $hostProbed = false;
    /** @var ?string cached server address (null once probed and unresolved) */
    private ?string $hostAddr = null;

    public function __construct(array $pathOverrides = [], ?callable $executor = null) {
        $this->paths = threeu_paths($pathOverrides);
        $this->executor = $executor;
    }

    private function run(string $cmd): array {
        if ($this->executor !== null) return ($this->executor)($cmd);
        $out = [];
        $code = 0;
        @exec($cmd . ' 2>/dev/null', $out, $code);
        return [implode("\n", $out), $code];
    }

    /** Installed plugins keyed by id (<name>.plg), the OS's unRAIDServer.plg excluded. */
    public function plugins(): array {
        $rows = [];
        foreach (glob(rtrim($this->paths['varLogPlugins'], '/') . '/*.plg') ?: [] as $file) {
            $id = basename($file);
            if ($id === 'unRAIDServer.plg' || str_starts_with($id, 'unRAIDServer-')) continue;
            $attrs = self::plgAttrs($file);
            // the manifest name, as the OS Plugins page uses it
            $name = (string)($attrs['name'] ?? basename($file, '.plg'));
            $row = [
                'id' => $id,
                'name' => $name,
                'author' => $attrs['author'] ?? null,
                'installedVersion' => $attrs['version'] ?? null,
                'pluginURL' => $attrs['pluginURL'] ?? null,
                'min' => $attrs['min'] ?? null,
                'launch' => $attrs['launch'] ?? null,
                'category' => $attrs['category'] ?? null,
                'icon' => $attrs['icon'] ?? null,
                'supportUrl' => $attrs['support'] ?? null,
                'repoUrl' => self::repoFromUrl($attrs['pluginURL'] ?? null),
                'error' => $attrs === null ? 'plg-parse' : null,
            ];
            $rows[$id] = $row;
        }
        ksort($rows, SORT_NATURAL | SORT_FLAG_CASE);
        return $rows;
    }

    /**
     * A .plg manifest's attributes plus its full <CHANGES> text.
     * @return array|null name,version,author,pluginURL,min,max,launch,icon,support,category,changes
     */
    public static function plgAttrs(string $file): ?array {
        if (!is_file($file)) return null;
        $raw = @file_get_contents($file);
        if ($raw === false) return null;
        return self::plgAttrsFromString($raw);
    }

    public static function plgAttrsFromString(string $raw): ?array {
        $prev = libxml_use_internal_errors(true);
        $xml = simplexml_load_string($raw);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        if ($xml === false || $xml->getName() !== 'PLUGIN') return null;
        $attrs = [];
        foreach (['name', 'version', 'author', 'pluginURL', 'min', 'max',
                  'launch', 'icon', 'support', 'category'] as $k) {
            $v = $xml[$k];
            $attrs[$k] = ($v !== null && (string)$v !== '') ? (string)$v : null;
        }
        $attrs['changes'] = isset($xml->CHANGES) ? trim((string)$xml->CHANGES) : null;
        return $attrs;
    }

    /** The GitHub repo a pluginURL names (raw.githubusercontent.com or github.com), or null. */
    public static function repoFromUrl(?string $url): ?string {
        if (!$url) return null;
        $pattern = '#^https?://(?:raw\.githubusercontent\.com|github\.com)/([A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+)#';
        if (preg_match($pattern, $url, $m)) return 'https://github.com/' . $m[1];
        // Codeberg serves raw files and release assets under the repo's own path
        if (preg_match('#^https?://codeberg\.org/([A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+)#', $url, $m)) {
            return 'https://codeberg.org/' . $m[1];
        }
        return null;
    }

    /**
     * A plugin row's icon, resolved as the OS Plugins page does: a `*.png` (or no
     * attribute: <name>.png, then the name's first token) is artwork under
     * plugins/<name>/images/ or plugins/<name>/; anything else is a glyph class.
     * @return string|null an image web path, a glyph class, or null
     */
    public static function pluginIcon(?string $icon, string $name, string $pluginsRoot): ?string {
        $name = trim($name);
        if ($name === '' || str_contains($name, '..') || str_contains($name, '/')) return null;
        $icon = trim((string)$icon);
        if ($icon === '') {
            $token = (string)(preg_split('#[._\-\s]#', $name)[0] ?? '');
            return self::pluginArt($name, array_unique([$name . '.png', $token . '.png']), $pluginsRoot);
        }
        if (str_ends_with($icon, '.png')) return self::pluginArt($name, [$icon], $pluginsRoot);
        return $icon;
    }

    /** The first of $files under images/, then the plugin root, as a web path; no path walking. */
    private static function pluginArt(string $name, array $files, string $pluginsRoot): ?string {
        $base = rtrim($pluginsRoot, '/') . '/' . $name;
        foreach ($files as $file) {
            if ($file === '' || str_contains((string)$file, '..')) continue;
            foreach (['/images/', '/'] as $dir) {
                if (is_file($base . $dir . $file)) return '/plugins/' . $name . $dir . $file;
            }
        }
        return null;
    }

    /**
     * The first heading of plugins/<name>/README.md, which the OS Plugins page
     * prints as the row ("CA Mover Tuning"), or null.
     * @param string $name the plugin's directory name
     */
    public static function pluginTitle(?string $name, string $pluginsRoot): ?string {
        $name = trim((string)$name);
        if ($name === '' || str_contains($name, '..') || str_contains($name, '/')) return null;
        $file = rtrim($pluginsRoot, '/') . '/' . $name . '/README.md';
        if (!is_file($file)) return null;
        $raw = @file_get_contents($file);
        return $raw === false ? null : self::readmeTitle($raw);
    }

    /** The first ATX heading, unwrapped as the OS renders it; the OS also accepts `####Title`. */
    public static function readmeTitle(string $raw): ?string {
        foreach (preg_split('/\R/', $raw) ?: [] as $line) {
            if (!preg_match('/^#{1,6}[ \t]*([^#\s].*?)[ \t]*#*$/', trim($line), $m)) continue;
            $title = trim((string)preg_replace('/\*\*(.+?)\*\*/', '$1', $m[1]));
            $title = trim((string)preg_replace('/^\[([^\]]+)\]\([^)]*\)$/', '$1', $title));
            if ($title !== '') return $title;
        }
        return null;
    }

    /**
     * A plugin's title for every surface: its README heading, else the manifest
     * name re-spaced, never dot notation. Resolves against the .plg stem.
     */
    public static function pluginDisplayName(string $id, ?string $rawName, string $pluginsRoot): string {
        $dir = basename($id, '.plg');
        return self::pluginTitle($dir, $pluginsRoot)
            ?? threeu_pretty_plugin_name((string)($rawName ?? $dir));
    }

    /**
     * Containers keyed by name: docker.json rows enriched by docker inspect. A
     * docker.json row with no live container is dropped once `docker ps -aq`
     * answered, kept while it did not.
     */
    public function containers(): array {
        $dockerJson = threeu_json_read($this->paths['dockerJson']) ?? [];
        $rows = [];
        foreach ($dockerJson as $name => $info) {
            if (!is_array($info)) continue;
            $rows[(string)$name] = [
                'name' => (string)$name,
                'running' => (bool)($info['running'] ?? false),
                'webui' => ($info['url'] ?? '') !== '' ? (string)$info['url'] : null,
                'icon' => ($info['icon'] ?? '') !== '' ? (string)$info['icon'] : null,
                'supportUrl' => ($info['Support'] ?? '') !== '' ? (string)$info['Support'] : null,
                'projectUrl' => ($info['Project'] ?? '') !== '' ? (string)$info['Project'] : null,
                'template' => ($info['template'] ?? '') !== '' ? (string)$info['template'] : null,
                'image' => null, 'tag' => null, 'registry' => null,
                'manager' => null, 'hasTemplate' => ($info['template'] ?? '') !== '',
                'labels' => null, 'localCreated' => null, 'imageSourceRepo' => null,
                'imageVersion' => null,
            ];
        }

        $inspect = $this->dockerInspectAll();
        $inspectByName = [];
        foreach ($inspect as $ct) {
            $name = $ct['name'];
            $inspectByName[$name] = $ct;
            $r = $rows[$name] ?? [
                'name' => $name, 'running' => false, 'webui' => null, 'icon' => null,
                'supportUrl' => null, 'projectUrl' => null, 'template' => null,
                'image' => null, 'tag' => null, 'registry' => null, 'manager' => null,
                'hasTemplate' => false, 'labels' => null, 'localCreated' => null,
                'imageSourceRepo' => null, 'imageVersion' => null,
            ];
            [$image, $tag, $registry] = self::normalizeImage($ct['image']);
            $r['image'] = $image; $r['tag'] = $tag; $r['registry'] = $registry;
            $r['running'] = $ct['running'];
            $r['manager'] = $ct['manager'];
            $r['labels'] = $ct['labels'];
            $rows[$name] = $r;
        }

        // a docker.json row with no live container is a removed one
        if ($this->dockerListed) {
            $live = [];
            foreach ($inspect as $ct) { $live[$ct['name']] = true; }
            foreach ($rows as $name => $_) {
                if (!isset($live[$name])) unset($rows[$name]);
            }
        }

        /* docker.json can lose a container's template link (recreated between two
           writes of it), so a thin row is corroborated from templates-user/my-<name>.xml.
           Only Icon and WebUI are read, never the body: a template can hold secrets. */
        foreach ($rows as &$r) {
            if ($r['template'] !== null) continue;
            $file = rtrim($this->paths['templatesUser'], '/') . '/my-' . $r['name'] . '.xml';
            if (!is_file($file)) continue;
            $r['template'] = $file;
            $r['hasTemplate'] = true;
            if ($r['icon'] === null) {
                // the OS's cached icon first, then the template's <Icon>
                $icon = dirname($this->paths['dockerJson']) . '/images/' . $r['name'] . '-icon.png';
                $r['icon'] = is_file($icon)
                    ? str_replace('/usr/local/emhttp', '', $icon)
                    : self::templateValue($file, 'Icon');
            }
            if ($r['webui'] === null) $r['webui'] = self::templateValue($file, 'WebUI');
        }
        unset($r);

        // with docker down: the template field is only ever set for dockerman containers
        foreach ($rows as &$r) {
            if ($r['manager'] === null) $r['manager'] = $r['hasTemplate'] ? 'dockerman' : 'none';
            $r['hasTemplate'] = (bool)$r['hasTemplate'];
        }
        unset($r);

        // docker.json keeps the WebUI's placeholders: expand them, or drop the link
        foreach ($rows as &$r) {
            if ($r['webui'] !== null && str_contains($r['webui'], '[')) {
                $ct = $inspectByName[$r['name']] ?? null;
                $r['webui'] = $ct !== null
                    ? self::expandWebui($r['webui'], $ct, $this->hostAddress()) : null;
            }
        }
        unset($r);

        /* an empty cached Project sticks for the life of the row (the OS assigns it
           with ??), so read <Project> from the template then */
        foreach ($rows as &$r) {
            if ($r['projectUrl'] !== null || $r['template'] === null) continue;
            $r['projectUrl'] = self::templateProject($r['template']);
        }
        unset($r);

        ksort($rows, SORT_NATURAL | SORT_FLAG_CASE);
        return $rows;
    }

    /** One trimmed element of a dockerMan template, or null. The body is never cached or logged: it can hold secrets. */
    public static function templateValue(string $file, string $element): ?string {
        if (!is_file($file)) return null;
        $raw = @file_get_contents($file);
        if ($raw === false) return null;
        $prev = libxml_use_internal_errors(true);
        $xml = simplexml_load_string($raw);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        if ($xml === false || !isset($xml->{$element})) return null;
        $v = trim((string)$xml->{$element});
        return $v !== '' ? $v : null;
    }

    public static function templateProject(string $file): ?string {
        return self::templateValue($file, 'Project');
    }

    /** The tag a dockerman template declares (its <Repository>), or null. */
    public static function templateTag(?string $file): ?string {
        if ($file === null || $file === '') return null;
        $repo = self::templateValue($file, 'Repository');
        if ($repo === null) return null;
        [, $tag] = self::normalizeImage($repo);
        return $tag === '' ? null : $tag;
    }

    /**
     * Expand [IP] and [PORT:n] as the OS docker page does: the server address for
     * host-network and port-mapped containers, the container's own otherwise.
     * Null when a token is left or no address resolves.
     * @param array|null $ct live inspect facts (network, bindings, ip)
     */
    public static function expandWebui(?string $webui, ?array $ct, ?string $hostAddr): ?string {
        if ($webui === null || $webui === '' || !str_contains($webui, '[')) return $webui;
        if ($ct === null) return null;
        $network = (string)($ct['network'] ?? '');
        if (str_starts_with($network, 'container:')) return null; // OS clears the URL for a net peer
        $bindings = (array)($ct['bindings'] ?? []);
        $addr = ($network === 'host' || $bindings) ? $hostAddr : ($ct['ip'] ?? null);
        if (!$addr) return null;
        $url = str_replace('[IP]', $addr, $webui);
        $url = preg_replace_callback('/\[PORT:(\d{1,5})\]/',
            fn ($m) => $bindings[$m[1]] ?? $m[1], $url);
        return str_contains($url, '[') ? null : $url;
    }

    /** The server address the webGUI links WebUIs with (DockerUtil::host): the first of br0, bond0, eth0, wlan0, its first global IPv4. */
    private function hostAddress(): ?string {
        if ($this->hostProbed) return $this->hostAddr;
        $this->hostProbed = true;
        $this->hostAddr = null;
        $sysNet = rtrim($this->paths['sysNet'], '/');
        $port = '';
        foreach (['br0', 'bond0', 'eth0', 'wlan0'] as $p) {
            if (file_exists("$sysNet/$p")) { $port = $p; break; }
        }
        if ($port !== '') {
            if ((int)trim((string)@file_get_contents("$sysNet/$port/carrier")) !== 1
                && file_exists("$sysNet/wlan0")) $port = 'wlan0';
            [$out] = $this->run('ip -br -4 addr show ' . escapeshellarg($port) . ' scope global');
            // `ip -br` columns: IFACE STATE ADDRESS/prefix
            $cols = preg_split('/\s+/', trim(strtok((string)$out, "\n") ?: ''));
            $addr = preg_replace('#/\d+$#', '', $cols[2] ?? '');
            if (filter_var($addr, FILTER_VALIDATE_IP)) $this->hostAddr = $addr;
        }
        return $this->hostAddr;
    }

    /**
     * Installed plugin ids (/var/log/plugins/*.plg basenames), or null when the
     * directory cannot be listed. One glob, no manifest parsing: the existence
     * probe behind dropping removed rows.
     * @return string[]|null
     */
    public function livePluginIds(): ?array {
        $dir = rtrim($this->paths['varLogPlugins'], '/');
        if (!is_dir($dir)) return null;
        $ids = [];
        foreach (glob($dir . '/*.plg') ?: [] as $file) $ids[] = basename($file);
        return $ids;
    }

    /**
     * Names of every container Docker knows (any state), or null when the
     * daemon did not answer. One `docker ps` list call: no inspect, no image,
     * no update check.
     * @return string[]|null
     */
    public function liveContainerNames(): ?array {
        [$out, $code] = $this->run('docker ps -a --format ' . escapeshellarg('{{.Names}}'));
        if ($code !== 0) return null;
        $names = [];
        foreach (explode("\n", (string)$out) as $line) {
            $line = trim($line);
            if ($line !== '') $names[] = $line;
        }
        return $names;
    }

    /**
     * docker inspect over all containers, 50 ids per call.
     * @return array<int,array{name:string,image:string,running:bool,manager:?string,
     *               labels:array,network:string,bindings:array<string,string>,ip:?string}>
     */
    private function dockerInspectAll(): array {
        [$out, $code] = $this->run('docker ps -aq');
        $this->dockerListed = ($code === 0);
        if ($code !== 0) return [];
        $ids = array_values(array_filter(explode("\n", trim((string)$out))));
        if (!$ids) return [];
        $result = [];
        foreach (array_chunk($ids, 50) as $chunk) {
            $cmd = 'docker inspect ' . implode(' ', array_map('escapeshellarg', $chunk));
            [$json, $code] = $this->run($cmd);
            if ($code !== 0 || !$json) continue;
            $decoded = json_decode($json, true);
            if (!is_array($decoded)) continue;
            foreach ($decoded as $insp) {
                $labels = (array)($insp['Config']['Labels'] ?? []);
                $manager = $labels['net.unraid.docker.managed'] ?? null;
                if (!$manager && isset($labels['com.docker.compose.project'])) $manager = 'composeman';
                $network = (string)($insp['HostConfig']['NetworkMode'] ?? '');
                $bindings = [];
                foreach ((array)($insp['HostConfig']['PortBindings'] ?? []) as $spec => $maps) {
                    $private = explode('/', (string)$spec, 2)[0];
                    $host = (string)($maps[0]['HostPort'] ?? '');
                    if ($private !== '' && $host !== '') $bindings[$private] = $host;
                }
                $nets = (array)($insp['NetworkSettings']['Networks'] ?? []);
                $ip = isset($nets[$network]['IPAddress']) && (string)$nets[$network]['IPAddress'] !== ''
                    ? (string)$nets[$network]['IPAddress'] : null;
                // only the two labels Check reads: state.json is re-read on every poll
                $result[] = [
                    'name' => ltrim((string)($insp['Name'] ?? ''), '/'),
                    'image' => (string)($insp['Config']['Image'] ?? ''),
                    'running' => (bool)($insp['State']['Running'] ?? false),
                    'manager' => $manager ?: 'none',
                    'labels' => array_intersect_key($labels, array_flip([
                        'org.opencontainers.image.title', 'org.opencontainers.image.ref.name'])),
                    'network' => $network,
                    'bindings' => $bindings,
                    'ip' => $ip,
                ];
            }
        }
        return $result;
    }

    /** One `docker image inspect` per image per run: OCI labels, Created and the local repo digest. */
    public function imageInfo(string $image): ?array {
        if (array_key_exists($image, $this->imageCache)) return $this->imageCache[$image];
        $this->imageCache[$image] = null;
        [$json, $code] = $this->run('docker image inspect ' . escapeshellarg($image));
        if ($code !== 0 || !$json) return null;
        $decoded = json_decode($json, true);
        if (!is_array($decoded) || !isset($decoded[0])) return null;
        $labels = (array)($decoded[0]['Config']['Labels'] ?? []);
        // the digest the image was pulled under; a locally built image has none
        $digests = (array)($decoded[0]['RepoDigests'] ?? []);
        $rd = $digests !== [] ? (string)$digests[array_key_last($digests)] : '';
        $at = strpos($rd, '@sha256:');
        $info = [
            'sourceRepo' => $labels['org.opencontainers.image.source'] ?? null,
            'version' => $labels['org.opencontainers.image.version'] ?? null,
            'revision' => $labels['org.opencontainers.image.revision'] ?? null,
            'created' => $decoded[0]['Created'] ?? null,
            'digest' => $at !== false ? substr($rd, $at + 1) : null,
        ];
        $this->imageCache[$image] = $info;
        return $info;
    }

    /** The OS scripts' docker probe. */
    public function dockerUp(): bool {
        [$out] = $this->run('pgrep --ns $$ docker');
        $lines = array_values(array_filter(explode("\n", trim((string)$out)),
            fn ($l) => trim($l) !== ''));
        // as dockerupdate: a single pgrep hit means docker is down
        return count($lines) > 1;
    }

    /** [image:tag, tag, registry host] the way the OS keys update-status (DockerUtil::ensureImageTag). */
    public static function normalizeImage(string $ref): array {
        $ref = trim($ref);
        if ($ref === '') return ['', 'latest', 'docker.io'];
        $hasTag = false;
        $lastColon = strrpos($ref, ':');
        if ($lastColon !== false) {
            $after = substr($ref, $lastColon + 1);
            $hasTag = $after !== '' && !str_contains($after, '/');
        }
        $tag = 'latest';
        if ($hasTag) {
            $tag = substr($ref, $lastColon + 1);
            $ref = substr($ref, 0, $lastColon);
        }
        $firstSlash = strpos($ref, '/');
        $host = 'docker.io';
        if ($firstSlash !== false) {
            $maybeHost = substr($ref, 0, $firstSlash);
            if (str_contains($maybeHost, '.') || str_contains($maybeHost, ':')
                || $maybeHost === 'localhost') {
                $host = $maybeHost;
            }
        } else {
            // a single component is an official image: library/<name>
            $ref = 'library/' . $ref;
        }
        return [$ref . ':' . $tag, $tag, $host];
    }

    /** /etc/unraid-version, for the plugin min gate. */
    public function osVersion(): ?string {
        if (!is_file($this->paths['unraidVersion'])) return null;
        $ini = @parse_ini_file($this->paths['unraidVersion']);
        return is_array($ini) && isset($ini['version']) ? (string)$ini['version'] : null;
    }
}
