<?php
/**
 * 3U — The check pipeline and the automatic-update phase. One locked run:
 * network guard, plugin compare, container digests, one atomic state.json.
 * Exit codes: 0 ok, 2 busy, 3 partial failures, 4 docker/network down.
 */
final class Check {
    public const PROBE_URL = 'https://api.github.com/rate_limit';
    /** The Docker Hub pull-token realm the registry reads use; getting a token is free. */
    public const DOCKER_PROBE_URL = 'https://auth.docker.io/token?service=registry.docker.io&scope=repository:library/hello-world:pull';
    /** Classic scopes with a reach worth a warning, in the words of GitHub's scopes page. */
    private const TOKEN_SCOPE_NOTES = [
        'repo' => 'read and write access to all your repositories, private ones included',
        'public_repo' => 'write access to your public repositories',
        'delete_repo' => 'can delete repositories you administer',
        'workflow' => 'can change GitHub Actions workflow files',
    ];
    public const TOKEN_SCOPE_FIX = '3U needs none of these; a classic token with no scopes ticked is enough.';
    /** An expiry this close to GitHub's own clock is not believed: GitHub has sent
     *  the request time in place of a fine-grained token's expiry. */
    private const TOKEN_SUSPECT_SECONDS = 300;

    private array $paths;
    private Inventory $inventory;
    private Changelog $changelog;
    private Registry $registry;
    private Config $config;
    /** @var ?callable fn(string $cmd): array{0:string,1:int} */
    private $executor;
    /** @var ?callable fn(string $url): array{body:string,code:int}|false */
    private $fetcher;
    /** The GitHub API token from settings; empty = anonymous. */
    private string $token;
    /** The check's /rate_limit probe authenticated the GitHub token this run. */
    private bool $githubTokenOk = false;
    /** The Docker Hub token from settings; empty = anonymous pulls. */
    private string $dockerhubToken = '';
    /** The Docker Hub username the token belongs to; Docker Hub auth needs both. */
    private string $dockerhubUsername = '';
    /** @var ?callable test seam forwarded to threeu_fetch */
    private $transport;
    private ImageVersions $versions;

    public function __construct(array $pathOverrides = [], ?callable $executor = null,
                                ?callable $fetcher = null, ?callable $transport = null,
                                ?callable $registryFetcher = null) {
        $this->paths = threeu_paths($pathOverrides);
        $this->executor = $executor;
        $this->fetcher = $fetcher;
        $this->transport = $transport;
        $this->inventory = new Inventory($pathOverrides, $executor);
        $this->config = new Config($this->paths['defaultsFile'], $this->paths['settingsFile']);
        $cfg = $this->config->load();
        $this->token = (string)($cfg['github']['token'] ?? '');
        $this->dockerhubToken = (string)($cfg['dockerhub']['token'] ?? '');
        $this->dockerhubUsername = (string)($cfg['dockerhub']['username'] ?? '');
        $this->changelog = new Changelog($pathOverrides, $fetcher, $this->token, $transport);
        $this->registry = new Registry($this->changelog, $registryFetcher, null, $this->dockerhubToken, $this->dockerhubUsername);
        $this->versions = new ImageVersions($this->paths['imageVersionsFile']);
    }

    private function runCmd(string $cmd): array {
        if ($this->executor !== null) return ($this->executor)($cmd);
        $out = [];
        $code = 0;
        @exec($cmd . ' 2>/dev/null', $out, $code);
        return [implode("\n", $out), $code];
    }

    // Pure bits

    /**
     * PURE: available iff upstream is newer and the OS minimum passes.
     * @return array{available:bool,minGatePass:bool,scheme:?string,releaseTs:?int}
     */
    public static function projectPluginUpdate(?string $installed, ?string $upstream,
                                               ?string $min, ?string $osVersion): array {
        $out = ['available' => false, 'minGatePass' => true, 'scheme' => null,
                'releaseTs' => null];
        if ($installed === null || $installed === '' || $upstream === null || $upstream === '') return $out;
        $pi = Version::parse($installed); $pu = Version::parse($upstream);
        $out['scheme'] = $pu['scheme'];
        // only a CalVer version carries a publish date
        if ($pu['scheme'] === Version::CALVER)
            $out['releaseTs'] = Version::calverTs($pu);
        // the OS's own version_compare semantics (plugincheck)
        if ($min !== null && $min !== '' && $osVersion !== null)
            $out['minGatePass'] = !version_compare($min, $osVersion, '>');
        $out['available'] = $out['minGatePass']
            && Version::compare($upstream, $installed) > 0;
        return $out;
    }

    /**
     * PURE: available iff both digests exist and differ. docker.json's `updated`
     * flag (true = UP TO DATE) is never read. The OS plane covers dockerman rows
     * only, so a compose row with no entry is a warning, while a dockerman row with
     * no usable entry is an error that names the gap.
     * @param array|null $entry unraid-update-status.json entry for image:tag
     * @return array{available:bool,error:?string,warning:?string}
     */
    public static function projectContainerUpdate(?array $entry, ?string $manager = 'dockerman'): array {
        if ($entry === null) {
            if ($manager !== 'dockerman') {
                return ['available' => false, 'error' => null,
                        'warning' => 'digest-plane-uncovered'];
            }
            // the plane should have answered for a dockerman row
            return ['available' => false, 'error' => 'no-plane-entry',
                    'warning' => null];
        }
        if (!self::usableEntry($entry)) {
            // an entry without a usable pair: no registry answered for this image
            return ['available' => false, 'error' => 'digest-missing',
                    'warning' => null];
        }
        return ['available' => $entry['local'] !== $entry['remote'], 'error' => null, 'warning' => null];
    }

