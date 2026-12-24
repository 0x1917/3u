<?php
/**
 * 3U (Unraid Update Utility) — shared utilities. The path map is the single
 * source of on-box locations; classes take overrides so tests can redirect
 * them. PHP core and curl only.
 */

// env overrides let the off-box tests drive the real runner against a scratch tree
if (!defined('THREEU_VERSION'))       define('THREEU_VERSION', '2026.12.24');
if (!defined('THREEU_PLUGIN_DIR'))    define('THREEU_PLUGIN_DIR', getenv('THREEU_PLUGIN_DIR') ?: '/usr/local/emhttp/plugins/3u');
if (!defined('THREEU_STATE_DIR'))     define('THREEU_STATE_DIR', getenv('THREEU_STATE_DIR') ?: '/usr/local/emhttp/state/plugins/3u');
if (!defined('THREEU_FLASH_DIR'))     define('THREEU_FLASH_DIR', getenv('THREEU_FLASH_DIR') ?: '/boot/config/plugins/3u');

/** Canonical path map; every key overridable via the $overrides argument. */
function threeu_paths(array $overrides = []): array {
    $paths = [
        'pluginDir'    => THREEU_PLUGIN_DIR,
        'stateDir'     => THREEU_STATE_DIR,
        'flashDir'     => THREEU_FLASH_DIR,
        'stateFile'    => THREEU_STATE_DIR . '/state.json',
        'cacheFile'    => THREEU_STATE_DIR . '/cache.json',
        'lockFile'     => THREEU_STATE_DIR . '/3u.lock',
        'settingsFile' => THREEU_FLASH_DIR . '/settings.json',
        'defaultsFile' => THREEU_PLUGIN_DIR . '/default-settings.json',
        'cronFile'     => THREEU_FLASH_DIR . '/3u.cron',
        // derived and rewritten on update activity: RAM, saved to flash at shutdown (event/stopping)
        'ledgerFile'   => THREEU_STATE_DIR . '/announced.json',
        // the names of installed builds, which their tags may no longer carry (ImageVersions)
        'imageVersionsFile' => THREEU_STATE_DIR . '/image-versions.json',
        // 3U's console history: one log line per line, kept across tabs and restarts
        'consoleFile'  => THREEU_STATE_DIR . '/console.log',
        'runner'       => THREEU_PLUGIN_DIR . '/scripts/3u',
        // update_container's own pull, run first so a refused pull keeps its reason
        'pullImage'    => THREEU_PLUGIN_DIR . '/scripts/pull-image',
        // read-only externals (the .plg pair and pluginCli take env overrides for the tests)
        'varLogPlugins' => getenv('THREEU_VARLOG_PLUGINS') ?: '/var/log/plugins',
        'tmpPlugins'    => getenv('THREEU_TMP_PLUGINS') ?: '/tmp/plugins',
        'dockerJson'    => '/usr/local/emhttp/state/plugins/dynamix.docker.manager/docker.json',
        'updateStatus'  => '/var/lib/docker/unraid-update-status.json',
        'templatesUser' => '/boot/config/plugins/dockerMan/templates-user',
        'unraidVersion' => '/etc/unraid-version',
        'sysNet'        => '/sys/class/net',
        // CA Auto Update's own settings: plugins in one file, containers in the other
        'caSettings'    => '/boot/config/plugins/ca.update.applications/AutoUpdateSettings.json',
        'caDockerSettings' => '/boot/config/plugins/ca.update.applications/DockerUpdateSettings.json',
        'caPlugin'      => '/var/log/plugins/ca.update.applications.plg',
        // the other update tools 3U replaces (threeu_other_updaters)
        'dynamixFlash'  => '/boot/config/plugins/dynamix',
        'appdataBackupConfig' => '/boot/config/plugins/appdata.backup/config.json',
        'fcpPlugin'     => '/var/log/plugins/fix.common.problems.plg',
        // its "Check if Docker containers have updates?" setting (dockerContainerCheck)
        'fcpSettings'   => '/boot/config/plugins/fix.common.problems/settings.json',
        // Community Applications' own update check (Apps > Settings), run on every Apps tab visit
        'caAppsPlugin'  => '/var/log/plugins/community.applications.plg',
        'caAppsCfg'     => '/boot/config/plugins/community.applications/community.applications.cfg',
        // the tests point this away (tests/run.php), or every failure a test provokes
        // on an Unraid box lands as a real notification
        'notifyScript'  => getenv('THREEU_NOTIFY_SCRIPT') ?: '/usr/local/emhttp/plugins/dynamix/scripts/notify',
        'updateCron'    => '/usr/local/sbin/update_cron',
        // OS primitives: reuse, never reimplement
        'pluginCli'     => getenv('THREEU_PLUGIN_CLI') ?: '/usr/local/emhttp/plugins/dynamix.plugin.manager/scripts/plugin',
        'dockerupdate'  => '/usr/local/emhttp/plugins/dynamix.docker.manager/scripts/dockerupdate',
        'updateContainer' => '/usr/local/emhttp/plugins/dynamix.docker.manager/scripts/update_container',
        'docroot'       => getenv('THREEU_DOCROOT') ?: '/usr/local/emhttp',
    ];
    // a redirected state dir takes its derived files with it (the tests' scratch trees)
    if (isset($overrides['stateDir'])) {
        $dir = rtrim((string)$overrides['stateDir'], '/');
        $overrides += ['ledgerFile' => $dir . '/announced.json', 'imageVersionsFile' => $dir . '/image-versions.json',
            'consoleFile' => $dir . '/console.log'];
    }
    return array_merge($paths, $overrides);
}

