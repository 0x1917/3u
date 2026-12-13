<?php
/**
 * 3U — Run after Appdata Backup. One setting that hands the timing of 3U's runs
 * to Appdata Backup, so automatic updates follow a successful backup run:
 *
 *   on:  3U's own cron job is removed (its schedule stays saved, unused);
 *        Appdata Backup's Post-run script becomes 3U's hook (scripts/ab-post-run);
 *        Appdata Backup's own "Update containers after backup?" is turned off,
 *        in its defaults and wherever a container or the extra schedule says yes.
 *   off: the cron job comes back from the saved schedule; the Post-run script is
 *        cleared while it still holds 3U's path; every update value 3U turned
 *        off goes back to what it was, unless the user has changed it since.
 *
 * 3U keeps what it changed in its own file (abStateFile), so off restores the
 * exact earlier values. Off also runs when 3U is removed, and on its own when
 * Appdata Backup is gone or its Post-run script no longer holds 3U's path
 * (guard): then 3U runs on its own schedule again and sends one notification.
 *
 * Appdata Backup is reached only through its config.json and its documented
 * Post-run script setting. Every write is narrow: a user's own post-run script
 * is never replaced (the status says how to call 3U's hook from it), nothing is
 * written while a backup runs or before Appdata Backup has a readable
 * config.json, and the file is replaced through a temp file beside it, keeping
 * its mode and owner, then read back.
 */
final class AppdataBackupHook {
    /* Appdata Backup writes config.json with these flags; the same keeps its diff to the changed lines */
    private const JSON_FLAGS = JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES;
    private const LOCK_BUSY = 'another change to Run after Appdata Backup is under way: try again';
    /* how long the Settings page keeps saying that 3U turned the setting off by itself */
    public const FELL_BACK_SHOWN = 86400;

    private string $plugin;
    private string $configFile;
    private string $running;
    private string $script;
    private string $stateFile;
    private array $P;

    /** @param array $P threeu_paths() or a test map with the same keys */
    public function __construct(array $P) {
        $this->P = $P;
        $this->plugin = $P['appdataBackupPlugin'];
        $this->configFile = $P['appdataBackupConfig'];
        $this->running = $P['appdataBackupRunning'];
        $this->script = $P['abHookScript'];
        $this->stateFile = $P['abStateFile'];
    }

    public function scriptPath(): string {
        return $this->script;
    }

    /** Whether the setting is on: 3U's own record, which also decides 3U's cron job. */
    public static function isOn(array $P): bool {
        $st = threeu_json_read($P['abStateFile']);
        return is_array($st) && ($st['on'] ?? false) === true;
    }

    /**
     * What the setting looks like now. state: missing (Appdata Backup not
     * installed), unconfigured (no config.json yet), unreadable (config.json is
     * not a JSON object), off, on, other (the user's own post-run script is set),
     * lost (on in 3U, but Appdata Backup is gone or its Post-run script is no
     * longer 3U's: lostReason says which; guard() turns it off).
     * @return array{state:string,script:string,hook:string,busy:bool,extraOwn:bool,lostReason:string,turnedOff:array}
     */
    public function status(): array {
        $mine = self::isOn(['abStateFile' => $this->stateFile]);
        $rec = $mine ? (threeu_json_read($this->stateFile) ?? []) : [];
        $out = ['state' => 'missing', 'script' => '', 'hook' => $this->script, 'busy' => is_file($this->running),
                'extraOwn' => false, 'lostReason' => '', 'fellBack' => $this->fellBack(),
                'turnedOff' => array_map(fn ($c) => implode('.', (array)($c['path'] ?? [])), (array)($rec['changes'] ?? []))];
        if (!is_file($this->plugin)) {
            if ($mine) { $out['state'] = 'lost'; $out['lostReason'] = 'Appdata Backup is not installed'; }
            return $out;
        }
        [$cfg] = $this->read();
        if ($cfg === false) {
            $out['state'] = $mine ? 'lost' : 'unconfigured';
            if ($mine) $out['lostReason'] = "Appdata Backup's config.json is gone";
            return $out;
        }
        if ($cfg === null) { $out['state'] = 'unreadable'; return $out; }
        $current = $cfg->postRunScript ?? '';
        if (!is_string($current)) { $out['state'] = 'unreadable'; return $out; }
        $out['script'] = $current;
        if ($current === $this->script) {
            $out['state'] = $mine ? 'on' : 'off';
        } elseif ($mine) {
            $out['state'] = 'lost';
            $out['lostReason'] = $current === '' ? "Appdata Backup's Post-run script was cleared"
                : "Appdata Backup's Post-run script is now $current";
        } else {
            $out['state'] = $current === '' ? 'off' : 'other';
        }
        // an extra schedule with its own scripts runs extraPostRunScript instead of postRunScript
        $out['extraOwn'] = ($cfg->extraSchedule ?? '') === 'yes' && ($cfg->extraScripts ?? '') === 'own'
            && ($cfg->extraPostRunScript ?? '') !== $this->script;
        return $out;
    }