    /** PURE: an update-status entry holding both digests (and not Unraid's `undef`). */
    private static function usableEntry(?array $entry): bool {
        return $entry !== null && ($entry['local'] ?? '') !== '' && ($entry['remote'] ?? '') !== ''
            && ($entry['status'] ?? null) !== 'undef';
    }

    /** PURE: the Age shown for a row: the release age, else how long the update has been seen. */
    public static function displayAgeDays(?int $policyAgeDays, bool $available,
                                         ?int $firstSeenTs, int $now): ?int {
        if ($policyAgeDays !== null) return $policyAgeDays;
        if (!$available || $firstSeenTs === null || $firstSeenTs <= 0) return null;
        return (int)floor(($now - $firstSeenTs) / 86400);
    }

    /** PURE: the same age in hours, for a release from today (the day count floors to 0). */
    public static function displayAgeHours(?int $policyAgeDays, bool $available,
                                           ?int $releaseTs, ?int $firstSeenTs, int $now): ?int {
        if ($policyAgeDays !== null && $releaseTs !== null) {
            return max(0, (int)floor(($now - $releaseTs) / 3600));
        }
        // a policy age derived from the first-seen stamp: take the hours from it too
        if ($available && $firstSeenTs !== null && $firstSeenTs > 0) {
            return max(0, (int)floor(($now - $firstSeenTs) / 3600));
        }
        return null;
    }

    /** PURE: the publish date the release-age rule reads, shared by the policy and the API. */
    public static function releaseTsOf(array $row): ?int {
        $releaseTs = $row['releaseTs'] ?? null;
        return $releaseTs === null ? null : (int)$releaseTs;
    }

    /** Policy input for a stored state row. */
    public static function policyItem(string $type, string $id, array $row): array {
        $releaseTs = self::releaseTsOf($row);
        return [
            'type' => $type,
            'id' => $id,
            'available' => (bool)($row['available'] ?? false),
            'scheme' => $row['scheme'] ?? null,
            'installedVersion' => isset($row['installedVersion']) ? (string)$row['installedVersion'] : null,
            'upstreamVersion' => isset($row['upstreamVersion']) ? (string)$row['upstreamVersion'] : null,
            'releaseTs' => $releaseTs,
            'firstSeenTs' => isset($row['firstSeenTs']) ? (int)$row['firstSeenTs'] : null,
            'actionable' => $type === 'plugin'
                ? true
                : (($row['manager'] ?? null) === 'dockerman' && !empty($row['hasTemplate'])),
        ];
    }

    // Pipeline

    /** Run a full check. Returns the process exit code. */
    public function run(bool $auto = false): int {
        $t0 = microtime(true);
        $lock = threeu_lock($this->paths['lockFile']);
        if ($lock === false) {
            threeu_log('warn', 'busy');
            return 2;
        }
        // one cache write for the whole run; the shutdown flush covers an early exit
        $this->changelog->deferWrites();
        register_shutdown_function(function () use ($lock) {
            $this->changelog->flush();
            flock($lock, LOCK_UN); fclose($lock);
        });

        if (!is_dir($this->paths['stateDir'])) @mkdir($this->paths['stateDir'], 0755, true);
        $state = threeu_json_read($this->paths['stateFile']) ?? [];
        $state['schema'] = 1;
        $state['checking'] = true;
        $state['checkingPid'] = getmypid();
        $state['lastError'] = null;
        threeu_state_write($this->paths['stateFile'], $state);
        threeu_log('info', 'check starting');

        $settings = $this->config->load();
        $errors = [];
        $exit = 0;

        if (!$this->networkUp()) {
            $state['checking'] = false; $state['checkingPid'] = null;
            $state['lastCheck'] = threeu_now_iso();
            $state['lastCheckDuration'] = (int)round(microtime(true) - $t0);
            $state['lastError'] = 'network';
            threeu_state_write($this->paths['stateFile'], $state);
            threeu_log('error', 'network down');
            $this->notifyFailure($settings, ['network down']);
            threeu_log('info', 'DONE check');
            return 4;
        }

        // what GitHub says about the token; after a 401 the run reads without it
        $this->checkToken();

        // a long silent run reads as hung: each phase announces itself
        // Plugins phase
        $installed = $this->inventory->plugins();
        $nPlugins = count($installed);
        threeu_log('info', sprintf('checking %d plugin%s...', $nPlugins, $nPlugins === 1 ? '' : 's'));
        $state['plugins'] = $this->checkPlugins($errors, $state['plugins'] ?? [], $installed);

        // Containers phase
        if ($this->inventory->dockerUp()) {
            $containers = $this->inventory->containers();
            $nContainers = count($containers);
            threeu_log('info', sprintf('checking %d container%s...',
                $nContainers, $nContainers === 1 ? '' : 's'));
            $state['containers'] = $this->checkContainers($errors, true, $state['containers'] ?? [],
                $containers);
        } else {
            foreach ($this->inventory->containers() as $name => $row) {
                // keep the stored columns through a docker outage
                $prev = $state['containers'][$name] ?? [];
                $row = is_array($prev) ? array_merge($prev, $row) : $row;
                $row['available'] = false; $row['error'] = 'docker';
                $state['containers'][$name] = $row;
            }
            $errors[] = 'docker down';
            $exit = 4;
        }

        $state['checking'] = false;
        $state['checkingPid'] = null;
        $state['lastCheck'] = threeu_now_iso();
        $state['lastCheckDuration'] = (int)round(microtime(true) - $t0);
        $state['lastError'] = $exit === 4 ? 'docker' : ($errors ? 'partial' : null);
        if ($errors && $exit === 0) $exit = 3;
        threeu_state_write($this->paths['stateFile'], $state);
        $updating = 0;
        foreach (($state['containers'] ?? []) as $row) {
            if (is_array($row) && !empty($row['available'])) $updating++;
        }
        if ($updating > 0) {
            threeu_log('info', sprintf('refreshing changelogs for %d container%s with an update available',
                $updating, $updating === 1 ? '' : 's'));
        }
        $warmed = $this->warmChangelogCache($state, $settings);
        $this->changelog->flush();
        if ($warmed > 0) {
            threeu_log('info', 'changelog cache warmed for ' . $warmed
                . ' container' . ($warmed === 1 ? '' : 's') . ' with an update available');
        }
        $this->reportTokenHealth($settings);
        // the run's verdict in one line
        threeu_log('info', self::detectedSummary($state));
        threeu_log('info', 'DONE check');

        if ($exit === 3 || $exit === 4) $this->notifyFailure($settings, $errors);

        // the worse of the two phases: a clean auto phase must not hide a failed check
        if ($auto) $exit = max($exit, $this->autoPhase($state, $settings));
        if ($exit === 0) (new Notify($settings, null, null, $this->paths))->failureCleared();
        return $exit;
    }