/**
 * Whether a cron file carries a live schedule: it exists and has at least one
 * line that is neither blank nor a '#' comment. CA Auto Update removes the file
 * for a disabled frequency, but an emptied or fully commented file counts as
 * disabled too. PURE.
 */
function threeu_cron_active(string $file): bool {
    if (!is_file($file)) return false;
    $raw = @file_get_contents($file);
    if (!is_string($raw)) return false;
    foreach (preg_split('/\R/', $raw) as $line) {
        $line = trim($line);
        if ($line !== '' && $line[0] !== '#') return true;
    }
    return false;
}

/**
 * Whether Community Applications Auto Update is scheduled to update items 3U
 * updates automatically: warn, never fight it. AAU is "on" for a type while its
 * own cron file carries a live schedule; it is disabled when both are disabled.
 * 3U's auto-update for that type must also be on, or there is nothing to fight.
 */
function threeu_ca_conflict(array $P, array $settings): bool {
    if (!is_file($P['caPlugin'])) return false;
    $au = $settings['autoUpdate'] ?? [];
    $dir = dirname($P['caSettings']);
    return (!empty($au['plugins']) && threeu_cron_active($dir . '/plugin_update.cron'))
        || (!empty($au['containers']) && threeu_cron_active($dir . '/docker_update.cron'));
}

/**
 * The other update tools on this server that 3U makes redundant, each with the
 * setting to change: [['name' => ..., 'action' => ...], ...], only those in use.
 * Unraid's checks are on while their cron file exists; CA Auto Update while its
 * own cron files do; Appdata Backup for a container whose effective
 * "Update after backup" is yes; Community Applications while its own update
 * check is on; Fix Common Problems while its own container update check is on.
 */
