<?php
/**
 * 3U — The data plane: one POST endpoint, JSON in and out, with the envelope
 * `{ok:true,data}` / `{ok:false,error:{code,message[,fields]}}` (docs/api.md).
 * Guarded by the webGui session and dynamix Secure.php. Policy fields are
 * computed live: the frontend never recomputes policy.
 */

$docroot = $_SERVER['DOCUMENT_ROOT'] ?? '/usr/local/emhttp';
require_once __DIR__ . '/include/helpers.php';
require_once __DIR__ . '/include/Config.php';
require_once __DIR__ . '/include/Version.php';
require_once __DIR__ . '/include/Policy.php';
require_once __DIR__ . '/include/Inventory.php';
// stdout is the JSON envelope: threeu_pub must buffer narration instead (read at call time)
if (!defined('THREEU_API')) define('THREEU_API', true);

require_once __DIR__ . '/include/Changelog.php';
require_once __DIR__ . '/include/Registry.php';
require_once __DIR__ . '/include/ImageVersions.php';
require_once __DIR__ . '/include/Check.php';
require_once __DIR__ . '/include/Notify.php';
require_once __DIR__ . '/include/Updater.php';
require_once __DIR__ . '/include/Cron.php';

header('Content-Type: application/json; charset=utf-8');

function threeu_api_fail(string $code, string $message, array $fields = []): void {
    $err = ['code' => $code, 'message' => $message];
    if ($fields) $err['fields'] = $fields;
    echo json_encode(['ok' => false, 'error' => $err]);
    exit;
}

// Secure.php checks the session and token and exits on rejection. Without it
// only the CLI test harness may proceed: PHP_SAPI tells it apart, and an
// inherited THREEU_API_TEST must never open a web request
$secure = $docroot . '/plugins/dynamix/include/Secure.php';
if (is_file($secure)) {
    require_once $secure;
} elseif (PHP_SAPI !== 'cli') {
    threeu_api_fail('forbidden', 'webGui security guard unavailable');
}

/** Test seam, CLI harness only: THREEU_FETCH_FIXTURE maps URL substrings to responses; others 404. */
function threeu_api_fetch_fixture(): ?callable {
    if (!getenv('THREEU_API_TEST')) return null;
    $path = getenv('THREEU_FETCH_FIXTURE');
    if (!$path || !is_file($path)) return null;
    $map = json_decode((string)file_get_contents($path), true);
    if (!is_array($map)) return null;
    return function (string $url) use ($map) {
        foreach ($map as $needle => $resp) {
            if ((string)$needle !== '' && str_contains($url, (string)$needle) && (is_array($resp) || $resp === false)) {
                return $resp;
            }
        }
        return ['body' => '{"message":"Not Found"}', 'code' => 404];
    };
}

$raw = (string)file_get_contents('php://input');
// the CLI harness sends the body on stdin
if ($raw === '' && PHP_SAPI === 'cli' && !feof(STDIN)) {
    $raw = (string)stream_get_contents(STDIN);
}
$body = json_decode($raw, true);
if (!is_array($body)) $body = $_POST;
$action = (string)($body['action'] ?? '');

$P = threeu_paths();
threeu_console_log_file($P['consoleFile']);
$config = new Config($P['defaultsFile'], $P['settingsFile']);
$settings = $config->load();