    /**
     * Re-read the release list of every repo with an update available (forced
     * past its 24 h window, once per repo), so the first Changelog click is a
     * cache hit. A failed refresh keeps the cached list. Returns the rows considered.
     */
    private function warmChangelogCache(array $state, array $settings): int {
        $changelog = $this->changelog;
        $done = [];
        $n = 0;
        foreach (($state['containers'] ?? []) as $row) {
            if (!is_array($row) || empty($row['available'])) continue;
            $repo = Changelog::containerRepo($row);
            if ($repo === null) continue;
            if (!isset($done[$repo])) {
                $done[$repo] = true;
                threeu_log('info', 'changelog: fetching release list for ' . $repo);
                $ok = $changelog->ghList($repo, true);
                // the tag list that turns the build's commit into its release
                $rev = (string)($row['upstreamRevision'] ?? '');
                if ($ok !== null && $rev !== '') $changelog->tagsForCommit($repo, $rev);
            } else {
                $ok = 'seen';
            }
            if ($ok === null) {
                $alt = Changelog::containerRepoProject($row);
                if ($alt !== null && !isset($done[$alt])) {
                    $done[$alt] = true;
                    $changelog->ghList($alt, true);
                }
            }
            $n++;
        }
        return $n;
    }

    /** PURE: the one line saying what the check found. */
    public static function detectedSummary(array $state): string {
        $count = function (array $rows): int {
            $n = 0;
            foreach ($rows as $row) {
                if (is_array($row) && !empty($row['available'])) $n++;
            }
            return $n;
        };
        $p = $count(is_array($state['plugins'] ?? null) ? $state['plugins'] : []);
        $c = $count(is_array($state['containers'] ?? null) ? $state['containers'] : []);
        if ($p === 0 && $c === 0) return 'no updates detected';
        $parts = [];
        if ($p > 0) $parts[] = $p . ' plugin' . ($p === 1 ? '' : 's');
        if ($c > 0) $parts[] = $c . ' container' . ($c === 1 ? '' : 's');
        return 'updates detected: ' . implode(', ', $parts);
    }

    public function selftestNetwork(): bool {
        return $this->networkUp();
    }

    // The GitHub token: what one /rate_limit answer says about it, and its probe

    /**
     * PURE: the GitHub-Authentication-Token-Expiration header as a Unix time. Classic
     * tokens send `2027-03-10 18:09:44 UTC`, fine-grained ones an offset
     * (`+0100`). Null when absent or not in either shape.
     */
    public static function parseTokenExpiry(?string $header): ?int {
        $h = trim((string)$header);
        if (preg_match('/^(\d{4}-\d{2}-\d{2}) (\d{2}:\d{2}:\d{2}) (UTC|[+-]\d{4})$/', $h, $m) !== 1) return null;
        $tz = $m[3] === 'UTC' ? '+0000' : $m[3];
        $d = DateTimeImmutable::createFromFormat('Y-m-d H:i:s O', "{$m[1]} {$m[2]} {$tz}");
        $err = DateTimeImmutable::getLastErrors();
        if ($d === false || (is_array($err) && ($err['warning_count'] > 0 || $err['error_count'] > 0))) return null;
        return $d->getTimestamp();
    }