function threeu_other_updaters(array $P): array {
    $out = [];
    $d = rtrim($P['dynamixFlash'], '/');
    if (is_file($d . '/plugin-check.cron')) $out[] = ['name' => "Unraid's plugin update check",
        'action' => 'Settings > Notification Settings > Plugins update notification: Never check'];
    if (is_file($d . '/docker-update.cron')) $out[] = ['name' => "Unraid's Docker update check",
        'action' => 'Settings > Notification Settings > Docker update notification: Never check'];
    // CA's check defaults to on: only an explicit "no" turns it off
    if (is_file($P['caAppsPlugin'])) {
        $cfg = is_file($P['caAppsCfg']) ? (@parse_ini_file($P['caAppsCfg']) ?: []) : [];
        if (($cfg['updateCheck'] ?? 'yes') !== 'no') $out[] = ['name' => "Community Applications",
            'action' => 'Apps > Settings > Allow CA to check for updates to applications > No'];
    }
    $ca = dirname($P['caSettings']);
    if (is_file($P['caPlugin']) && (threeu_cron_active($ca . '/plugin_update.cron') || threeu_cron_active($ca . '/docker_update.cron'))) {
        $out[] = ['name' => 'Auto Update Applications Plugin',
            'action' => 'Settings > Auto Update Applications> Update check frequency > Disabled'];
    }
    $ab = threeu_json_read($P['appdataBackupConfig']);
    if (is_array($ab)) {
        /* "Update containers after backup": the Settings tab's default lives in
           defaults.updateContainer (the plugin's own default is no); the Extra
           tab's default, when set, wins for the containers it covers */
        $default = (string)($ab['defaults']['updateContainer'] ?? 'no');
        if ($default === '') $default = 'no';
        if (($ab['extraDefaultUpdateContainer'] ?? '') === 'yes') $default = 'yes';
        foreach ((array)($ab['containerSettings'] ?? []) as $c) {
            if (!is_array($c) || ($c['skip'] ?? '') === 'yes') continue;
            // an empty per-container value means "use the default", as Appdata Backup reads it
            $own = (string)($c['updateContainer'] ?? '');
            if (($own === '' ? $default : $own) === 'yes') {
                $out[] = ['name' => 'Appdata Backup Plugin',
                    'action' => 'Settings > Appdata Backup > Update containers after backup > No'];
                break;
            }
        }
    }
    /* Fix Common Problems' own container check ("Check if Docker containers have
       updates?", default yes): its scan skips dockerUpToDate only on "false" */
    if (is_file($P['fcpPlugin'])) {
        $fcp = threeu_json_read($P['fcpSettings']) ?? [];
        if (($fcp['dockerContainerCheck'] ?? 'true') !== 'false') $out[] = ['name' => 'Fix Common Problems Plugin',
            'action' => 'Settings > Fix Common Problems > Check if Docker containers have updates > No'];
    }
    return $out;
}

/** The decoded JSON file, or null when missing or unparseable. */
function threeu_json_read(string $path): ?array {
    if (!is_file($path)) return null;
    $raw = @file_get_contents($path);
    if ($raw === false) return null;
    $data = json_decode($raw, true);
    return is_array($data) ? $data : null;
}

