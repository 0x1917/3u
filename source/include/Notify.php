<?php
/**
 * 3U — Notifications, through the dynamix notify script with an explicit
 * importance+bitmask and the /ThreeU link. Summaries are ticketless (the OS -x
 * ticket dedupes per BOOT), so 3U dedupes itself:
 *  - updates available: only updates not yet in the announced ledger;
 *  - auto-update and failure: a content signature in the RAM state dir.
 */
final class Notify {
    /** The notify event; with no ticket the record is named by the send second,
     *  so two notices in one second would collide (a run never sends that fast). */
    private const EVENT = 'Unraid Update Utility';

    private array $settings;
    private string $script;
    private array $paths;
    /** @var ?callable fn(string $cmd): int exit code */
    private $executor;
    /** The sent signatures, read once per instance. */
    private ?array $sigState = null;

    public function __construct(array $settings, ?string $script = null, ?callable $executor = null,
                                ?array $pathOverrides = null) {
        $this->settings = $settings;
        $this->executor = $executor;
        $this->paths = threeu_paths($pathOverrides ?? []);
        $this->script = $script ?? $this->paths['notifyScript'];
    }

    private function exec(string $cmd): int {
        if ($this->executor !== null) return (int)($this->executor)($cmd);
        $code = 0;
        @exec($cmd . ' 2>/dev/null', $o, $code);
        return $code;
    }

    /** Beside state.json in RAM: a reboot clears it, and the first run after a reboot notifies again. */
    private function sigFile(): string {
        return $this->paths['stateDir'] . '/notify-sig.json';
    }

    private function shouldSend(string $kind, string $sig): bool {
        if ($this->sigState === null) {
            $this->sigState = threeu_json_read($this->sigFile()) ?? [];
        }
        return ($this->sigState[$kind] ?? null) !== $sig;
    }

    private function markSent(string $kind, string $sig): void {
        $state = $this->sigState ?? (threeu_json_read($this->sigFile()) ?? []);
        $state[$kind] = $sig;
        threeu_state_write($this->sigFile(), $state);
        $this->sigState = $state;
    }

    /**
     * Run the notify script; arguments escaped, the bitmask is 1 browser, 2 email,
     * 4 agents. $singleTicket adds -x, which makes every later call with the same
     * event a no-op until reboot, so a notice that must land each time omits it.
     * @return int exit code of the notify script
     */
    public function send(string $subject, string $desc, string $detail = '', ?string $importance = null, bool $singleTicket = true, string $event = self::EVENT): int {
        $cfg = $this->settings['notify'] ?? [];
        $imp = $importance ?? 'normal';
        $bits = (int)($cfg['bitmask'] ?? 5);
        $cmd = escapeshellarg($this->script)
            . ' -e ' . escapeshellarg($event)
            . ' -s ' . escapeshellarg($subject)
            . ' -d ' . escapeshellarg($desc)
            . ($detail !== '' ? ' -m ' . escapeshellarg($detail) : '')
            . ' -i ' . escapeshellarg($imp . ' ' . $bits)
            . ' -l ' . escapeshellarg('/ThreeU')
            . ($singleTicket ? ' -x' : '');
        /* without -x the notify script names the record by the send second and skips
           a second notice of the same event in that second: never send two in one */
        static $lastSecond = 0;
        if (!$singleTicket) {
            while (time() === $lastSecond) usleep(50000);
            $lastSecond = time();
        }
        return $this->exec($cmd);
    }

    /** Plugin rows titled the way the UI row is (Inventory::pluginDisplayName), so the two never disagree. */
    private static function displayPlugins(array $rows, string $pluginsRoot): array {
        foreach ($rows as $i => $r) {
            $rows[$i]['name'] = Inventory::pluginDisplayName(
                (string)($r['id'] ?? ''), $r['name'] ?? null, $pluginsRoot);
        }
        return $rows;
    }

    /** A heading and bullets per item type; an empty type gets no heading. */
    private static function bulletSections(array $plugins, array $containers, callable $line): string {
        $out = [];
        if ($plugins) {
            $out[] = 'Plugins:';
            foreach ($plugins as $r) { $out[] = '- ' . $line($r); }
        }
        if ($containers) {
            if ($out) { $out[] = ''; }
            $out[] = 'Containers:';
            foreach ($containers as $r) { $out[] = '- ' . $line($r); }
        }
        return implode("\n", $out);
    }

    /** "1 plugin", "2 plugins". */
    private static function counted(int $n, string $noun): string {
        return $n . ' ' . $noun . ($n === 1 ? '' : 's');
    }