    /**
     * PURE: X-OAuth-Scopes as a list; null when GitHub sent no such header (a
     * fine-grained token has permissions, not scopes), [] when it is empty (a
     * classic token with nothing ticked).
     */
    public static function parseTokenScopes(?string $header): ?array {
        if ($header === null) return null;
        $out = [];
        foreach (explode(',', $header) as $s) {
            $s = strtolower(trim($s));
            if ($s !== '' && preg_match('/^[a-z0-9_:]+$/', $s) === 1) $out[] = $s;
        }
        return array_values(array_unique($out));
    }

    /** PURE: one line per scope 3U does not need, with what it allows. */
    public static function tokenScopeWarnings(?array $scopes): array {
        $out = [];
        foreach ($scopes ?? [] as $s) {
            if (isset(self::TOKEN_SCOPE_NOTES[$s])) {
                $note = self::TOKEN_SCOPE_NOTES[$s];
            } elseif (str_starts_with($s, 'admin:')) {
                $note = 'full control of ' . substr($s, 6) . ' (read, write and delete)';
            } else {
                $note = 'more access than reading public release notes needs';
            }
            $out[] = "{$s}: {$note}";
        }
        return $out;
    }

    /** PURE: whole days from $now to $ts, rounded down; 0 on the last day. */
    public static function tokenDaysLeft(int $ts, int $now): int {
        return intdiv(max(0, $ts - $now), 86400);
    }

    /**
     * PURE: what one /rate_limit answer says about the token. $res is threeu_fetch's
     * result (false: no answer). result: ok, rejected, error or unreachable.
     * @return array{result:string,code:int,limit:?int,expiry:string,expires:?int,scopes:?array}
     */
    public static function fromTokenProbe($res, int $now): array {
        $out = ['result' => 'unreachable', 'code' => 0, 'limit' => null, 'expiry' => 'unknown',
                'expires' => null, 'scopes' => null];
        if (!is_array($res)) return $out;
        $code = (int)($res['code'] ?? 0);
        $out['code'] = $code;
        // 401 is GitHub's answer to an expired, revoked or mistyped token
        if ($code === 401) { $out['result'] = 'rejected'; return $out; }
        if ($code !== 200) { $out['result'] = 'error'; return $out; }
        $out['result'] = 'ok';
        $h = is_array($res['headers'] ?? null) ? $res['headers'] : [];
        $data = json_decode((string)($res['body'] ?? ''), true);
        $limit = is_array($data) ? ($data['resources']['core']['limit'] ?? null) : null;
        $out['limit'] = is_int($limit) ? $limit : null;
        $out['scopes'] = self::parseTokenScopes(isset($h['x-oauth-scopes']) ? (string)$h['x-oauth-scopes'] : null);
        if (!array_key_exists('github-authentication-token-expiration', $h)) {
            // GitHub sends the header only for a token that expires
            $out['expiry'] = 'never';
            return $out;
        }
        $exp = self::parseTokenExpiry((string)$h['github-authentication-token-expiration']);
        $date = isset($h['date']) ? strtotime((string)$h['date']) : false;
        $clock = $date !== false ? $date : $now;
        if ($exp !== null && $exp - $clock > self::TOKEN_SUSPECT_SECONDS) {
            $out['expiry'] = 'date';
            $out['expires'] = $exp;
        }
        return $out;
    }

    /**
     * PURE: what the Settings field shows beside the token: state (ok, warn,
     * error) and one short line. $res is threeu_fetch's result (false: no
     * answer). Never names the token.
     * @return array{state:string,text:string}
     */
    public static function tokenProbeView($res, int $now): array {
        $p = self::fromTokenProbe($res, $now);
        if ($p['result'] === 'rejected') {
            return ['state' => 'error', 'text' => 'Rejected (HTTP ' . $p['code'] . ')'];
        }
        if ($p['result'] === 'unreachable') {
            return ['state' => 'warn', 'text' => 'GitHub unreachable; not checked'];
        }
        if ($p['result'] === 'error') {
            return ['state' => 'warn', 'text' => 'GitHub error (HTTP ' . $p['code'] . ')'];
        }
        return ['state' => 'ok', 'text' => 'Valid'];
    }

    /**
     * PURE: what the Settings field shows beside the Docker Hub token: state and
     * one short line. $res is threeu_fetch_full's result (false: no answer).
     * @return array{state:string,text:string}
     */
    public static function dockerTokenProbeView($res): array {
        if (!is_array($res)) return ['state' => 'warn', 'text' => 'Docker Hub unreachable; not checked'];
        $code = (int)($res['code'] ?? 0);
        if ($code === 401 || $code === 403) {
            return ['state' => 'error', 'text' => 'Rejected (HTTP ' . $code . ')'];
        }
        if ($code !== 200) return ['state' => 'warn', 'text' => 'Docker Hub error (HTTP ' . $code . ')'];
        return ['state' => 'ok', 'text' => 'Valid'];
    }

    /** One /rate_limit answer for the token: it costs no rate limit. */
    private function probeToken() {
        return $this->fetcher !== null
            ? ($this->fetcher)(self::PROBE_URL)
            : threeu_fetch(self::PROBE_URL, 5, 1048576, $this->token, $this->transport);
    }