function threeu_json_write(string $path, $data): bool {
    return threeu_atomic_write($path, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
}

/** Atomic JSON write that logs a failure to syslog. */
function threeu_state_write(string $path, $data): bool {
    $ok = threeu_json_write($path, $data);
    if (!$ok) threeu_logger('state write failed: ' . $path);
    return $ok;
}

/** Temp file in the same directory, then rename. */
function threeu_atomic_write(string $path, string $content): bool {
    $dir = dirname($path);
    if (!is_dir($dir) && !@mkdir($dir, 0755, true)) return false;
    $tmp = $path . '.tmp.' . getmypid();
    if (@file_put_contents($tmp, $content) === false) { @unlink($tmp); return false; }
    if (!@rename($tmp, $path)) { @unlink($tmp); return false; }
    return true;
}

/** Non-blocking exclusive run lock. Returns resource|false. */
function threeu_lock(string $lockFile) {
    if (!is_dir(dirname($lockFile))) @mkdir(dirname($lockFile), 0755, true);
    $fh = @fopen($lockFile, 'c');
    if (!$fh) return false;
    if (!flock($fh, LOCK_EX | LOCK_NB)) { fclose($fh); return false; }
    // the holder's pid, so a refused run can name it whatever mode holds the lock
    ftruncate($fh, 0);
    fwrite($fh, (string)getmypid());
    fflush($fh);
    return $fh;
}

/** Pid of the process holding the run lock, or 0 when unknown. */
function threeu_lock_holder(string $lockFile): int {
    return (int)trim((string)@file_get_contents($lockFile));
}

/**
 * [host, repo path] with the tag and any `@sha256:` digest removed. PURE.
 * @return array{0:string,1:string}
 */
function threeu_image_ref(string $image): array {
    [$ref, , $host] = Inventory::normalizeImage($image);
    // a digest form left `@sha256` in the ref
    if (($at = strpos($ref, '@')) !== false) $ref = substr($ref, 0, $at);
    // only a colon after the last slash is a tag: `host:5000/...` is a port
    $slash = strrpos($ref, '/');
    $colon = strrpos($ref, ':');
    if ($colon !== false && ($slash === false || $colon > $slash)) $ref = substr($ref, 0, $colon);
    $prefix = $host . '/';
    if (str_starts_with($ref, $prefix)) $ref = substr($ref, strlen($prefix));
    return [$host, trim($ref, '/')];
}

/** Hub page: /r/<owner>/<repo>, or /_/<name> for an official image. */
function threeu_hub_page(string $repo): string {
    if (str_starts_with($repo, 'library/')) $repo = substr($repo, 8);
    if (!str_contains($repo, '/')) return 'https://hub.docker.com/_/' . $repo;
    return 'https://hub.docker.com/r/' . $repo;
}

/** The canonical https://github.com/<owner>/<repo> page a URL names, or null. */
function threeu_github_repo(?string $url): ?string {
    $u = trim((string)$url);
    if ($u === '') return null;
    if (!preg_match('~^https?://(?:www\.)?github\.com/([^/?#]+)/([^/?#]+)~i', $u, $m)) return null;
    return 'https://github.com/' . $m[1] . '/' . preg_replace('~\.git$~i', '', $m[2]);
}

/**
 * The registry page a container row links to, as
 * {host, url, glyph, title}, or null. Pages, verified live (docs/api.md):
 *   docker.io  hub.docker.com/r/<owner>/<repo>, official images /_/<name>
 *   ghcr.io    <github repo>/pkgs/container/<name>; the owner's guess when no
 *              label names the repo (GitHub's /orgs package routes 500 anonymously)
 *   lscr.io    github.com/linuxserver/docker-<name>/pkgs/container/<name>
 *   codeberg.org  codeberg.org/<owner>/-/packages/container/<name>, which
 *              redirects to the newest version
 *   other      https://<host>/<repo>
 */
function threeu_registry_link(string $image, ?string $sourceRepo = null,
                              ?string $projectUrl = null): ?array {
    if (trim($image) === '') return null;
    [$host, $repo] = threeu_image_ref($image);
    if ($repo === '') return null;
    $segments = explode('/', $repo);
    $name = (string)end($segments);
    // the owner is the FIRST segment: `ghcr.io/org/team/app` belongs to org
    $owner = count($segments) > 1 ? (string)$segments[0] : null;
    $lower = strtolower($host);
    $ghRepo = threeu_github_repo($sourceRepo) ?? threeu_github_repo($projectUrl);

    if ($lower === 'docker.io') {
        return ['host' => $host, 'url' => threeu_hub_page($repo), 'glyph' => 'docker',
                'title' => 'Docker Hub: open the image page'];
    }
    if ($lower === 'ghcr.io' && $owner !== null) {
        $title = 'GitHub Container Registry: open the package page';
        /* the source label is the package's repo only when its owner is the image's
           namespace: a third-party image carries the upstream app's label */
        if ($ghRepo !== null) {
            $ghOwner = null;
            if (preg_match('~^https?://github\.com/([^/]+)~i', $ghRepo, $gm)) {
                $ghOwner = $gm[1];
            }
            if ($ghOwner !== null && strtolower($ghOwner) === strtolower($owner)) {
                return ['host' => $host, 'url' => $ghRepo . '/pkgs/container/' . rawurlencode($name),
                        'glyph' => 'cubes', 'title' => $title];
            }
        }
        return ['host' => $host,
                'url' => 'https://github.com/' . rawurlencode($owner) . '/' . rawurlencode($name)
                    . '/pkgs/container/' . rawurlencode($name),
                'glyph' => 'cubes', 'title' => $title];
    }
    if ($lower === 'lscr.io' && strtolower((string)$owner) === 'linuxserver') {
        return ['host' => $host,
                'url' => 'https://github.com/linuxserver/docker-' . rawurlencode($name)
                    . '/pkgs/container/' . rawurlencode($name),
                'glyph' => 'cubes',
                'title' => 'LinuxServer: open the image page'];
    }
    if ($lower === 'codeberg.org' && $owner !== null) {
        // the package name is the path after the owner, which may itself hold a slash
        $package = implode('/', array_slice($segments, 1));
        return ['host' => $host,
                'url' => 'https://codeberg.org/' . rawurlencode($owner) . '/-/packages/container/'
                    . rawurlencode($package),
                'glyph' => 'codeberg', 'title' => 'Codeberg: open the package page'];
    }
    return ['host' => $host, 'url' => 'https://' . $host . '/' . $repo, 'glyph' => 'cube',
            'title' => $host . ': open the registry page'];
}

/**
 * Rows whose id is in the live existence list. A null list means the probe
 * could not answer, so every row is kept: an unproven removal never hides an
 * item. PURE.
 * @param array<string,array> $rows state rows keyed by id
 * @param string[]|null $live live ids or names, null when unknown
 */
function threeu_drop_removed(array $rows, ?array $live): array {
    if ($live === null) return $rows;
    $keep = array_flip($live);
    $out = [];
    foreach ($rows as $id => $row) {
        if (isset($keep[(string)$id])) $out[$id] = $row;
    }
    return $out;
}

/** "unmanaged" as an error code, so the pill, the button and the Errors view agree. */
function threeu_container_error(?string $error, ?string $manager, bool $hasTemplate): ?string {
    if ($error !== null) return $error;
    $manager ??= 'none';
    if ($manager === 'composeman' || $hasTemplate) return null;
    // dockerman with a lost template link is managed: that is the warning below
    return $manager === 'dockerman' ? null : 'unmanaged';
}

/** A dockerman container whose template link is missing; never replaces an error. */
function threeu_container_warning(?string $error, ?string $manager, bool $hasTemplate): ?string {
    if ($error !== null || $hasTemplate) return null;
    return ($manager ?? 'none') === 'dockerman' ? 'template-missing' : null;
}

/** The last six hex digits: the head repeats the repo, the tail tells builds apart. */
function threeu_short_digest(?string $digest): ?string {
    if ($digest === null || $digest === '') return null;
    $hex = str_starts_with($digest, 'sha256:') ? substr($digest, 7) : $digest;
    return substr($hex, -6);
}

/**
 * A dot-notation plugin name re-spaced for display (`appdata.backup` ->
 * "Appdata Backup"), used when the plugin ships no README heading. A name
 * without a dot passes through.
 */
function threeu_pretty_plugin_name(string $name): string {
    $name = trim($name);
    $name = (string)preg_replace('/\.plg$/i', '', $name);
    if ($name === '' || !str_contains($name, '.')) return $name;
    return ucwords(strtr($name, ['.' => ' ', '_' => ' ', '-' => ' ']));
}

function threeu_now_iso(): string {
    return date('c');
}

/**
 * The one log-line shape, `YYYY-MM-DD HH:MM:SS:<level>:3u: <message>`
 * (docs/api.md, "Output format"); the frontend parses it too. PURE.
 */
function threeu_log_line(string $level, string $msg): string {
    return date('Y-m-d H:i:s') . ':' . $level . ':3u: ' . $msg;
}

function threeu_log(string $level, string $msg): void {
    threeu_pub(threeu_log_line($level, $msg) . "\n");
}

/**
 * The persistent console file: null until an entry point (runner, api.php) arms it,
 * so tests and library calls never write the box's real log by accident.
 */
function threeu_console_log_file(?string $file = null): ?string {
    static $path = null;
    if ($file !== null) $path = $file;
    return $path;
}

/**
 * Append 3U's own log lines (`ts:level:3u: message`) to the persistent console
 * file under one lock and cap it at the last 1000 lines. Foreign text and
 * non-log output (version, advisory prose, docker logs) never enters.
 */
function threeu_console_record(string $line): void {
    $file = threeu_console_log_file();
    if ($file === null || $file === '') return;
    $lines = [];
    foreach (preg_split('/\r?\n/', $line) as $one) {
        $one = rtrim((string)$one, "\r");
        if ($one !== '' && preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}:(info|warn|error):3u: /', $one)) $lines[] = $one;
    }
    if (!$lines) return;
    $fh = @fopen($file, 'c+');
    if ($fh === false) return;
    if (!flock($fh, LOCK_EX)) { fclose($fh); return; }
    fseek($fh, 0, SEEK_END);
    fwrite($fh, implode("\n", $lines) . "\n");
    $size = ftell($fh);
    if ($size > 262144) {
        fseek($fh, 0);
        $all = explode("\n", (string)stream_get_contents($fh));
        $keep = array_values(array_filter($all, fn ($l) => $l !== ''));
        if (count($keep) > 1000) $keep = array_slice($keep, -1000);
        ftruncate($fh, 0);
        fseek($fh, 0);
        fwrite($fh, implode("\n", $keep) . "\n");
        fflush($fh);
    }
    flock($fh, LOCK_UN);
    fclose($fh);
}

/** The stored console tail, oldest first, plus how many lines the file holds. */
function threeu_console_read(int $tail = 500): array {
    $file = threeu_console_log_file();
    if ($file === null || $file === '' || !is_file($file)) return ['lines' => [], 'total' => 0];
    $raw = @file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if (!is_array($raw)) return ['lines' => [], 'total' => 0];
    $raw = array_values(array_filter($raw, fn ($l) => (bool)preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}:(info|warn|error):3u: /', $l)));
    $total = count($raw);
    return ['lines' => $tail > 0 && $total > $tail ? array_slice($raw, -$tail) : $raw, 'total' => $total];
}

/** Drop the console history: the Clear button empties the stored record too. */
function threeu_console_clear(): void {
    $file = threeu_console_log_file();
    if ($file !== null && $file !== '' && is_file($file)) @unlink($file);
}

/** syslog through `logger`; the message stays bare, syslog adds the envelope. */
function threeu_logger(string $msg): void {
    // the `logger` binary, not syslog(): the runner tests capture it with a stub on PATH
    $msg = escapeshellarg($msg);
    @exec("logger -t 3u {$msg} 2>/dev/null");
}

/**
 * Narration sink: the nchan channel when the runner got the trailing `nchan`
 * token (THREEU_NCHAN, read before argv is filtered), else stdout; in the API
 * it is buffered for the response instead.
 */
function threeu_pub(string $line, string $channel = 'plugins'): void {
    /* every 3U narration line goes through here, so the persistent console
       catches manual and scheduled runs alike, with or without a subscriber */
    if ($channel === 'plugins') threeu_console_record($line);
    static $nchan = null;
    if ($nchan === null) {
        $argv = $GLOBALS['argv'] ?? null;
        $nchan = defined('THREEU_NCHAN')
            ? (bool)THREEU_NCHAN
            : (is_array($argv) && end($argv) === 'nchan');
        if ($nchan && !function_exists('publish')) {
            // publish.php needs DOCUMENT_ROOT, which is empty under StartCommand: without
            // it the require fatals and state.json stays stuck on checking:true
            if (!isset($_SERVER['DOCUMENT_ROOT']) || $_SERVER['DOCUMENT_ROOT'] === '') {
                $_SERVER['DOCUMENT_ROOT'] = threeu_paths()['docroot'];
            }
            $publish = $_SERVER['DOCUMENT_ROOT'] . '/webGui/include/publish.php';
            if (is_file($publish)) { require_once $publish; } else { $nchan = false; }
        }
    }
    if ($nchan && function_exists('publish')) { publish($channel, $line); return; }
    // in the API stdout is the JSON envelope: buffer the line, log it to syslog
    if (defined('THREEU_API')) {
        $GLOBALS['threeu_narration'][] = rtrim($line);
        threeu_logger(threeu_narration_message($line));
        return;
    }
    echo $line;
}

function threeu_narration_message(string $line): string {
    return (string)preg_replace('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}:(?:info|warn|error):3u: /', '', $line);
}

/**
 * Whether the run state.json names is still alive. A run that died after
 * setting checking=true would grey the GUI's refresh controls until reboot, so
 * a pid with no /proc entry, or one recycled by another program, is stale. A
 * flag with no pid cannot be disproved and stands.
 */
function threeu_pid_running(?int $pid, string $procRoot = '/proc'): bool {
    if ($pid === null || $pid <= 0) { return false; }
    if (!is_dir($procRoot)) { return true; }  // no procfs to read: cannot disprove
    if (!is_dir($procRoot . '/' . $pid)) { return false; }
    // a recycled pid: the runner's cmdline names scripts/3u
    $cmd = @file_get_contents($procRoot . '/' . $pid . '/cmdline');
    if ($cmd === false || $cmd === '') { return true; }  // unreadable: cannot disprove
    return str_contains($cmd, 'scripts/3u');
}

function threeu_check_running(array $state): bool {
    if (empty($state['checking'])) { return false; }
    $pid = isset($state['checkingPid']) ? (int)$state['checkingPid'] : 0;
    if ($pid <= 0) { return true; }
    return threeu_pid_running($pid);
}

/**
 * The mode of the update run state.json names, or null when none is live.
 * `threeu_run_begin()` writes the marker as the update runner takes the run
 * lock, and its shutdown handler clears it; a pid with no runner process is
 * stale, the same rule the checking flag uses.
 */
function threeu_live_run_mode(array $state): ?string {
    $mode = $state['runningMode'] ?? null;
    if (!is_string($mode) || $mode === '') { return null; }
    $pid = isset($state['runningPid']) ? (int)$state['runningPid'] : 0;
    if ($pid <= 0) { return $mode; }
    return threeu_pid_running($pid) ? $mode : null;
}

/** Mark an update run in state.json so another tab or a reload sees it. */
function threeu_run_begin(string $stateFile, string $mode): void {
    $state = threeu_json_read($stateFile) ?? [];
    $state['runningMode'] = $mode;
    $state['runningPid'] = getmypid();
    threeu_state_write($stateFile, $state);
}

/** Clear the run marker this process wrote; another process's marker stands. */
function threeu_run_end(string $stateFile): void {
    $state = threeu_json_read($stateFile) ?? [];
    if ((int)($state['runningPid'] ?? 0) !== getmypid()) { return; }
    $state['runningMode'] = null;
    $state['runningPid'] = null;
    threeu_state_write($stateFile, $state);
}

/** https://api.github.com only: the token never goes to another host or over cleartext. */
function threeu_is_github_api(string $url): bool {
    $host = parse_url($url, PHP_URL_HOST);
    $scheme = parse_url($url, PHP_URL_SCHEME);
    return is_string($host) && strcasecmp($host, 'api.github.com') === 0
        && is_string($scheme) && strcasecmp($scheme, 'https') === 0;
}

/** The Authorization header for a GitHub API URL with a token, else none. PURE. */
function threeu_fetch_headers(string $url, string $token = ''): array {
    if ($token === '' || !threeu_is_github_api($url)) return [];
    return ['Authorization: Bearer ' . $token];
}

/** https://Docker Hub registry hosts only: the Docker Hub token never goes to another host. */
function threeu_is_docker_hub(string $url): bool {
    $host = parse_url($url, PHP_URL_HOST);
    $scheme = parse_url($url, PHP_URL_SCHEME);
    static $hosts = ['auth.docker.io', 'registry-1.docker.io', 'index.docker.io', 'hub.docker.io', 'hub.docker.com'];
    return is_string($host) && is_string($scheme) && strcasecmp($scheme, 'https') === 0
        && in_array(strtolower($host), $hosts, true);
}

/** The Authorization header for a Docker Hub URL, else none. Docker Hub pulls
 *  authenticate as Basic username:token (a PAT is the password), so both are
 *  needed; with only one there is nothing to send. PURE. */
function threeu_dockerhub_headers(string $url, string $username = '', string $token = ''): array {
    if ($username === '' || $token === '' || !threeu_is_docker_hub($url)) return [];
    return ['Authorization: Basic ' . base64_encode($username . ':' . $token)];
}

/** Lowercased names, last value wins (redirects repeat them); status lines add nothing. */
function threeu_headers_from_lines(array $lines): array {
    $out = [];
    foreach ($lines as $line) {
        $line = trim((string)$line);
        if (!str_contains($line, ':')) continue;
        [$k, $v] = explode(':', $line, 2);
        $out[strtolower(trim($k))] = trim($v);
    }
    return $out;
}

/**
 * A fetch with timeout and size cap; the token rides GitHub API requests only.
 * $transport is a test seam that receives ($url, $headers, $timeout, $maxBytes).
 * Returns ['body','code','headers'] or false.
 */
function threeu_fetch(string $url, int $timeout = 10, int $maxBytes = 1048576,
                      string $token = '', ?callable $transport = null) {
    if (!filter_var($url, FILTER_VALIDATE_URL)) return false;
    $scheme = parse_url($url, PHP_URL_SCHEME);
    if (!in_array($scheme, ['http', 'https'], true)) return false;
    $headers = threeu_fetch_headers($url, $token);
    if ($transport !== null) return $transport($url, $headers, $timeout, $maxBytes);
    return threeu_fetch_full($url, $headers, $timeout, $maxBytes);
}

/**
 * The one HTTP transport, curl only. Never follows a redirect (a caller vets
 * the second hop first). $resolve pins hosts to vetted addresses
 * (CURLOPT_RESOLVE), so the connection goes where the check said.
 * Returns ['body','code','headers'] or false; header names lowercased.
 */
function threeu_fetch_full(string $url, array $headers = [], int $timeout = 10,
                           int $maxBytes = 1048576, string $method = 'GET', array $resolve = [],
                           ?callable $transport = null) {
    if (!filter_var($url, FILTER_VALIDATE_URL)) return false;
    $scheme = parse_url($url, PHP_URL_SCHEME);
    if (!in_array($scheme, ['http', 'https'], true)) return false;
    if ($transport !== null) return $transport($url, $headers, $timeout, $maxBytes);
    if (!function_exists('curl_init')) return false;
    $headerLines = [];
    $ch = curl_init($url);
    $opts = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CONNECTTIMEOUT => $timeout,
        CURLOPT_TIMEOUT        => $timeout,
        CURLOPT_USERAGENT      => '3u/' . THREEU_VERSION . ' (Unraid plugin)',
        CURLOPT_PROTOCOLS      => CURLPROTO_HTTP | CURLPROTO_HTTPS,
        CURLOPT_CUSTOMREQUEST  => $method,
        CURLOPT_HEADERFUNCTION => function ($ch, $line) use (&$headerLines) {
            $headerLines[] = $line;
            return strlen($line);
        },
    ];
    if ($method === 'HEAD') $opts[CURLOPT_NOBODY] = true;
    if ($headers) $opts[CURLOPT_HTTPHEADER] = $headers;
    if ($resolve) $opts[CURLOPT_RESOLVE] = $resolve;
    if ($method !== 'HEAD') $opts[CURLOPT_MAXFILESIZE] = $maxBytes;
    curl_setopt_array($ch, $opts);
    $body = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $err  = curl_errno($ch);
    curl_close($ch);
    if ($body === false || $err !== 0) return false;
    if ($method !== 'HEAD' && strlen((string)$body) > $maxBytes) return false;
    return ['body' => (string)$body, 'code' => (int)$code,
            'headers' => threeu_headers_from_lines($headerLines)];
}
