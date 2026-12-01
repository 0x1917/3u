<?php
/**
 * 3U — Update execution through the OS primitives: `plugin update <id>` and
 * `update_container`. Not `multiplugin`: it always exits 0. Every parameter
 * is escapeshellarg'd.
 */
final class Updater {
    /** The OS's line-exact refusal of a same-version reinstall: the row is stale, not broken. */
    public const ALREADY_CURRENT = 'Not reinstalling same version';

    private array $paths;
    /** @var ?callable fn(string $cmd): array{0:string,1:int} */
    private $executor;
    /** @var ?callable fn(string $line): void */
    private $pub;
    /** Built lazily and cache-only: the update path must not wait on the network. */
    private ?Registry $registry = null;
    private ?Registry $registryInjected = null;
    private ?ImageVersions $versions = null;

    public function __construct(array $pathOverrides = [], ?callable $executor = null, ?callable $pub = null,
                                ?Registry $registry = null) {
        $this->paths = threeu_paths($pathOverrides);
        $this->executor = $executor;
        $this->pub = $pub;
        $this->registryInjected = $registry;
    }

    private function registry(): Registry {
        if ($this->registry === null) {
            $this->registry = $this->registryInjected
                ?? new Registry(new Changelog($this->paths));
            $this->registry->cacheOnly(true);
        }
        return $this->registry;
    }

    private function run(string $cmd): array {
        if ($this->executor !== null) return ($this->executor)($cmd);
        $out = [];
        $code = 0;
        @exec($cmd . ' 2>&1', $out, $code);
        return [implode("\n", $out), $code];
    }

    private function say(string $line): void {
        if ($this->pub !== null) ($this->pub)($line);
        else threeu_pub($line);
    }

    /**
     * The installed (/var/log/plugins) and staged (/tmp/plugins) manifest versions.
     * @return array{installed:?string,staged:?string}
     */
    public function localVersions(string $id): array {
        $none = ['installed' => null, 'staged' => null];
        if (!self::validId($id)) return $none;
        $installed = Inventory::plgAttrs(rtrim($this->paths['varLogPlugins'], '/') . '/' . $id);
        $staged = Inventory::plgAttrs(rtrim($this->paths['tmpPlugins'], '/') . '/' . $id);
        return [
            'installed' => isset($installed['version']) ? (string)$installed['version'] : null,
            'staged' => isset($staged['version']) ? (string)$staged['version'] : null,
        ];
    }

    /**
     * Re-read the attempted plugin rows from the manifests on the server now, so a row
     * that caught up stops being advertised. Local files only.
     * @return array<string,array>
     */
    public function reconcilePluginRows(array $rows, array $ids): array {
        foreach ($ids as $id) {
            if (!isset($rows[$id]) || !is_array($rows[$id])) continue;
            $v = $this->localVersions((string)$id);
            if ($v['installed'] === null && $v['staged'] === null) continue;
            if ($v['installed'] !== null) $rows[$id]['installedVersion'] = $v['installed'];
            if ($v['staged'] !== null) $rows[$id]['upstreamVersion'] = $v['staged'];
            if ($v['installed'] === null || $v['staged'] === null) continue;
            $pending = Version::compare($v['staged'], $v['installed']) > 0
                && (bool)($rows[$id]['minGatePass'] ?? true);
            $rows[$id]['available'] = $pending;
            if (!$pending) {
                // a current plugin still dates its version, as the check does
                $rows[$id]['releaseTs'] = Version::calverTs(Version::parse($v['installed']));
                $rows[$id]['firstSeenTs'] = null;
            }
        }
        return $rows;
    }