    /**
     * Ask GitHub about the token once per check: a 401 drops the token for this
     * run (one warning), so release notes still come at the anonymous limit.
     */
    private function checkToken(): void {
        if ($this->token === '') return;
        $res = $this->probeToken();
        $code = is_array($res) ? (int)($res['code'] ?? 0) : 0;
        if ($code === 401) $this->changelog->dropToken();
        elseif ($code === 200) $this->githubTokenOk = true;
    }

    /**
     * One Unraid notice when a saved token answers 401, and the notice is
     * forgotten again once that token works: a broken token is news once, not
     * every check. Only runs when a token is saved; notify.enabled gates it.
     */
    private function reportTokenHealth(array $settings): void {
        if ($this->token === '' && $this->dockerhubToken === '') return;
        $notify = new Notify($settings, null, null, $this->paths);
        if ($this->token !== '') {
            if ($this->changelog->tokenRejected()) {
                $notify->tokenBroken('github', Notify::tokenPrint($this->token));
            } elseif ($this->githubTokenOk) {
                $notify->tokenOk('github');
            }
        }
        if ($this->dockerhubToken !== '') {
            if ($this->registry->dockerhubRejected()) {
                $notify->tokenBroken('dockerhub', Notify::tokenPrint($this->dockerhubToken));
            } elseif ($this->registry->dockerhubCredentialOk()) {
                $notify->tokenOk('dockerhub');
            }
        }
    }

    /**
     * How the GitHub API sees the configured token, via the same budget-free
     * /rate_limit probe. Returns [ok, message, warnings]: ok is null when the
     * token is unset (it is optional) or the probe is unreachable (neither is a
     * token verdict), true when the token authenticates, and false when GitHub
     * rejects it. The message adds the expiry; warnings name every classic scope
     * 3U does not need.
     */
    public function selftestToken(): array {
        if ($this->token === '') return [null, 'not set (anonymous, 60/hr)', []];
        $res = $this->probeToken();
        if ($res === false) return [null, 'unreachable', []];
        $code = (int)($res['code'] ?? 0);
        if ($code === 401 || $code === 403) return [false, 'rejected (HTTP ' . $code . ')', []];
        if ($code !== 200) return [false, 'HTTP ' . $code, []];
        $p = self::fromTokenProbe($res, time());
        if ($p['expiry'] === 'never') $expiry = 'never expires';
        elseif ($p['expiry'] === 'date') $expiry = 'expires ' . gmdate('Y-m-d', (int)$p['expires']) . ' ('
            . self::tokenDaysLeft((int)$p['expires'], time()) . ' days left)';
        else $expiry = 'expiry unknown';
        $warn = array_map(fn ($w) => 'scope ' . $w, self::tokenScopeWarnings($p['scopes']));
        if ($warn) $warn[] = self::TOKEN_SCOPE_FIX;
        return [true, 'OK, ' . $expiry, $warn];
    }

    /**
     * How Docker Hub sees the configured token, via the same pull-token realm the
     * registry reads use. Returns [ok, message]: null when unset (optional) or
     * unreachable, true when Docker Hub accepts the token, false when it rejects it.
     */
    public function selftestDockerhubToken(): array {
        if ($this->dockerhubToken === '') return [null, 'not set (anonymous, 100 per 6h)'];
        if ($this->dockerhubUsername === '') return [false, 'username required'];
        $res = $this->fetcher !== null
            ? ($this->fetcher)(self::DOCKER_PROBE_URL)
            : threeu_fetch_full(self::DOCKER_PROBE_URL,
                threeu_dockerhub_headers(self::DOCKER_PROBE_URL, $this->dockerhubUsername, $this->dockerhubToken), 5, 1048576);
        if ($res === false) return [null, 'unreachable'];
        $code = (int)($res['code'] ?? 0);
        if ($code === 401 || $code === 403) return [false, 'rejected (HTTP ' . $code . ')'];
        if ($code !== 200) return [false, 'HTTP ' . $code];
        return [true, 'OK'];
    }

    /** The OS NCSI helper when loaded, else a fetch of /rate_limit (it spends no GitHub budget). */
    private function networkUp(): bool {
        if (function_exists('check_network_connectivity')) {
            return (bool)check_network_connectivity();
        }
        $probe = $this->fetcher !== null
            ? ($this->fetcher)(self::PROBE_URL)
            : threeu_fetch(self::PROBE_URL, 5, 1048576, $this->token, $this->transport);
        return $probe !== false;
    }