switch ($action) {
case 'get-status':
    $state = threeu_json_read($P['stateFile']) ?? [];
    /* A row whose plugin or container was removed since the last check is
       dropped here by a live existence probe, so the list and the counts stop
       showing it without waiting for the next check. A probe that cannot
       answer keeps every row. */
    $inventory = new Inventory();
    $state['plugins'] = threeu_drop_removed(
        is_array($state['plugins'] ?? null) ? $state['plugins'] : [],
        $inventory->livePluginIds());
    if (!empty($state['containers']) && is_array($state['containers'])) {
        $state['containers'] = threeu_drop_removed(
            $state['containers'], $inventory->liveContainerNames());
    }
    $now = time();
    $changelog = new Changelog();

    $plugins = [];
    foreach ($state['plugins'] ?? [] as $id => $row) {
        $pol = Policy::evaluate(Check::policyItem('plugin', $id, $row), $settings, $now);
        $cached = $changelog->cacheHas("plg:{$id}");
        // titled like the OS Plugins page row (README heading, else the name re-spaced); the icon resolves against the .plg stem
        $dir = basename($id, '.plg');
        $name = Inventory::pluginDisplayName($id, $row['name'] ?? null,
            $P['docroot'] . '/plugins');
        $plugins[] = [
            'id' => $id,
            'name' => $name,
            'author' => $row['author'] ?? null,
            'installedVersion' => $row['installedVersion'] ?? null,
            'upstreamVersion' => $row['upstreamVersion'] ?? null,
            'scheme' => $row['scheme'] ?? null,
            'available' => (bool)($row['available'] ?? false),
            'flagged' => $pol['flagged'],
            'ignored' => $pol['ignored'],
            'heldReason' => $pol['heldReason'],
            // a new semver major version, held or not: the row wears the major pill
            'majorBump' => (bool)($row['available'] ?? false)
                && Policy::majorBump($row['installedVersion'] ?? null, $row['upstreamVersion'] ?? null),
            ...threeu_age_fields($pol, $row, $now),
            'actionable' => $pol['actionable'],
            'autoEligible' => $pol['autoEligible'],
            'category' => $row['category'] ?? null,
            'icon' => Inventory::pluginIcon($row['icon'] ?? null, $dir, $P['docroot'] . '/plugins'),
            'repoUrl' => $row['repoUrl'] ?? null,
            // the manifest's `launch` page, as the OS Plugins page links it (href="/$launch")
            'launchUrl' => ($row['launch'] ?? null) !== null
                ? '/' . ltrim((string)$row['launch'], '/') : null,
            'supportUrl' => $row['supportUrl'] ?? null,
            'warning' => $row['warning'] ?? null,
            'changelog' => ($row['pluginURL'] ?? null) !== null
                ? ['source' => 'plg-changes', 'cached' => $cached] : null,
            'error' => $row['error'] ?? null,
        ];
    }
    usort($plugins, fn ($a, $b) => strcasecmp($a['name'], $b['name']));

    $containers = [];
    foreach ($state['containers'] ?? [] as $id => $row) {
        $pol = Policy::evaluate(Check::policyItem('container', $id, $row), $settings, $now);
        $repo = Changelog::containerRepo($row);
        $cachedGh = $repo !== null && $changelog->cacheHas("gh:{$repo}");
        $containers[] = [
            'id' => $id,
            'name' => $row['name'] ?? $id,
            'image' => $row['image'] ?? null,
            // computed here, so the renderer never parses an image ref (ports, digests)
            'registryLink' => threeu_registry_link((string)($row['image'] ?? ''),
                $row['imageSourceRepo'] ?? null, $row['projectUrl'] ?? null),
            'tag' => $row['tag'] ?? null,
            'registry' => $row['registry'] ?? null,
            'running' => (bool)($row['running'] ?? false),
            'manager' => $row['manager'] ?? null,
            'hasTemplate' => (bool)($row['hasTemplate'] ?? false),
            'webui' => $row['webui'] ?? null,
            'icon' => $row['icon'] ?? null,
            // the label's repo unless the cache knows it 404s
            'repoUrl' => $changelog->shownRepoUrl($row),
            'supportUrl' => $row['supportUrl'] ?? null,
            'scheme' => $row['scheme'] ?? 'digest',
            'installedVersion' => $row['installedVersion'] ?? null,
            'upstreamVersion' => $row['upstreamVersion'] ?? null,
            // the short digest for the column, the whole hash for the hover
            'localDigest' => threeu_short_digest($row['localDigest'] ?? null),
            'remoteDigest' => threeu_short_digest($row['remoteDigest'] ?? null),
            'localDigestFull' => $row['localDigest'] ?? null,
            'remoteDigestFull' => $row['remoteDigest'] ?? null,
            'localCreated' => $row['localCreated'] ?? null,
            'available' => (bool)($row['available'] ?? false),
            'flagged' => $pol['flagged'],
            'ignored' => $pol['ignored'],
            'heldReason' => $pol['heldReason'],
            // a new semver major version, held or not: the row wears the major pill
            'majorBump' => (bool)($row['available'] ?? false)
                && Policy::majorBump($row['installedVersion'] ?? null, $row['upstreamVersion'] ?? null),
            ...threeu_age_fields($pol, $row, $now),
            'actionable' => $pol['actionable'],
            'autoEligible' => $pol['autoEligible'],
            // only for a resolved GitHub repo, the same one get-changelog fetches
            'changelog' => $repo !== null
                ? array_merge(['source' => 'on-demand', 'cached' => $cachedGh],
                    // the cache already knows why there is nothing: 'notfound' or 'noreleases'
                    ($emptyCause = $changelog->nothingCause($row)) !== null
                        ? ['empty' => $emptyCause] : [])
                : null,
            // a dockerman row whose template link the OS lost is a warning, never unmanaged
            'warning' => $row['warning'] ?? threeu_container_warning($row['error'] ?? null,
                $row['manager'] ?? null, (bool)($row['hasTemplate'] ?? false)),
            // "unmanaged" is an error, so the pill and the Errors view agree
            'error' => threeu_container_error($row['error'] ?? null,
                $row['manager'] ?? null, (bool)($row['hasTemplate'] ?? false)),
            'rateLimited' => (bool)($row['rateLimited'] ?? false),
        ];
    }
    usort($containers, fn ($a, $b) => strcasecmp($a['name'], $b['name']));

    $count = fn ($rows, $fn) => count(array_filter($rows, $fn));
    /* the run another tab, a reload or cron sees: a check marks `checking`,
       an update marks `runningMode`, and a dead pid clears either */
    $runMode = threeu_live_run_mode($state);
    if ($runMode === null && threeu_check_running($state)) { $runMode = 'check'; }
    $data = [
        'version' => THREEU_VERSION,
        'lastCheck' => $state['lastCheck'] ?? null,
        // a run that died with checking=true would grey the refresh controls for good
        'checking' => threeu_check_running($state),
        'checkingPid' => $state['checkingPid'] ?? null,
        'running' => $runMode !== null,
        'runningMode' => $runMode,
        'caConflict' => threeu_ca_conflict($P, $settings),
        // every other tool that checks or updates what 3U handles, and how to turn it off
        'otherUpdaters' => threeu_other_updaters($P),
        'settingsDigest' => substr(md5(json_encode($settings)), 0, 6),
        'lastError' => $state['lastError'] ?? null,
        // the last finished update run: a dropped DONE line is recognised against it
        'lastUpdate' => $state['lastUpdate'] ?? null,
        'counts' => [
            'pluginsFlagged' => $count($plugins, fn ($r) => $r['flagged']),
            'pluginsAvailable' => $count($plugins, fn ($r) => $r['available']),
            'pluginsHeld' => $count($plugins, fn ($r) => $r['available'] && $r['heldReason'] !== null),
            'containersFlagged' => $count($containers, fn ($r) => $r['flagged']),
            'containersAvailable' => $count($containers, fn ($r) => $r['available']),
            'containersHeld' => $count($containers, fn ($r) => $r['available'] && $r['heldReason'] !== null),
            'pinned' => $count($containers, fn ($r) => $r['scheme'] === 'pinned'),
        ],
        'plugins' => $plugins,
        'containers' => $containers,
        'settingsWarning' => $config->loadError !== '' ? $config->loadError : null,
    ];
    echo json_encode(['ok' => true, 'data' => $data]);
    break;

case 'get-console':
    // the console history: the stored tail, so a new tab opens on the log
    echo json_encode(['ok' => true, 'data' => threeu_console_read(500)]);
    break;

case 'clear-console':
    // the pane's Clear empties the stored history too, snapshot included
    threeu_console_clear();
    @unlink(rtrim((string)$P['flashDir'], '/') . '/console.log');
    echo json_encode(['ok' => true, 'data' => ['cleared' => true]]);
    break;

case 'get-settings':
    // the token is write-only: the browser learns only that one is stored
    $shown = $settings;
    $shown['github']['token'] = '';
    $shown['dockerhub']['token'] = '';
    echo json_encode(['ok' => true, 'data' => [
        'settings' => $shown,
        'tokenSet' => (string)($settings['github']['token'] ?? '') !== '',
        'dockerhubTokenSet' => (string)($settings['dockerhub']['token'] ?? '') !== '',
        'defaults' => $config->defaults(),
        'cronActive' => Cron::lineFor($settings),
        'warnings' => array_merge($config->warnings,
            $config->loadError !== '' ? [$config->loadError] : []),
    ]]);
    break;

case 'save-settings':
    $incoming = $body['settings'] ?? null;
    if (!is_array($incoming)) {
        threeu_api_fail('invalid_payload', 'settings object required');
    }
    // the form never holds the token, so an empty one keeps it; clearToken removes it
    if (!empty($body['clearToken'])) {
        $incoming['github']['token'] = '';
    } elseif (is_array($incoming['github'] ?? null) && ($incoming['github']['token'] ?? '') === '') {
        unset($incoming['github']['token']);
    }
    if (!empty($body['clearDockerhubToken'])) {
        $incoming['dockerhub']['token'] = '';
    } elseif (is_array($incoming['dockerhub'] ?? null) && ($incoming['dockerhub']['token'] ?? '') === '') {
        unset($incoming['dockerhub']['token']);
    }
    $saved = $config->save($incoming);
    if (!$saved['ok']) {
        threeu_api_fail('invalid_payload', 'validation failed', $saved['errors']);
    }
    $after = $config->load();
    // a changed token makes every cached fetch failure stale; successes stay
    if ((string)($settings['github']['token'] ?? '') !== (string)($after['github']['token'] ?? '')) {
        (new Changelog())->dropErrors();
    }
    $cron = new Cron($P['cronFile']);
    $active = null;
    if (Cron::isDisabled($after)) {
        if ($cron->remove() === false) threeu_api_fail('cron_failed', 'the cron schedule could not be removed');
    } else {
        $line = Cron::lineFor($after);
        if ($line !== null) {
            $installed = $cron->install($cron->jobLine($line));
            if ($installed === false) threeu_api_fail('cron_failed', 'the cron schedule could not be written');
            $active = $line;
        }
    }
    echo json_encode(['ok' => true, 'data' => ['cronActive' => $active,
        'tokenSet' => (string)($after['github']['token'] ?? '') !== '',
        'dockerhubTokenSet' => (string)($after['dockerhub']['token'] ?? '') !== '']]);
    break;

case 'get-changelog': {
    $type = $body['type'] ?? '';
    $id = (string)($body['id'] ?? '');
    if (!in_array($type, ['plugin', 'container'], true) || !Updater::validId($id)) {
        threeu_api_fail('invalid_payload', 'type must be plugin|container, id must be an inventory id');
    }
    $changelog = new Changelog([], threeu_api_fetch_fixture(), (string)($settings['github']['token'] ?? ''));
    if ($type === 'plugin') {
        $state = threeu_json_read($P['stateFile']) ?? [];
        $row = $state['plugins'][$id] ?? null;
        if ($row === null) threeu_api_fail('not_found', "unknown plugin $id");
        $doc = $changelog->forPlugin($id, $row['pluginURL'] ?? null);
    } else {
        $state = threeu_json_read($P['stateFile']) ?? [];
        $row = $state['containers'][$id] ?? null;
        if ($row === null) threeu_api_fail('not_found', "unknown container $id");
        $doc = $changelog->forContainer($row);
    }
    // no notes: say why when 3U knows ('ratelimited', with tokenSet; 'forbidden')
    $payload = $doc ?? [
        'source' => null, 'url' => null, 'fetchedAt' => threeu_now_iso(), 'text' => null,
    ];
    $failure = $changelog->failure();
    if ($payload['text'] === null && $failure !== null) {
        $payload['reason'] = $failure;
        $payload['forge'] = $changelog->failureForge() ?? 'GitHub';
        if ($failure === 'ratelimited') {
            $payload['tokenSet'] = (string)($settings['github']['token'] ?? '') !== '';
        }
    }
    // a successful read with no text carries the same cause get-status reports
    if ($payload['text'] === null && !isset($payload['reason'])) {
        $cause = $changelog->nothingCause($row);
        if ($cause !== null) $payload['reason'] = $cause;
    }
    // what the fetch narrated goes to the dialog's console
    $payload['narration'] = array_values($GLOBALS['threeu_narration'] ?? []);
    echo json_encode(['ok' => true, 'data' => $payload]);
    break;
}

case 'notify-test':
    echo json_encode(['ok' => true, 'data' => (new Notify($settings))->test()]);
    break;

case 'probe-token': {
    /* a typed, unsaved token (GitHub or Docker Hub) is tried at once so the
       Settings field can show whether it works. Nothing is stored or logged, and
       the token never appears in the answer */
    $kind = (string)($body['kind'] ?? '');
    if (!in_array($kind, ['github', 'dockerhub'], true)) {
        threeu_api_fail('invalid_payload', 'kind must be github|dockerhub');
    }
    $token = trim((string)($body['token'] ?? ''));
    if ($token === '' || preg_match('/[\r\n\0]/', $token)) {
        threeu_api_fail('invalid_payload', 'token must be a non-empty single line');
    }
    // the CLI harness never reaches the network: without a fixture the probe gets no answer
    $transport = threeu_api_fetch_fixture() ?? (getenv('THREEU_API_TEST') ? fn () => false : null);
    if ($kind === 'github') {
        $view = Check::tokenProbeView(
            threeu_fetch(Check::PROBE_URL, 5, 1048576, $token, $transport), time());
    } else {
        $user = trim((string)($body['username'] ?? ''));
        if (preg_match('/[\r\n\0]/', $user)) threeu_api_fail('invalid_payload', 'username must be one line');
        if ($user === '') {
            $view = ['state' => 'warn', 'text' => 'Enter your Docker Hub username'];
        } else {
            $view = Check::dockerTokenProbeView(threeu_fetch_full(Check::DOCKER_PROBE_URL,
                threeu_dockerhub_headers(Check::DOCKER_PROBE_URL, $user, $token),
                5, 1048576, 'GET', [], $transport));
        }
    }
    echo json_encode(['ok' => true, 'data' => $view]);
    break;
}

case 'set-ignore': {
    // the ignore list is in settings.json on flash; the flag is recomputed live
    $type = $body['type'] ?? '';
    $id = (string)($body['id'] ?? '');
    $ignored = $body['ignored'] ?? null;
    if (!in_array($type, ['plugin', 'container'], true) || !Updater::validId($id)) {
        threeu_api_fail('invalid_payload', 'type must be plugin|container, id must be an inventory id');
    }
    if (!is_bool($ignored)) threeu_api_fail('invalid_payload', 'ignored must be boolean');
    $next = Config::withIgnored($settings, $type, $id, $ignored);
    $saved = $config->save($next);
    if (!$saved['ok']) {
        threeu_api_fail('invalid_payload', 'validation failed', $saved['errors']);
    }
    $scope = $type === 'container' ? 'containers' : 'plugins';
    echo json_encode(['ok' => true, 'data' => ['ignored' => $next[$scope]['ignored']]]);
    break;
}

default:
    threeu_api_fail('invalid_action', "unknown action '{$action}'");
}

/** The age fields: whole days, hours for a release from today, and whether they date a release or the first sighting. */
function threeu_age_fields(array $pol, array $row, int $now): array {
    $available = (bool)($row['available'] ?? false);
    $firstSeen = isset($row['firstSeenTs']) ? (int)$row['firstSeenTs'] : null;
    $releaseTs = Check::releaseTsOf($row);
    return [
        'ageDays' => Check::displayAgeDays($pol['ageDays'], $available, $firstSeen, $now),
        'ageHours' => Check::displayAgeHours($pol['ageDays'], $available, $releaseTs, $firstSeen, $now),
        'ageSource' => $pol['ageDays'] === null ? null : ($releaseTs !== null ? 'release' : 'seen'),
    ];
}