    /**
     * Mark the updated containers current without a check: localDigest takes the
     * installed remoteDigest, installedVersion comes from the image label, and
     * releaseTs stays so the age column keeps counting. Local reads only.
     * @param string[] $updated the container names this run updated
     * @return array<string,array>
     */
    public function reconcileContainerRows(array $rows, array $updated): array {
        foreach ($updated as $name) {
            if (!isset($rows[$name]) || !is_array($rows[$name])) continue;
            $rows[$name]['available'] = false;
            $rows[$name]['firstSeenTs'] = null;
            $remote = $rows[$name]['remoteDigest'] ?? null;
            if (is_string($remote) && $remote !== '') {
                $rows[$name]['localDigest'] = $remote;
            }
            /* the check named the build it offered (Upstream, for the remote digest): when
               the pull installed exactly that digest, the name is the installed build's,
               kept for when the tags move on; a re-push since the check names nothing */
            $image = (string)($rows[$name]['image'] ?? '');
            $offered = $rows[$name]['upstreamVersion'] ?? null;
            $pulled = $this->repoDigests($image);
            if (is_string($remote) && in_array($remote, $pulled, true) && is_string($offered)
                && $offered !== '' && preg_match('/^[^:\s]+:[0-9a-f]{6}$/i', $offered) !== 1) {
                $rows[$name]['installedVersion'] = $offered;
                foreach ($pulled as $d) $this->versions()->remember($image, $d, $offered, 'update', time());
                continue;
            }
            $label = $this->localImageVersion($image);
            if ($label !== null) {
                $rows[$name]['installedVersion'] = $label;
            } else {
                /* no version label: name the tag that shares the new digest from the stored
                   tag map; a miss waits for the next check */
                $digest = $rows[$name]['localDigest'] ?? null;
                if (is_string($digest) && $digest !== '') {
                    $tag = $this->registry()->versionForDigest(
                        (string)($rows[$name]['image'] ?? ''), $digest);
                    if ($tag !== null) $rows[$name]['installedVersion'] = $tag;
                }
            }
        }
        if ($this->versions !== null) $this->versions->save();
        return $rows;
    }

    /** Read when first needed, so it sees what a check of the same run just wrote. */
    private function versions(): ImageVersions {
        return $this->versions ??= new ImageVersions($this->paths['imageVersionsFile']);
    }

    /** @return string[] every digest the local image was pulled under (`sha256:…`) */
    private function repoDigests(string $image): array {
        if ($image === '') return [];
        [$out, $code] = $this->run('docker image inspect ' . escapeshellarg($image)
            . ' --format ' . escapeshellarg('{{json .RepoDigests}}'));
        if ($code !== 0) return [];
        $digests = [];
        foreach ((array)json_decode(trim((string)$out), true) as $rd) {
            $at = strpos((string)$rd, '@');
            if ($at !== false) $digests[] = substr((string)$rd, $at + 1);
        }
        return array_values(array_unique($digests));
    }

    /** The image's own version label, or null when it is not version-shaped. */
    private function localImageVersion(string $image): ?string {
        if ($image === '') return null;
        $fmt = '{{index .Config.Labels "org.opencontainers.image.version"}}';
        [$out, $code] = $this->run('docker image inspect ' . escapeshellarg($image)
            . ' --format ' . escapeshellarg($fmt));
        if ($code !== 0) return null;
        $label = trim($out);
        if ($label === '' || $label === '<no value>' || $label === 'null') return null;
        $basename = substr($image, (int)strrpos($image, '/') + 1);
        return Version::ownVersion($label, null, $basename, null);
    }

    /**
     * Reconcile this run's rows and record the outcome as state.json.lastUpdate,
     * the one place a failed run leaves a trace once the page is gone.
     * @param array<string,string[]> $attemptedByType type => ids
     * @param string[] $skipped ids already current
     * @param array<string,array{exit:int,reason:string}> $failures id => outcome
     * @return array the record written
     */
    public function recordRun(string $mode, array $attemptedByType,
                              array $updated, array $skipped, array $failures): array {
        $state = threeu_json_read($this->paths['stateFile']) ?? [];
        // the rows as the run found them: the history's "from" versions
        $before = ['plugin' => (array)($state['plugins'] ?? []), 'container' => (array)($state['containers'] ?? [])];
        if (isset($state['plugins']) && is_array($state['plugins'])
            && !empty($attemptedByType['plugin'])) {
            $state['plugins'] = $this->reconcilePluginRows($state['plugins'], $attemptedByType['plugin']);
        }
        // `updated` holds both types: intersect to get this run's containers
        if (isset($state['containers']) && is_array($state['containers'])
            && !empty($attemptedByType['container'])) {
            $done = array_values(array_intersect(
                $attemptedByType['container'], $updated));
            if ($done) {
                $state['containers'] = $this->reconcileContainerRows($state['containers'], $done);
            }
        }
        $attempted = [];
        foreach ($attemptedByType as $ids) {
            foreach ($ids as $id) { $attempted[] = (string)$id; }
        }
        $record = [
            'ts' => threeu_now_iso(),
            'mode' => $mode,
            'attempted' => array_values($attempted),
            'updated' => array_values($updated),
            'skipped' => array_values($skipped),
            'failures' => [],
        ];
        foreach ($failures as $id => $f) {
            $record['failures'][] = [
                'id' => (string)$id,
                'exit' => (int)($f['exit'] ?? 0),
                'reason' => (string)($f['reason'] ?? ''),
            ];
        }
        $state['lastUpdate'] = $record;
        threeu_state_write($this->paths['stateFile'], $state);
        $after = ['plugin' => (array)($state['plugins'] ?? []), 'container' => (array)($state['containers'] ?? [])];
        (new History($this->paths['historyFile']))->append(History::entriesFor(
            $record['ts'], $mode, $attemptedByType, $before, $after, $updated, $failures));
        return $record;
    }