    /** `plugin checkall` staging, then a compare per plugin; $prev carries first-seen stamps. */
    private function checkPlugins(array &$errors, array $prev = [], ?array $installed = null): array {
        $installed ??= $this->inventory->plugins();
        $osVersion = $this->inventory->osVersion();

        $nInstalled = count($installed);
        threeu_log('info', sprintf('plugins: fetching %d upstream manifest%s (plugin checkall)',
            $nInstalled, $nInstalled === 1 ? '' : 's'));
        $this->runCmd(escapeshellarg($this->paths['pluginCli']) . ' checkall');
        threeu_log('info', 'upstream manifests staged; comparing');

        $rows = [];
        $withUrl = 0;
        $resolved = 0;
        $seen = 0;
        foreach ($installed as $id => $row) {
            $seen++;
            // heartbeat on the first, every tenth and the last, like the container loop
            if ($seen === 1 || $seen % 10 === 0 || $seen === $nInstalled) {
                threeu_log('info', sprintf('plugins: %d of %d', $seen, $nInstalled));
            }
            $parsed = Version::parse((string)$row['installedVersion']);
            $row['scheme'] = $parsed['scheme'];
            // a CalVer version dates itself, so a plugin 3U cannot check still shows an age
            $installedTs = Version::calverTs($parsed);
            $row['releaseTs'] = $installedTs;
            if (($row['pluginURL'] ?? null) === null) {
                $row['available'] = false;
                $row['warning'] = 'no-pluginURL';
                $row['upstreamVersion'] = null;
                $row['firstSeenTs'] = null;
                $rows[$id] = $row;
                continue;
            }
            $withUrl++;
            $staged = rtrim($this->paths['tmpPlugins'], '/') . '/' . $id;
            $up = Inventory::plgAttrs($staged);
            if ($up === null) {
                // an item condition, never a run failure: the OS checker silently skips a
                // .plg it could not download, so a dead pluginURL marks only its own row
                $row['available'] = false; $row['error'] = 'no-upstream';
                $row['upstreamVersion'] = null;
                $row['firstSeenTs'] = null;
                $rows[$id] = $row;
                continue;
            }
            $resolved++;
            $p = self::projectPluginUpdate($row['installedVersion'], $up['version'],
                                           $up['min'], $osVersion);
            $row['upstreamVersion'] = $up['version'];
            $row['available'] = $p['available'];
            $row['minGatePass'] = $p['minGatePass'];
            $row['scheme'] = $p['scheme'];
            /* an offered update is dated by the upstream version (null leaves the age to
               firstSeenTs); otherwise the age column is about the installed version, even
               when the upstream manifest lags behind it. */
            /* the GitHub release's date when the pluginURL names a repo that publishes
               one, else the CalVer date */
            $shown = $row['available'] ? (string)$up['version'] : (string)$row['installedVersion'];
            $repo = Changelog::repoSlug(Inventory::repoFromUrl($row['pluginURL']));
            $published = $repo !== null ? $this->changelog->releasePublishedTs($repo, $shown) : null;
            $row['releaseTs'] = $published ?? ($row['available'] ? $p['releaseTs'] : $installedTs);
            $row['firstSeenTs'] = self::firstSeen($row['available'], $prev[$id]['firstSeenTs'] ?? null);
            $rows[$id] = $row;
        }
        // nothing resolved while upstreams existed: the check itself failed (CLI, DNS, a full /tmp)
        if ($withUrl > 0 && $resolved === 0) {
            $errors[] = 'plugin upstreams unreachable';
        }
        threeu_log('info', sprintf('plugins checked (%d)', count($rows)));
        return $rows;
    }

    /**
     * First-seen stamp for an available update: the previous stamp while the
     * update stays available, now when it just appeared, null when it is gone.
     */
    private static function firstSeen(bool $available, $prevTs): ?int {
        if (!$available) return null;
        $ts = (int)$prevTs;
        return $ts > 0 ? $ts : time();
    }