    /** "3 updates available (2 plugins, 1 container)", shared with the test notice. */
    private static function countLine(int $plugins, int $containers): string {
        $n = $plugins + $containers;
        return sprintf('%d %s available (%s, %s)',
            $n, ($n === 1 ? 'update' : 'updates'),
            self::counted($plugins, 'plugin'), self::counted($containers, 'container'));
    }

    /** "3U: Updates Available", with the counts in the description. */
    public function updatesFound(array $availablePlugins, array $availableContainers): int {
        if (empty($this->settings['notify']['enabled'] ?? true)) return -1;
        $ledger = threeu_json_read($this->ledgerFile()) ?? [];
        $next = [];
        $scan = function (string $type, array $rows) use ($ledger, &$next): array {
            $out = [];
            foreach ($rows as $r) {
                $id = (string)($r['id'] ?? '');
                if ($id === '') continue;
                $key = $type . ':' . $id;
                $mark = self::updateMark($r);
                $next[$key] = $mark;
                if (($ledger[$key] ?? null) !== $mark) $out[] = $r;
            }
            return $out;
        };
        $newPlugins = $scan('plugin', $availablePlugins);
        $newContainers = $scan('container', $availableContainers);
        ksort($next);
        $p = count($newPlugins); $c = count($newContainers);
        if ($p + $c === 0) {
            // nothing new: still drop updates that are gone, so the ledger never grows with history
            if (!self::sameLedger($ledger, $next)) threeu_state_write($this->ledgerFile(), $next);
            return -1;
        }
        $names = fn ($r) => (string)($r['name'] ?? $r['id']);
        $detail = self::bulletSections(
            self::displayPlugins($newPlugins, $this->paths['docroot'] . '/plugins'),
            $newContainers, $names);
        $desc = self::countLine($p, $c);
        $code = $this->send('3U: Updates Available', $desc,
                            $detail, 'normal', false, self::EVENT);
        // only a delivered notice advances the ledger: a failed send stays new
        if ($code === 0) threeu_state_write($this->ledgerFile(), $next);
        return $code;
    }

    /**
     * Updates already announced, keyed by version label + remote digest: a rebuild
     * or a new version is news again. Kept across a clean reboot (event/stopping).
     */
    private function ledgerFile(): string {
        return $this->paths['ledgerFile'];
    }

    private static function updateMark(array $row): string {
        return (string)($row['upstreamVersion'] ?? '') . '|' . (string)($row['remoteDigest'] ?? '');
    }

    private static function sameLedger(array $a, array $b): bool {
        if (count($a) !== count($b)) return false;
        foreach ($a as $k => $v) {
            if (($b[$k] ?? null) !== $v) return false;
        }
        return true;
    }

    /** Names only, never versions: the notice is read at a glance on a phone. */
    public function autoUpdated(array $results): int {
        if (empty($this->settings['notify']['enabled'] ?? true)) return -1;
        $ok = array_values(array_filter($results, fn ($r) => !empty($r['ok'])));
        if (!$ok) return -1;
        /* the signature (never the text) carries each item's target release: the
           same item updated to a new release is a new notice */
        $ids = array_map(fn ($r) => (string)($r['id'] ?? $r['name'])
            . '@' . (string)($r['to'] ?? '') . '|' . (string)($r['digest'] ?? ''), $ok);
        sort($ids);
        $sig = sha1('auto|' . implode(',', $ids));
        if (!$this->shouldSend('auto', $sig)) return -1;
        $plugins = array_values(array_filter($ok, fn ($r) => ($r['type'] ?? '') === 'plugin'));
        $containers = array_values(array_filter($ok, fn ($r) => ($r['type'] ?? '') !== 'plugin'));
        $names = fn ($r) => (string)($r['name'] ?? $r['id']);
        $detail = self::bulletSections(
            self::displayPlugins($plugins, $this->paths['docroot'] . '/plugins'),
            $containers, $names);
        $code = $this->send('3U: Auto-update',
                            sprintf('Auto-updated %s', self::counted(count($ok), 'item')),
                            $detail, 'normal', false, self::EVENT);
        if ($code === 0) $this->markSent('auto', $sig);
        return $code;
    }

    /** Importance warning; the first error leads the description. */
    public function failure(array $errors): int {
        if (empty($this->settings['notify']['enabled'] ?? true)) return -1;
        if (!$errors) return -1;
        $sig = sha1('failure|' . implode(',', array_map('strval', $errors)));
        if (!$this->shouldSend('failure', $sig)) return -1;
        /* Unraid shows the description and the message together: one failure is the
           description alone, several are a count over one bullet each, as the other notices */
        $errors = array_values(array_map('strval', $errors));
        $one = count($errors) === 1;
        $code = $this->send('3U: Failure',
                           $one ? $errors[0] : count($errors) . ' failures',
                           $one ? '' : '- ' . implode("\n- ", $errors), 'warning', false, self::EVENT);
        if ($code === 0) $this->markSent('failure', $sig);
        return $code;
    }