    /** `RESULT <ok|partial|failed> <updated>/<attempted>[ failed=<n>][ (<n> already up to date)]`. PURE. */
    public static function resultLine(array $attempted, array $updated,
                                      array $skipped, array $failures): string {
        $status = $failures ? ($updated ? 'partial' : 'failed') : 'ok';
        $line = sprintf('RESULT %s %d/%d', $status, count($updated), count($attempted));
        if ($failures) $line .= ' failed=' . count($failures);
        if ($skipped) $line .= ' (' . count($skipped) . ' already up to date)';
        return $line;
    }

    /** The human half of the DONE line: the counts and the next step. PURE. */
    public static function doneSummary(array $attempted, array $updated,
                                       array $skipped, array $failures): string {
        $attemptedN = count($attempted);
        $updatedN = count($updated);
        $skippedN = count($skipped);
        $failedN = count($failures);
        if ($attemptedN === 0) return 'no updates were applied';
        $line = sprintf('%d of %d updated', $updatedN, $attemptedN);
        if ($failedN) $line .= sprintf(', %d failed', $failedN);
        if ($skippedN) $line .= sprintf(', %d already up to date', $skippedN);
        if ($failedN) {
            return $line . ($failedN === 1
                ? '. See the failure reason above, then retry that item.'
                : '. See the failure reasons above, then retry those items.');
        }
        return $line . '. Nothing else to do.';
    }

    /**
     * The per-item skip and failure lines and the RESULT line, published before
     * DONE. A failure also goes to syslog, so it outlives the page.
     * @param string[] $skipped ids already current
     * @param array<string,array{exit:int,reason:string}> $failures id => outcome
     */
    public static function report(array $attempted, array $updated,
                                  array $skipped, array $failures): void {
        foreach ($skipped as $id) {
            threeu_log('info', "skipped {$id}: already up to date");
        }
        foreach ($failures as $id => $f) {
            $line = sprintf('%s exit=%d: %s', $id, (int)($f['exit'] ?? 0), (string)($f['reason'] ?? ''));
            threeu_log('error', 'failed ' . $line);
            threeu_logger('update failed ' . $line);
        }
        // a scheduled run's console goes nowhere: syslog is the record of what it changed
        foreach ($updated as $id) threeu_logger("updated {$id}");
        if ($attempted) threeu_logger('update run: ' . self::doneSummary($attempted, $updated, $skipped, $failures));
        threeu_log('info', self::resultLine($attempted, $updated, $skipped, $failures));
    }

    /** The child's last non-empty line: the only failure reason there is. */
    private static function reasonOf(string $out): string {
        $lines = preg_split('/\r\n|\r|\n/', $out) ?: [];
        for ($i = count($lines) - 1; $i >= 0; $i--) {
            $line = trim((string)$lines[$i]);
            if ($line === '') continue;
            return strlen($line) > 200 ? substr($line, 0, 199) . '…' : $line;
        }
        return '';
    }

    /** The child's last 20 output lines, as `<id>: <line>` errors (a failing pull's reason is at the end). */
    private function publishFailure(string $id, string $out): void {
        $lines = preg_split('/\r\n|\r|\n/', $out) ?: [];
        $kept = [];
        foreach ($lines as $line) {
            $line = trim((string)$line);
            if ($line !== '') $kept[] = $line;
        }
        foreach (array_slice($kept, -20) as $line) {
            $this->say(threeu_log_line('error', "{$id}: {$line}") . "\n");
        }
    }