    /**
     * dockerupdate refresh, then one row per container. $runDockerupdate=false
     * when the caller just ran one; $prev carries first-seen stamps; $all is the
     * inventory the caller already read (null reads it here).
     */
    public function checkContainers(array &$errors = [], bool $runDockerupdate = true,
                                    array $prev = [], ?array $all = null): array {
        if ($runDockerupdate) $this->runCmd(escapeshellarg($this->paths['dockerupdate']));
        $status = threeu_json_read($this->paths['updateStatus']) ?? [];
        $rows = [];
        $all ??= $this->inventory->containers();
        $total = count($all);
        $now = time();
        $i = 0;
        foreach ($all as $name => $row) {
            $i++;
            if ($total > 0 && ($i === 1 || $i % 10 === 0 || $i === $total)) {
                threeu_log('info', sprintf('containers: %d of %d', $i, $total));
            }
            $img = null;
            if (!empty($row['image'])) {
                $img = $this->inventory->imageInfo($row['image']);
                if ($img !== null) {
                    $row['imageSourceRepo'] = $img['sourceRepo'];
                    $row['imageVersion'] = $img['version'];
                    $row['imageRevision'] = $img['revision'] ?? null;
                    $row['localCreated'] = $img['created'];
                }
            }
            $entry = $status[$row['image']] ?? null;
            /* the OS plane skips compose rows, so 3U builds their digest pair: local from
               the image inspect, remote from a registry HEAD */
            if ($entry === null && ($row['manager'] ?? null) === 'composeman') {
                $local = $img['digest'] ?? null;
                $remote = $this->registry->manifestDigest((string)$row['image']);
                if ($local !== null && $remote !== null) {
                    $entry = ['local' => $local, 'remote' => $remote];
                }
            }
            /* Unraid's own check can fail for an image it covers (on 7.4.0 every lscr.io
               image: its token is dropped on the redirect to ghcr.io), so fill the remote
               digest from the registry and keep Unraid's local one */
            if (($row['manager'] ?? null) === 'dockerman' && !self::usableEntry($entry)) {
                $local = (is_array($entry) && ($entry['local'] ?? '') !== '') ? $entry['local'] : ($img['digest'] ?? null);
                $remote = $local === null ? null : $this->registry->manifestDigest((string)$row['image']);
                if ($remote !== null) {
                    $entry = ['local' => $local, 'remote' => $remote];
                    threeu_log('info', "check: Unraid has no remote digest for {$row['image']}; read it from the registry");
                }
            }
            $proj = self::projectContainerUpdate(is_array($entry) ? $entry : null, $row['manager']);
            $row['available'] = $proj['available'];
            $row['error'] = $proj['error'];
            $row['warning'] = $proj['warning'];
            $row['firstSeenTs'] = self::firstSeen($row['available'], $prev[$name]['firstSeenTs'] ?? null);
            $row['localDigest'] = is_array($entry) ? ($entry['local'] ?? null) : null;
            $row['remoteDigest'] = is_array($entry) ? ($entry['remote'] ?? null) : null;

            /* The registry is the source of the upstream version and build date (the
               config behind the row's own tag, or the tag sharing its digest); GitHub only
               feeds the changelog. PINNED = the running ref's tag is not a rolling word.
               The template is never read for the tag: an unapplied edit is not the
               running state. */
            $mutable = Version::mutableTag($row['tag'] ?? null);
            /* up to date: the installed image is the remote build, so its own config
               answers without a registry manifest GET (a Docker Hub pull) */
            $same = ($row['remoteDigest'] ?? '') !== '' && $row['remoteDigest'] === ($row['localDigest'] ?? null);
            $localConfig = $same && $img !== null ? [
                'version' => $img['version'] ?? null, 'created' => $img['created'] ?? null,
                'title' => $row['labels']['org.opencontainers.image.title'] ?? null,
                'refName' => $row['labels']['org.opencontainers.image.ref.name'] ?? null,
                'revision' => $img['revision'] ?? null,
            ] : null;
            $up = $this->registry->upstreamFor((string)$row['image'], $row['remoteDigest'], false, $localConfig);
            // the build date when the registry gave one
            $row['releaseTs'] = ($up['created'] ?? null) !== null
                ? (strtotime((string)$up['created']) ?: null)
                /* else the installed image's date, but only with no update offered: an
                   undated update ages from firstSeenTs, or the age hold would read a new
                   release as months old */
                : ($row['available'] ? null : (strtotime((string)($row['localCreated'] ?? '')) ?: null));
            $row['scheme'] = $mutable ? 'digest' : 'pinned';
            /* Current: a pinned row shows its template's tag (else the running tag); a
               rolling row shows the tag sharing its digest, else its own label, else the
               short digest. The tag leads because a label can be a base-image stamp. */
            if (!$mutable) {
                $row['installedVersion'] =
                    Inventory::templateTag($row['template'] ?? null) ?? $row['tag'];
            } else {
                $image = (string)$row['image'];
                $localD = (string)($row['localDigest'] ?? '');
                /* a build named before keeps that name after its tags move, and one that
                   nothing named lately is not looked up again: neither asks the registry */
                $known = $this->versions->lookup($image, $localD, $now);
                $named = $known['name'];
                $how = 'registry';
                if (!$known['hit']) {
                    $named = $this->registry->versionForDigest($image, $localD)
                        ?? $this->registry->versionForBuild($image,
                            isset($row['localCreated']) ? (string)$row['localCreated'] : null);
                }
                $current = $named
                    ?? Version::ownVersion($row['imageVersion'] ?? null,
                        $row['labels']['org.opencontainers.image.title'] ?? null,
                        substr($image, (int)strrpos($image, '/') + 1),
                        $row['labels']['org.opencontainers.image.ref.name'] ?? null);
                // the commit label costs a GitHub request: only when the image's own label names nothing
                if ($current === null && !$known['hit'] && ($named = $this->revisionTag($row)) !== null) {
                    $how = 'revision';
                    $current = $named;
                }
                $current ??= self::digestToken($localD, (string)($row['tag'] ?? ''));
                /* both cells would print the same version (`6.4.4` -> `6.4.4`): show the
                   most precise tag each digest carries instead (a remembered name stays) */
                $remote = $row['remoteDigest'] ?? null;
                $local = $row['localDigest'] ?? null;
                if ($up['version'] !== null && $current !== null
                    && $remote !== null && $local !== null && (string)$remote !== (string)$local
                    && Version::sameRelease((string)$up['version'], (string)$current)) {
                    $up = $this->registry->upstreamFor($image, $remote, true);
                    if (!$known['hit']) {
                        $current = $this->registry->versionForDigest($image, (string)$local, true) ?? $current;
                    }
                }
                // the label is re-read on every check for free: only a looked-up name is kept
                if (!$known['hit']) $this->versions->remember($image, $localD, $named !== null ? $current : null, $how, $now);
                $row['installedVersion'] = $current;
            }
            // no release tag names the digest: `latest:423752`, never an empty cell
            $row['upstreamVersion'] = $up['version'];
            // what the changelog finds the release by: the build's commit and its own version label
            $row['upstreamRevision'] = $up['revision'] ?? null;
            $row['upstreamLabel'] = $up['label'] ?? null;
            if ($row['upstreamVersion'] === null && (string)($row['remoteDigest'] ?? '') !== '') {
                $row['upstreamVersion'] = self::digestToken(
                    (string)$row['remoteDigest'], (string)($row['tag'] ?? ''));
            }
            $rows[$name] = $row;
        }
        // a throttled repo's rows may show a stale label: say so
        foreach ($rows as $name => $row) {
            if ($this->registry->repoRateLimited((string)($row['image'] ?? ''))) {
                $rows[$name]['rateLimited'] = true;
            }
        }
        // names are kept for the builds still installed only, and written once, on a change
        $this->versions->keepOnly(array_map(fn ($r) => [(string)($r['image'] ?? ''), (string)($r['localDigest'] ?? '')],
            array_values($rows)));
        $this->versions->save();
        threeu_log('info', sprintf('containers checked (%d)', count($rows)));
        return $rows;
    }