    /**
     * Turn the setting on or off from the page or the CLI.
     * @return array{ok:bool,changed:bool,message:string,status:array}
     */
    public function set(bool $on): array {
        return $this->locked(fn () => $this->setNow($on))
            ?? ['ok' => false, 'changed' => false, 'message' => self::LOCK_BUSY, 'status' => $this->status()];
    }

    private function setNow(bool $on): array {
        $st = $this->status();
        $refuse = fn (string $why) => ['ok' => false, 'changed' => false, 'message' => $why, 'status' => $st];
        $done = fn (bool $changed, string $msg) => ['ok' => true, 'changed' => $changed, 'message' => $msg, 'status' => $this->status()];
        if (!$on) {
            if ($st['busy'] && $st['state'] !== 'missing') return $refuse('a backup is running: try again after it ends');
            $r = $this->restoreNow();
            if (!$r['ok']) return $refuse($r['message']);
            return $done($r['changed'], $r['message']);
        }
        switch ($st['state']) {
            case 'missing': return $refuse('Appdata Backup is not installed');
            case 'unconfigured': return $refuse('Appdata Backup has no settings yet: save its settings page once, then try again');
            case 'unreadable': return $refuse("Appdata Backup's config.json could not be read, so 3U leaves it alone");
            case 'on': return $done(false, 'already on');
            case 'lost': return $refuse($st['lostReason'] . ': turn this off first');
            case 'other':
                return $refuse('Appdata Backup already runs a post-run script of its own; 3U leaves it in place. '
                    . 'To run both, add this line at the end of that script: ' . $this->script . ' "$@"');
        }
        if ($st['busy']) return $refuse('a backup is running: try again after it ends');

        [$cfg, $raw] = $this->read();
        if (!($cfg instanceof stdClass)) return $refuse("Appdata Backup's config.json could not be read, so 3U leaves it alone");
        // the file read here is the one written back: a script saved since status() read it is the user's
        $current = $cfg->postRunScript ?? '';
        if ($current !== '' && $current !== $this->script) return $refuse("Appdata Backup's settings just changed: try again");
        $changes = [];
        $cfg->postRunScript = $this->script;
        // the extra schedule with its own scripts runs only extraPostRunScript: 3U's hook goes there too while it is empty
        if (($cfg->extraScripts ?? '') === 'own' && (($cfg->extraPostRunScript ?? '') === '')) {
            $cfg->extraPostRunScript = $this->script;
            $changes[] = ['path' => ['extraPostRunScript'], 'was' => '', 'set' => $this->script];
        }
        foreach (self::updateFields($cfg) as $path) {
            if (self::get($cfg, $path) === 'yes') {
                self::put($cfg, $path, 'no');
                $changes[] = ['path' => $path, 'was' => 'yes', 'set' => 'no'];
            }
        }
        // 3U's record first: if the write below fails it is dropped again, and a later off
        // restores only values that still are what 3U set, so a half-done on never misleads it
        if (!threeu_atomic_write($this->stateFile, json_encode(['on' => true, 'changes' => $changes],
                JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n")) {
            return $refuse("3U's own record could not be written to the flash drive");
        }
        $w = $this->write($cfg, $raw);
        if ($w !== '') {
            // a write that landed but could not be confirmed keeps 3U's record, so Turn off can still
            // undo it, and the cron line follows that record; a file 3U did not change drops it
            [$now, $nowRaw] = $this->read();
            if ($nowRaw !== $raw && $now instanceof stdClass && ($now->postRunScript ?? '') === $this->script) {
                threeu_cron_sync($this->P, true);
            } else {
                @unlink($this->stateFile);
            }
            return $refuse($w);
        }
        $c = threeu_cron_sync($this->P, true);
        if (!$c['ok']) {
            // the old check line would still run beside the hook: undo, so 3U stays as it was
            $this->restoreNow();
            return $refuse("3U's cron line could not be changed ({$c['error']}), so nothing was changed");
        }
        $what = $changes ? '; turned off in Appdata Backup: '
            . implode(', ', array_map(fn ($c) => implode('.', $c['path']), $changes)) : '';
        threeu_logger('Run after Appdata Backup on: postRunScript set to ' . $this->script . ', 3U cron line only checks that link' . $what);
        @unlink($this->fellBackFile());
        return $done(true, 'on' . $what);
    }

    /**
     * Off: Appdata Backup's fields back to what they were where they still hold
     * what 3U set, 3U's record dropped, 3U's cron job back. Used by set(false),
     * by guard() and by the plugin's removal. A running backup does not stop it
     * here: the removal cannot wait, and the post-run field is all that run reads.
     * @return array{ok:bool,changed:bool,message:string,kept:array}
     */
    public function restore(): array {
        return $this->locked(fn () => $this->restoreNow())
            ?? ['ok' => false, 'changed' => false, 'message' => self::LOCK_BUSY, 'kept' => []];
    }

    private function restoreNow(): array {
        $rec = threeu_json_read($this->stateFile);
        $changes = is_array($rec) ? (array)($rec['changes'] ?? []) : [];
        $restored = []; $kept = [];
        $wrote = false;
        if (is_file($this->plugin) || is_file($this->configFile)) {
            [$cfg, $raw] = $this->read();
            if ($cfg === null) {
                // the values 3U turned off are still in there: keep the record until the file can be read
                return ['ok' => false, 'changed' => false, 'kept' => [],
                    'message' => "Appdata Backup's config.json could not be read: nothing changed, try again once it can"];
            }
            if ($cfg instanceof stdClass) {
                $dirty = false;
                if (($cfg->postRunScript ?? '') === $this->script) { $cfg->postRunScript = ''; $dirty = true; }
                foreach ($changes as $c) {
                    $path = (array)($c['path'] ?? []);
                    if (!$path || !array_key_exists('was', $c) || !array_key_exists('set', $c)) continue;
                    $now = self::get($cfg, $path);
                    $name = implode('.', $path);
                    if ($now === $c['set']) {
                        self::put($cfg, $path, $c['was']);
                        $restored[] = $name; $dirty = true;
                    } else {
                        // the user changed it since: their value stays
                        $kept[] = $name;
                    }
                }
                if ($dirty) {
                    $w = $this->write($cfg, $raw);
                    if ($w !== '') return ['ok' => false, 'changed' => false, 'message' => $w, 'kept' => $kept];
                    $wrote = true;
                }
            }
        }
        $had = is_file($this->stateFile);
        if ($had && !@unlink($this->stateFile)) {
            return ['ok' => false, 'changed' => $wrote, 'message' => "3U's own record could not be removed from the flash drive", 'kept' => $kept];
        }
        // a failed rewrite leaves the guard line, which then runs the check itself (3u ab-hook guard)
        $c = threeu_cron_sync($this->P, true);
        if (!$c['ok']) threeu_logger('Run after Appdata Backup off, but ' . $c['error']);
        if (!$had && !$wrote) return ['ok' => true, 'changed' => false, 'message' => 'already off', 'kept' => []];
        $msg = 'off' . ($restored ? '; restored in Appdata Backup: ' . implode(', ', $restored) : '')
            . ($kept ? '; changed since, so kept: ' . implode(', ', $kept) : '');
        threeu_logger('Run after Appdata Backup ' . $msg . '; 3U cron job back on its schedule');
        return ['ok' => true, 'changed' => true, 'message' => $msg, 'kept' => $kept];
    }

    /**
     * When the setting is on in 3U but Appdata Backup is gone or no longer runs
     * 3U's hook, nothing would start 3U's runs: turn it off (3U's own schedule
     * returns) and say so once. Returns the reason when it acted, else ''.
     */
    public function guard(?callable $notify = null): string {
        return $this->locked(fn () => $this->guardNow($notify)) ?? '';
    }

    private function guardNow(?callable $notify): string {
        $st = $this->status();
        if ($st['state'] !== 'lost') return '';
        // Appdata Backup's file is never written during a backup: the next look finds it again
        if ($st['busy'] && is_file($this->configFile)) return '';
        $r = $this->restoreNow();
        if (!$r['ok'] || !$r['changed']) return '';
        // in RAM, for the Settings page: every page load for a day says why (a load fires get-settings
        // more than once, and only the first one gets here)
        threeu_atomic_write($this->fellBackFile(), json_encode(['reason' => $st['lostReason'], 'at' => time()]) . "\n");
        if ($notify !== null) $notify($st['lostReason']);
        return $st['lostReason'];
    }

    /**
     * Appdata Backup's "Update containers after backup?" values: the Settings
     * tab's default, the extra schedule's default, and each container's own on
     * both tabs. Each is a path into config.json.
     * @return list<list<string>>
     */
    private static function updateFields(stdClass $cfg): array {
        $out = [['defaults', 'updateContainer'], ['extraDefaultUpdateContainer']];
        foreach (['containerSettings', 'extraContainerSettings'] as $list) {
            if (!isset($cfg->$list) || !($cfg->$list instanceof stdClass)) continue;
            foreach (get_object_vars($cfg->$list) as $name => $c) {
                if ($c instanceof stdClass) $out[] = [$list, (string)$name, 'updateContainer'];
            }
        }
        return $out;
    }

    private static function get(stdClass $cfg, array $path) {
        $cur = $cfg;
        foreach ($path as $k) {
            if (!($cur instanceof stdClass) || !property_exists($cur, $k)) return null;
            $cur = $cur->$k;
        }
        return $cur;
    }

    private static function put(stdClass $cfg, array $path, $value): void {
        $cur = $cfg;
        $last = array_pop($path);
        foreach ($path as $k) {
            if (!isset($cur->$k) || !($cur->$k instanceof stdClass)) return;
            $cur = $cur->$k;
        }
        $cur->$last = $value;
    }

    private function fellBackFile(): string {
        return (string)($this->P['stateDir'] ?? dirname($this->stateFile)) . '/ab-hook-fellback.json';
    }

    /** @return array{reason:string,at:int}|null when 3U last turned the setting off by itself */
    private function fellBack(): ?array {
        $f = threeu_json_read($this->fellBackFile());
        if (!is_array($f) || !is_string($f['reason'] ?? null) || !is_int($f['at'] ?? null)) return null;
        return ['reason' => $f['reason'], 'at' => $f['at']];
    }

    /**
     * Run $fn while holding 3U's lock for this setting, so two changes never interleave: a page
     * load fires get-settings more than once, and each may find the link lost at the same moment
     * (both restored and logged before this lock). Waits up to 10 s (abLockWait in tests); null when
     * it could not get it.
     */
    public function locked(callable $fn) {
        $dir = (string)($this->P['stateDir'] ?? dirname($this->stateFile));
        if (!is_dir($dir)) @mkdir($dir, 0755, true);
        $fh = @fopen("$dir/ab-hook.lock", 'c');
        if ($fh === false) return null;
        $until = microtime(true) + (float)($this->P['abLockWait'] ?? 10);
        while (!flock($fh, LOCK_EX | LOCK_NB)) {
            if (microtime(true) > $until) { fclose($fh); return null; }
            usleep(100000);
        }
        try {
            return $fn();
        } finally {
            flock($fh, LOCK_UN);
            fclose($fh);
        }
    }

    /** Write $cfg back over the $raw that was read: '' on success, else why not. */
    private function write(stdClass $cfg, string $raw): string {
        $json = json_encode($cfg, self::JSON_FLAGS);
        if ($json === false) return "Appdata Backup's config.json could not be written back";
        // keep what the file ended with (Appdata Backup writes none; a hand-edited file often has a newline)
        $json .= substr($raw, strlen(rtrim($raw)));
        // a save on Appdata Backup's page between the read and here wins: 3U writes over nothing it did not read
        if ((string)@file_get_contents($this->configFile) !== $raw) return "Appdata Backup's settings just changed: try again";
        if (!$this->replace($json)) return "Appdata Backup's config.json could not be written";
        // confirm from the stored bytes, not from a status that a failed write could still match
        if ((string)@file_get_contents($this->configFile) !== $json) {
            return "Appdata Backup's config.json could not be confirmed after writing: check its settings page";
        }
        return '';
    }

    /**
     * config.json decoded as objects, so an empty `{}` stays an object when written back.
     * @return array{0:stdClass|false|null,1:string} false: no file; null: not a JSON object
     */
    private function read(): array {
        if (!is_file($this->configFile)) return [false, ''];
        $raw = @file_get_contents($this->configFile);
        if ($raw === false) return [null, ''];
        $cfg = json_decode($raw);
        return [$cfg instanceof stdClass ? $cfg : null, $raw];
    }

    /** Temp file and rename beside the original, keeping its mode and owner. */
    private function replace(string $json): bool {
        $mode = @fileperms($this->configFile);
        $uid = @fileowner($this->configFile);
        $gid = @filegroup($this->configFile);
        if (!threeu_atomic_write($this->configFile, $json)) return false;
        if ($mode !== false) @chmod($this->configFile, $mode & 0777);
        if ($uid !== false && function_exists('posix_geteuid') && posix_geteuid() === 0) {
            @chown($this->configFile, $uid);
            if ($gid !== false) @chgrp($this->configFile, $gid);
        }
        return true;
    }
}

/**
 * 3U's cron job as its settings want it: the saved schedule's line, or, while
 * Run after Appdata Backup is on, the guard line at the same time (Appdata
 * Backup starts the checks; the saved schedule stays as it was).
 * $held: the caller already holds the setting's lock.
 * @return array{ok:bool,active:?string,guard:bool,changed:bool,error:string}
 */
function threeu_cron_sync(array $P, bool $held = false): array {
    if (!$held) {
        // the same lock as the setting, so a change of it never lands between reading it and writing the line
        return (new AppdataBackupHook($P))->locked(fn () => threeu_cron_sync($P, true))
            ?? ['ok' => false, 'active' => null, 'guard' => false, 'changed' => false,
                'error' => 'Run after Appdata Backup is being changed: try again'];
    }
    $settings = (new Config($P['defaultsFile'], $P['settingsFile']))->load();
    $line = Cron::lineFor($settings);
    if ($line === null) return ['ok' => false, 'active' => null, 'guard' => false, 'changed' => false, 'error' => 'invalid schedule in settings'];
    $cron = new Cron($P['cronFile'], $P['runner']);
    $guard = AppdataBackupHook::isOn($P);
    $r = $cron->install($guard ? $cron->guardLine($line) : $cron->jobLine($line));
    if ($r === true) threeu_logger($guard ? 'cron schedule: checks run after Appdata Backup; at ' . $line . ' 3U only checks that link'
        : 'cron schedule installed: ' . $line);
    return ['ok' => $r !== false, 'active' => $guard ? null : $line, 'guard' => $guard, 'changed' => $r === true,
            'error' => $r === false ? "cron schedule write failed: {$line}" : ''];
}

/**
 * Run after Appdata Backup lost its link (Appdata Backup removed, or its
 * Post-run script cleared or replaced): turn it off so 3U runs on its saved
 * schedule again, and send one notification saying so. The record is gone
 * after the first time, so a second call finds nothing to do. Returns the
 * reason when it acted, else ''.
 */
function threeu_ab_guard(array $P): string {
    if (!AppdataBackupHook::isOn($P)) return '';
    return (new AppdataBackupHook($P))->guard(function (string $why) use ($P) {
        $settings = (new Config($P['defaultsFile'], $P['settingsFile']))->load();
        // sent whatever notify.enabled says, like the install notice: without it the change of schedule goes unseen
        (new Notify($settings, null, null, $P))->send('3U: Back on its own schedule',
            "Run after Appdata Backup is off: {$why}.",
            '3U now runs on its saved schedule again, so automatic updates keep running. '
            . 'Turn Run after Appdata Backup on again in 3U Settings once Appdata Backup runs its hook.',
            'warning', false);
        threeu_logger("Run after Appdata Backup turned off: {$why}; back on the saved schedule");
    });
}