    public function updatePlugin(string $id): array {
        if (!self::validId($id)) {
            return ['ok' => false, 'exit' => 1, 'error' => 'invalid-id', 'output' => '',
                    'skipped' => false, 'reason' => 'invalid id'];
        }
        $v = $this->localVersions($id);
        // the installed version already equals the staged one: the OS would only refuse
        if ($v['installed'] !== null && $v['staged'] !== null && $v['installed'] === $v['staged']) {
            return ['ok' => true, 'exit' => 0, 'output' => '', 'skipped' => true,
                    'reason' => 'already-current', 'installed' => $v['installed'], 'staged' => $v['staged']];
        }
        $this->say(threeu_log_line('info', "updating plugin {$id} …") . "\n");
        $cmd = escapeshellarg($this->paths['pluginCli']) . ' update ' . escapeshellarg($id);
        [$out, $code] = $this->run($cmd);
        // the OS's own refusal outranks a preflight that could not compare
        if ($code !== 0 && str_contains($out, self::ALREADY_CURRENT)) {
            return ['ok' => true, 'exit' => 0, 'output' => $out, 'skipped' => true,
                    'reason' => 'already-current', 'installed' => $v['installed'], 'staged' => $v['staged']];
        }
        if ($code !== 0) {
            $this->publishFailure($id, $out);
            return ['ok' => false, 'exit' => $code, 'output' => $out, 'skipped' => false,
                    'reason' => self::reasonOf($out)];
        }
        return ['ok' => true, 'exit' => 0, 'output' => $out, 'skipped' => false, 'reason' => ''];
    }

    /** One `plugin update <id>` per item, split on each real exit code. */
    public function updatePlugins(array $ids): array {
        $ids = array_values(array_filter($ids, [self::class, 'validId']));
        if (!$ids) {
            return ['ok' => true, 'exit' => 0, 'attempted' => [], 'updated' => [],
                    'skipped' => [], 'failures' => [], 'reasons' => [], 'output' => ''];
        }
        // exit 0 all updated, else 3; skipped is the third outcome (already current)
        $updated = []; $skipped = []; $failures = []; $reasons = []; $out = [];
        foreach ($ids as $id) {
            $r = $this->updatePlugin($id);
            if ($r['output'] !== '') $out[] = $r['output'];
            if ($r['skipped'] ?? false) { $skipped[] = $id; continue; }
            if ($r['ok']) { $updated[] = $id; continue; }
            $failures[] = $id;
            $reasons[$id] = ['exit' => (int)($r['exit'] ?? 0), 'reason' => (string)($r['reason'] ?? '')];
        }
        return [
            'ok' => !$failures,
            'exit' => $failures ? 3 : 0,
            'attempted' => $ids,
            'updated' => $updated,
            'skipped' => $skipped,
            'failures' => $failures,
            'reasons' => $reasons,
            'output' => implode("\n", $out),
        ];
    }