    /** The release tag on the commit the installed image was built from (its revision label), or null. */
    private function revisionTag(array $row): ?string {
        $rev = (string)($row['imageRevision'] ?? '');
        $repo = Changelog::containerRepo($row);
        if ($rev === '' || $repo === null) return null;
        foreach ($this->changelog->tagsForCommit($repo, $rev) as $tag) {
            if (Version::releaseTag($tag)) return $tag;
        }
        return null;
    }

    /** `<tag>:<short digest>`, the cell for a build no release names; the frontend shows the digest part. */
    private static function digestToken(string $digest, string $tag): string {
        if ($digest === '') return $tag;
        $short = (string)threeu_short_digest($digest);
        return $tag !== '' ? $tag . ':' . $short : $short;
    }

    /** --auto: the auto-eligible items, plugins first, then the notices. */
    private function autoPhase(array $state, array $settings): int {
        threeu_log('info', 'starting automatic updates');
        $now = time();

        $plan = ['plugins' => [], 'containers' => []];
        $flagged = ['plugins' => [], 'containers' => []];
        foreach (['plugins' => 'plugin', 'containers' => 'container'] as $key => $type) {
            foreach ($state[$key] ?? [] as $id => $row) {
                $pol = Policy::evaluate(self::policyItem($type, $id, $row), $settings, $now);
                if (!$pol['flagged']) continue;
                $flagged[$key][] = $row + ['id' => $id];
                if ($pol['autoEligible']) {
                    $plan[$key][] = [
                        'id' => $id, 'name' => $row['name'] ?? $id,
                        'from' => $row['installedVersion'] ?? null,
                        'to' => $row['upstreamVersion'] ?? null,
                        'digest' => $row['remoteDigest'] ?? null,
                    ];
                }
            }
        }

        $notify = new Notify($settings, null, null, $this->paths);
        // what the check found is told first, before anything is applied
        $notify->updatesFound($flagged['plugins'], $flagged['containers']);
        // nothing to apply: keep lastUpdate, so a failed manual update survives the scheduled run
        if (!$plan['plugins'] && !$plan['containers']) {
            threeu_log('info', 'DONE auto: ' . Updater::doneSummary([], [], [], []));
            return 0;
        }

        $updater = new Updater($this->paths, $this->executor, null);
        $res = $updater->runAuto($plan);

        // already at the staged version: a skip, never reported or notified as an update
        $updated = array_filter($res['results'], fn ($r) => $r['ok'] && empty($r['skipped']));
        $alreadyCurrent = array_filter($res['results'], fn ($r) => !empty($r['skipped']));
        $failed = array_filter($res['results'], fn ($r) => !$r['ok']);
        if ($updated) {
            threeu_log('info', 'updated ' . implode(', ', array_column($updated, 'name')));
        }

        // refresh the digests after container updates and rewrite those rows
        if (array_filter($res['results'], fn ($r) => $r['type'] === 'container' && $r['ok'])) {
            $updater->refreshContainers();
            $err = [];
            $prevContainers = $state['containers'] ?? [];
            $state['containers'] = $this->checkContainers($err, false, $prevContainers);
            threeu_state_write($this->paths['stateFile'], $state);
        }

        // recordRun re-reads state.json, so it keeps the container rewrite above
        $idsOf = fn (string $type) => array_column(
            array_values(array_filter($res['results'], fn ($r) => $r['type'] === $type)), 'id');
        $failedOutcomes = [];
        foreach ($failed as $row) {
            $failedOutcomes[$row['id']] = ['exit' => (int)($row['exit'] ?? 0),
                                           'reason' => (string)($row['reason'] ?? '')];
        }
        $updater->recordRun('auto',
            ['plugin' => $idsOf('plugin'), 'container' => $idsOf('container')],
            array_values(array_column($updated, 'id')),
            array_values(array_column($alreadyCurrent, 'id')),
            $failedOutcomes);

        $notify->autoUpdated($updated);
        $attemptedIds = array_column($res['results'], 'id');
        $updatedIds = array_values(array_column($updated, 'id'));
        $skippedIds = array_values(array_column($alreadyCurrent, 'id'));
        // nobody watches an unattended run: the console, syslog and a notice name each failure
        Updater::report($attemptedIds, $updatedIds, $skippedIds, $failedOutcomes);
        threeu_log('info', 'DONE auto: '
            . Updater::doneSummary($attemptedIds, $updatedIds, $skippedIds, $failedOutcomes));
        if ($failed) {
            $notify->failure(array_map(
                fn ($r) => sprintf('%s: %s', $r['id'], (string)($r['reason'] ?? 'update failed')),
                array_values($failed)));
        }
        return $failed ? 3 : 0;
    }

    private function notifyFailure(array $settings, array $errors): void {
        (new Notify($settings, null, null, $this->paths))->failure($errors);
    }
}