    /** The first 12 hex digits of a token's hash: tells two tokens apart, never the token. PURE. */
    public static function tokenPrint(string $token): string {
        return substr(hash('sha256', $token), 0, 12);
    }

    /**
     * A saved token answered 401 (mistyped, expired or revoked): one warning
     * notice per token that breaks. A failed send is not marked, so the next
     * check tries again. Nothing of the token reaches the notice or its file.
     */
    public function tokenBroken(string $service, string $fingerprint): int {
        if (empty($this->settings['notify']['enabled'] ?? true)) return -1;
        $name = $service === 'dockerhub' ? 'Docker Hub' : ($service === 'github' ? 'GitHub' : $service);
        $kind = 'token-' . $service;
        if (!$this->shouldSend($kind, $fingerprint)) return -1;
        $what = $service === 'dockerhub'
            ? 'Container images were pulled without it, so some version lookups may be incomplete.'
            : 'Changelogs were pulled without it, so some changelogs may be limited or missing.';
        $code = $this->send('3U: API Token Rejected',
            $name . ' rejected the saved API token (HTTP 401)',
            $what . ' Save a new token in Settings > User Utilities > 3U.',
            'warning', false, self::EVENT);
        if ($code === 0) $this->markSent($kind, $fingerprint);
        return $code;
    }

    /** The token authenticated again: a later break is news again. */
    public function tokenOk(string $service): void {
        $kind = 'token-' . $service;
        if ($this->sigState === null) {
            $this->sigState = threeu_json_read($this->sigFile()) ?? [];
        }
        if (!array_key_exists($kind, $this->sigState)) return;
        unset($this->sigState[$kind]);
        threeu_state_write($this->sigFile(), $this->sigState);
    }

    /** Why the other update tools should go, for the notice and the install dialog. */
    public const OTHERS_WHY = "3U runs Unraid's own plugin and Docker checks on its schedule, so the "
        . "Plugins page and the Docker tab stay current without them. Each extra checker queries the same "
        . "registries again, which uses up their rate limits, and repeats 3U's notices. An extra updater "
        . "installs updates outside 3U's minimum release age and failure checks, and can pull and restart "
        . "the same container twice.";

    /** What a new install does, the notice's description and the advice's first line. */
    public const INSTALLED = '3U now checks your plugins and Docker containers on a schedule and installs '
        . 'their updates automatically. Review the schedule and settings in Settings > User Utilities > 3U.';

    /**
     * The welcome text: what 3U now does, then, only when other update tools are on,
     * the optional advice to turn them off and why. PURE.
     * @param array<int,array{name:string,action:string}> $others threeu_other_updaters()
     * @return array{0:string,1:string} description, message
     */
    public static function installedText(array $others): array {
        if (!$others) return [self::INSTALLED, ''];
        $lines = array_map(fn ($o) => "- {$o['name']}: {$o['action']}", $others);
        return [self::INSTALLED, "Optional: 3U covers what these do on this server, so you can turn them off:\n"
            . implode("\n", $lines) . "\n\nWhy: " . self::OTHERS_WHY];
    }

    /**
     * The one-time notice after a first install. Sent whatever notify.enabled says:
     * that switch governs 3U's recurring notices, and nobody has chosen it yet.
     */
    public function installed(array $others): int {
        [$desc, $detail] = self::installedText($others);
        return $this->send('3U: Installed', $desc, $detail, 'normal', false);
    }

    /** A clean run ends the failure: the next one, even the same, is news. */
    public function failureCleared(): void {
        if ($this->sigState === null) {
            $this->sigState = threeu_json_read($this->sigFile()) ?? [];
        }
        if (!array_key_exists('failure', $this->sigState)) return;
        unset($this->sigState['failure']);
        threeu_state_write($this->sigFile(), $this->sigState);
    }

    /**
     * The Settings test button: the updates-available notice with sample items and
     * "(test)" in the subject. Ticketless, or every click after the first would
     * do nothing.
     */
    public function test(): array {
        $sample = [['id' => 'sample-plugin', 'name' => 'sample-plugin']];
        $samples = [['id' => 'sample-container', 'name' => 'sample-container']];
        $names = fn ($r) => (string)($r['name'] ?? $r['id']);
        $code = $this->send('3U: Updates Available (test)',
            self::countLine(count($sample), count($samples)),
            self::bulletSections($sample, $samples, $names), null, false);
        return ['sent' => $code === 0, 'exitCode' => $code];
    }
}