    /** One container via update_container (replays its dockerMan template). */
    public function updateContainer(string $name): array {
        if (!self::validId($name)) {
            return ['ok' => false, 'exit' => 1, 'error' => 'invalid-id', 'output' => '',
                    'skipped' => false, 'reason' => 'invalid id'];
        }
        /* update_container exits 0 with "Configuration not found" when there is no
           template, so refuse a compose or untemplated row before the shell */
        $state = threeu_json_read($this->paths['stateFile']) ?? [];
        $row = ($state['containers'] ?? [])[$name] ?? null;
        if (is_array($row)) {
            if (($row['manager'] ?? 'none') === 'composeman') {
                return ['ok' => false, 'exit' => 1, 'output' => '', 'skipped' => false,
                        'reason' => 'compose-managed'];
            }
            if (empty($row['hasTemplate'])) {
                return ['ok' => false, 'exit' => 1, 'output' => '', 'skipped' => false,
                        'reason' => 'no-template'];
            }
        }
        $this->say(threeu_log_line('info', "updating container {$name} …") . "\n");
        $before = $this->containerImage($name);
        /* update_container tells only the webGUI why a pull failed, and exits 0: pull
           first with its own code, so a refusal keeps Docker's words (2 = cannot try) */
        [$pullOut, $pullCode] = $this->run(escapeshellarg($this->paths['pullImage']) . ' ' . escapeshellarg($name));
        if ($pullCode === 1) {
            $this->publishFailure($name, $pullOut);
            return ['ok' => false, 'exit' => 1, 'output' => $pullOut, 'skipped' => false,
                    'reason' => self::reasonOf($pullOut)];
        }
        $cmd = escapeshellarg($this->paths['updateContainer']) . ' ' . escapeshellarg($name);
        [$out, $code] = $this->run($cmd);
        if ($code !== 0) {
            $this->publishFailure($name, $out);
            return ['ok' => false, 'exit' => $code, 'output' => $out, 'skipped' => false,
                    'reason' => self::reasonOf($out)];
        }
        /* update_container exits 0 even when its pull fails (it skips the container and
           reports to the webGUI only), so an update must leave the container on another
           image, or on the build the check offered (a stale row that was already current) */
        $remote = is_array($row) ? ($row['remoteDigest'] ?? null) : null;
        if ($before !== null && $this->containerImage($name) === $before
            && !(is_string($remote) && in_array($remote, $this->repoDigests((string)($row['image'] ?? '')), true))) {
            $this->publishFailure($name, $out);
            $reason = 'still on the same image after update_container: the pull did not complete';
            $this->say(threeu_log_line('error', "{$name}: {$reason}") . "\n");
            return ['ok' => false, 'exit' => 0, 'output' => $out, 'skipped' => false, 'reason' => $reason];
        }
        return ['ok' => true, 'exit' => 0, 'output' => $out, 'skipped' => false, 'reason' => ''];
    }

    /** The image ID the container runs, or null when Docker cannot say. */
    private function containerImage(string $name): ?string {
        [$out, $code] = $this->run('docker inspect --format ' . escapeshellarg('{{.Image}}') . ' ' . escapeshellarg($name));
        $id = trim((string)$out);
        return ($code === 0 && str_starts_with($id, 'sha256:')) ? $id : null;
    }

    /** `update_container` per item, in order. */
    public function updateContainers(array $names): array {
        $names = array_values(array_filter($names, [self::class, 'validId']));
        if (!$names) {
            return ['ok' => true, 'exit' => 0, 'attempted' => [], 'updated' => [],
                    'skipped' => [], 'failures' => [], 'reasons' => []];
        }
        // no local preflight for containers: skipped stays empty, same shape as plugins
        $updated = []; $failures = []; $reasons = [];
        foreach ($names as $n) {
            $r = $this->updateContainer($n);
            if ($r['ok']) { $updated[] = $n; continue; }
            $failures[] = $n;
            $reasons[$n] = ['exit' => (int)($r['exit'] ?? 0), 'reason' => (string)($r['reason'] ?? '')];
        }
        return ['ok' => !$failures, 'exit' => $failures ? 3 : 0, 'attempted' => $names,
                'updated' => $updated, 'skipped' => [], 'failures' => $failures, 'reasons' => $reasons];
    }

    /** The auto-eligible items, plugins first. */
    public function runAuto(array $plan): array {
        $results = [];
        foreach (['plugin', 'container'] as $type) {
            foreach ($plan[$type . 's'] ?? [] as $item) {
                $id = (string)$item['id'];
                $this->say(threeu_log_line('info', "auto-updating {$id} …") . "\n");
                $r = $type === 'plugin' ? $this->updatePlugin($id) : $this->updateContainer($id);
                $results[] = ['id' => $id, 'name' => $item['name'] ?? $id, 'type' => $type,
                              'ok' => (bool)$r['ok'],
                              'skipped' => (bool)($r['skipped'] ?? false),
                              'exit' => (int)($r['exit'] ?? 0),
                              'reason' => (string)($r['reason'] ?? ''),
                              'from' => $item['from'] ?? null, 'to' => $item['to'] ?? null,
                              'digest' => $item['digest'] ?? null];
            }
        }
        return ['results' => $results];
    }

    /** A fresh `dockerupdate` digest pass. */
    public function refreshContainers(): array {
        $cmd = escapeshellarg($this->paths['dockerupdate']);
        [$out, $code] = $this->run($cmd);
        return ['ok' => $code === 0, 'output' => $out];
    }

    /** Filename-safe with an alphanumeric first character, so an id is never an option (-x) or a path step. */
    public static function validId(string $id): bool {
        return (bool)preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*$/', $id);
    }
}
