<?php
/**
 * AppdataBackupHookTest — Run after Appdata Backup writes another plugin's
 * settings, so each test checks what it leaves alone as much as what it
 * changes: postRunScript only when empty or 3U's own, the update values only
 * where they still hold what 3U set, never while a backup runs, never into a
 * file Appdata Backup has not written itself; and 3U's cron line follows.
 */
final class AppdataBackupHookTest {
    private const HOOK = '/usr/local/emhttp/plugins/3u/scripts/ab-post-run';

    /** A scratch Appdata Backup (plugin marker, config.json, running file) and a scratch 3U flash dir. */
    private static function box(?string $config, bool $installed = true): array {
        $d = threeu_tmpdir('abhook');
        $P = ['appdataBackupPlugin' => "$d/appdata.backup.plg", 'appdataBackupConfig' => "$d/config.json",
              'appdataBackupRunning' => "$d/running", 'abHookScript' => self::HOOK, 'dir' => $d,
              'abStateFile' => "$d/appdata-backup.json", 'cronFile' => "$d/3u.cron",
              'runner' => '/usr/local/emhttp/plugins/3u/scripts/3u', 'stateDir' => $d,
              'defaultsFile' => dirname(__DIR__) . '/source/default-settings.json', 'settingsFile' => "$d/settings.json",
              'notifyScript' => "$d/notify"];
        // a notify stand-in that records each notice
        file_put_contents($P['notifyScript'], "#!/bin/sh\necho \"\$@\" >> \"$d/notices\"\n");
        chmod($P['notifyScript'], 0755);
        if ($installed) touch($P['appdataBackupPlugin']);
        if ($config !== null) file_put_contents($P['appdataBackupConfig'], $config);
        threeu_cron_sync($P);
        return $P;
    }

    private static function cron(array $P): string {
        return trim((string)@file_get_contents($P['cronFile']));
    }

    /** config.json as Appdata Backup writes it (pretty, unescaped slashes), with an empty object in it. */
    private static function abConfig(array $over = []): string {
        $cfg = array_merge(['settingsVersion' => 3, 'destination' => '/mnt/user/backup',
            'containerSettings' => new stdClass(), 'postRunScript' => '', 'preRunScript' => '/boot/pre.sh',
            'defaults' => ['updateContainer' => 'no']], $over);
        return json_encode($cfg, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    }

    private static function stored(array $P): array {
        return json_decode((string)file_get_contents($P['appdataBackupConfig']), true) ?? [];
    }

    public static function testNotInstalledIsReportedAndUntouched(): void {
        $P = self::box(self::abConfig(), false);
        $before = file_get_contents($P['appdataBackupConfig']);
        $h = new AppdataBackupHook($P);
        T::eq('missing', $h->status()['state'], 'no Appdata Backup plugin: missing');
        T::eq(false, $h->set(true)['ok'], 'turning on is refused');
        T::eq($before, file_get_contents($P['appdataBackupConfig']), 'and a leftover config.json is not written');
    }

    public static function testNoSettingsYetCreatesNothing(): void {
        $P = self::box(null);
        $h = new AppdataBackupHook($P);
        T::eq('unconfigured', $h->status()['state'], 'installed without config.json: unconfigured');
        T::eq(false, $h->set(true)['ok'], 'turning on is refused');
        T::ok(!is_file($P['appdataBackupConfig']), '3U never creates Appdata Backup\'s config.json');
    }

    public static function testUnreadableConfigIsLeftAlone(): void {
        foreach (['{"postRunScript": ', '["a list"]', '"text"'] as $raw) {
            $P = self::box($raw);
            $h = new AppdataBackupHook($P);
            T::eq('unreadable', $h->status()['state'], "config.json $raw: unreadable");
            T::eq(false, $h->set(true)['ok'], "turning on is refused for $raw");
            T::eq($raw, file_get_contents($P['appdataBackupConfig']), "and $raw stays byte for byte");
        }
        $P = self::box(self::abConfig(['postRunScript' => ['not', 'text']]));
        T::eq('unreadable', (new AppdataBackupHook($P))->status()['state'], 'a postRunScript that is not text: unreadable');
    }

    public static function testOffKeepsTheRecordWhileConfigIsUnreadable(): void {
        $P = self::box(self::abConfig(['defaults' => ['updateContainer' => 'yes']]));
        $h = new AppdataBackupHook($P);
        T::ok($h->set(true)['ok'], 'on');
        $good = file_get_contents($P['appdataBackupConfig']);
        file_put_contents($P['appdataBackupConfig'], '{"postRunScript": ');
        T::eq(false, $h->set(false)['ok'], 'off is refused while config.json cannot be read');
        T::ok(is_file($P['abStateFile']), "and 3U's record of what it turned off stays");
        file_put_contents($P['appdataBackupConfig'], $good);
        T::ok($h->set(false)['ok'], 'once it can be read, off works');
        T::eq('yes', self::stored($P)['defaults']['updateContainer'], 'and puts the value back');
    }

    public static function testOnIsUndoneWhenTheCronLineCannotChange(): void {
        $P = self::box(self::abConfig(['defaults' => ['updateContainer' => 'yes']]));
        $before = file_get_contents($P['appdataBackupConfig']);
        // a cron file whose folder is a plain file: no write succeeds, not even as root
        touch($P['dir'] . '/blocked');
        $P['cronFile'] = $P['dir'] . '/blocked/3u.cron';
        T::eq(false, (new AppdataBackupHook($P))->set(true)['ok'], 'on is refused when 3U cannot change its cron line');
        T::eq($before, file_get_contents($P['appdataBackupConfig']), "and Appdata Backup's config.json is back byte for byte");
        T::ok(!is_file($P['abStateFile']), 'and 3U keeps no record');
    }

    public static function testOnThenOffChangesOnlyTheHookAndCron(): void {
        $P = self::box(self::abConfig());
        $before = self::stored($P);
        T::eq('0 3 * * * /usr/local/emhttp/plugins/3u/scripts/3u check --auto >/dev/null 2>&1', self::cron($P),
            'control: off, the cron line runs check --auto on the saved schedule');
        $h = new AppdataBackupHook($P);
        T::eq('off', $h->status()['state'], 'an empty post-run script: off');
        $r = $h->set(true);
        T::ok($r['ok'] && $r['changed'], 'turning on writes');
        T::eq('on', $r['status']['state'], 'and the status says on');
        $after = self::stored($P);
        T::eq(self::HOOK, $after['postRunScript'], "postRunScript holds 3U's hook");
        unset($after['postRunScript'], $before['postRunScript']);
        T::eq($before, $after, 'every other setting is as it was (nothing was set to update)');
        T::eq('0 3 * * * /usr/local/emhttp/plugins/3u/scripts/3u ab-hook guard --then-check >/dev/null 2>&1', self::cron($P),
            'the cron line no longer runs a check: at the same time it only checks the link');
        $raw = (string)file_get_contents($P['appdataBackupConfig']);
        T::ok(str_contains($raw, '"containerSettings": {}'), 'an empty object stays an object');
        T::ok(str_contains($raw, '"/mnt/user/backup"'), 'slashes stay unescaped, as Appdata Backup writes them');
        T::eq(false, $h->set(true)['changed'], 'a second on changes nothing');
        $r = $h->set(false);
        T::ok($r['ok'] && $r['changed'], 'turning off writes');
        T::eq(self::abConfig(), (string)file_get_contents($P['appdataBackupConfig']), "Appdata Backup's file is back byte for byte");
        T::eq('off', $h->status()['state'], 'the status says off');
        T::ok(!is_file($P['abStateFile']), "3U's record is gone");
        T::eq('0 3 * * * /usr/local/emhttp/plugins/3u/scripts/3u check --auto >/dev/null 2>&1', self::cron($P),
            'and the check is back on the saved schedule');
        T::eq([], glob($P['dir'] . '/config.json.tmp.*'), 'no temporary file is left beside it');
    }

    /** All of Appdata Backup's "Update containers after backup?" values that say yes go off, and come back exactly. */
    public static function testUpdateValuesTurnedOffAndRestoredExactly(): void {
        $cfg = self::abConfig(['defaults' => ['updateContainer' => 'yes'],
            'containerSettings' => ['alpha' => ['updateContainer' => '', 'skip' => 'no'],
                                    'beta' => ['updateContainer' => 'yes', 'skip' => 'no'],
                                    'gamma' => ['updateContainer' => 'no', 'skip' => 'no']],
            'extraDefaultUpdateContainer' => 'yes',
            'extraContainerSettings' => ['beta' => ['updateContainer' => 'yes'], 'delta' => ['updateContainer' => '']]]);
        $P = self::box($cfg);
        $h = new AppdataBackupHook($P);
        $r = $h->set(true);
        T::ok($r['ok'], 'turning on works');
        $on = self::stored($P);
        T::eq('no', $on['defaults']['updateContainer'], "the Settings tab's default goes off");
        T::eq('no', $on['containerSettings']['beta']['updateContainer'], 'a container set to yes goes off');
        T::eq('', $on['containerSettings']['alpha']['updateContainer'], "one that follows the default stays '' (now no)");
        T::eq('no', $on['containerSettings']['gamma']['updateContainer'], 'one set to no stays no');
        T::eq('no', $on['extraDefaultUpdateContainer'], "the extra schedule's default goes off");
        T::eq('no', $on['extraContainerSettings']['beta']['updateContainer'], 'and its container set to yes');
        T::eq('', $on['extraContainerSettings']['delta']['updateContainer'], "and its '' stays");
        $rec = threeu_json_read($P['abStateFile']);
        T::eq(4, count($rec['changes'] ?? []), "3U's record holds the four values it changed");
        T::eq(['defaults.updateContainer', 'extraDefaultUpdateContainer', 'containerSettings.beta.updateContainer',
               'extraContainerSettings.beta.updateContainer'], $h->status()['turnedOff'], 'and the status names them');
        $h->set(false);
        T::eq($cfg, (string)file_get_contents($P['appdataBackupConfig']), 'off: the file is back byte for byte');
        // a file saved by hand ends with a newline; the round trip keeps it
        $P = self::box($cfg . "\n");
        $h = new AppdataBackupHook($P);
        $h->set(true);
        T::eq("\n", substr((string)file_get_contents($P['appdataBackupConfig']), -1), 'on keeps the trailing newline');
        $h->set(false);
        T::eq($cfg . "\n", (string)file_get_contents($P['appdataBackupConfig']), 'and off is byte for byte again');
    }

    /** A value the user changed while it was on keeps the user's choice. */
    public static function testUserChangeInBetweenIsKept(): void {
        $P = self::box(self::abConfig(['defaults' => ['updateContainer' => 'yes'],
            'containerSettings' => ['beta' => ['updateContainer' => 'yes'], 'zeta' => ['updateContainer' => 'yes']]]));
        $h = new AppdataBackupHook($P);
        $h->set(true);
        // the user edits Appdata Backup's page meanwhile: beta to '' (use default), a new container eps to yes
        $cfg = self::stored($P);
        $cfg['containerSettings']['beta']['updateContainer'] = '';
        $cfg['containerSettings']['eps'] = ['updateContainer' => 'yes'];
        file_put_contents($P['appdataBackupConfig'], json_encode($cfg, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        $r = $h->set(false);
        T::ok($r['ok'], 'turning off works');
        $off = self::stored($P);
        T::eq('yes', $off['defaults']['updateContainer'], 'an untouched value comes back');
        T::eq('yes', $off['containerSettings']['zeta']['updateContainer'], 'another untouched value comes back');
        T::eq('', $off['containerSettings']['beta']['updateContainer'], "the user's change since stays");
        T::eq('yes', $off['containerSettings']['eps']['updateContainer'], 'a container the user added stays as set');
        T::ok(str_contains($r['message'], 'changed since, so kept: containerSettings.beta.updateContainer'), 'and off says which it kept');
        T::eq('', $off['postRunScript'], "3U's hook is cleared");
    }

    /** Off clears postRunScript only while it holds 3U's path. */
    public static function testOffLeavesAReplacedScript(): void {
        $P = self::box(self::abConfig(['defaults' => ['updateContainer' => 'yes']]));
        $h = new AppdataBackupHook($P);
        $h->set(true);
        $cfg = self::stored($P);
        $cfg['postRunScript'] = '/boot/config/mine.sh';
        file_put_contents($P['appdataBackupConfig'], json_encode($cfg, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        T::eq('lost', $h->status()['state'], 'a replaced script while on: lost');
        $h->set(false);
        T::eq('/boot/config/mine.sh', self::stored($P)['postRunScript'], "the user's script stays");
        T::eq('yes', self::stored($P)['defaults']['updateContainer'], 'and the update value still comes back');
    }

    /** A failed write of Appdata Backup's file leaves no record and the cron line as it was. */
    public static function testFailedWriteLeavesNoRecord(): void {
        $P = self::box(self::abConfig(['defaults' => ['updateContainer' => 'yes']]));
        $cron = self::cron($P);
        $before = file_get_contents($P['appdataBackupConfig']);
        // a directory where the temp file would go makes the atomic write fail
        $tmp = $P['appdataBackupConfig'] . '.tmp.' . getmypid();
        mkdir($tmp);
        $r = (new AppdataBackupHook($P))->set(true);
        rmdir($tmp);
        T::eq(false, $r['ok'], 'turning on is refused when the write fails');
        T::eq($before, file_get_contents($P['appdataBackupConfig']), "Appdata Backup's file is unchanged");
        T::ok(!is_file($P['abStateFile']), "and 3U keeps no record");
        T::eq($cron, self::cron($P), 'and the cron line still runs the check');
    }

    /** Already 3U's path but no record (a lost flash file): a failed write still leaves no record. */
    public static function testFailedWriteOverOwnPathLeavesNoRecord(): void {
        $P = self::box(self::abConfig(['postRunScript' => self::HOOK, 'defaults' => ['updateContainer' => 'yes']]));
        $cron = self::cron($P);
        $tmp = $P['appdataBackupConfig'] . '.tmp.' . getmypid();
        mkdir($tmp);
        $r = (new AppdataBackupHook($P))->set(true);
        rmdir($tmp);
        T::eq(false, $r['ok'], 'turning on is refused when the write fails');
        T::ok(!is_file($P['abStateFile']), 'and 3U keeps no record, though the path already matched');
        T::eq($cron, self::cron($P), 'and the cron line still runs the check');
        T::ok((new AppdataBackupHook($P))->set(true)['ok'], 'a retry then turns it on');
        T::eq('no', self::stored($P)['defaults']['updateContainer'], 'and turns the update value off');
    }

    /** `3u cron` and a settings save take the setting's lock too, so a change never lands in between. */
    public static function testCronSyncWaitsForTheLock(): void {
        $P = self::box(self::abConfig());
        $P['abLockWait'] = 0.3;
        $fh = fopen($P['stateDir'] . '/ab-hook.lock', 'c');
        T::ok(flock($fh, LOCK_EX | LOCK_NB), 'control: the test holds the lock');
        $r = threeu_cron_sync($P);
        T::ok(!$r['ok'] && str_contains($r['error'], 'being changed'), 'a cron sync waits and then says the setting is being changed');
        flock($fh, LOCK_UN); fclose($fh);
        T::ok(threeu_cron_sync($P)['ok'], 'once the lock is free it syncs');
    }

    /** Lost link: Appdata Backup removed, or its script cleared or replaced, while on. */
    /** Two page loads at once each find the link lost: 3U's lock lets only one act, the other waits. */
    public static function testChangesWaitForTheLock(): void {
        $P = self::box(self::abConfig(['defaults' => ['updateContainer' => 'yes']]));
        $P['abLockWait'] = 0.3;
        (new AppdataBackupHook($P))->set(true);
        $cfg = self::stored($P);
        $cfg['postRunScript'] = '';
        file_put_contents($P['appdataBackupConfig'], json_encode($cfg, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        $fh = fopen($P['stateDir'] . '/ab-hook.lock', 'c');
        T::ok(flock($fh, LOCK_EX | LOCK_NB), 'control: the test holds the lock');
        T::eq('', threeu_ab_guard($P), 'while another change holds the lock the guard does not act');
        T::ok(is_file($P['abStateFile']), "and 3U's record is still there");
        T::ok(!is_file($P['dir'] . '/notices'), 'and no notice went out');
        $r = (new AppdataBackupHook($P))->set(false);
        T::ok(!$r['ok'] && str_contains($r['message'], 'under way'), 'turning it off says another change is under way');
        T::eq('no', self::stored($P)['defaults']['updateContainer'], 'and changes nothing');
        flock($fh, LOCK_UN); fclose($fh);
        T::ok(threeu_ab_guard($P) !== '', 'once the lock is free the guard acts');
        T::eq('', threeu_ab_guard($P), 'and the next one finds nothing to do');
        T::eq(1, substr_count((string)@file_get_contents($P['dir'] . '/notices'), '3U: Back on its own schedule'), 'one notice');
    }

    public static function testGuardFallsBackOnceWithANotice(): void {
        foreach (['removed', 'cleared', 'replaced'] as $how) {
            $P = self::box(self::abConfig(['defaults' => ['updateContainer' => 'yes']]));
            (new AppdataBackupHook($P))->set(true);
            T::eq('', threeu_ab_guard($P), "$how, control: while the link holds the guard does nothing");
            T::ok(!is_file($P['dir'] . '/notices'), "$how, control: and sends nothing");
            if ($how === 'removed') {
                // Appdata Backup's removal takes its plg and its whole flash folder
                unlink($P['appdataBackupPlugin']); unlink($P['appdataBackupConfig']);
            } else {
                $cfg = self::stored($P);
                $cfg['postRunScript'] = $how === 'cleared' ? '' : '/boot/config/mine.sh';
                file_put_contents($P['appdataBackupConfig'], json_encode($cfg, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
            }
            T::eq('lost', (new AppdataBackupHook($P))->status()['state'], "$how: lost");
            if ($how !== 'removed') {
                touch($P['appdataBackupRunning']);
                T::eq('', threeu_ab_guard($P), "$how: during a backup the guard waits");
                unlink($P['appdataBackupRunning']);
            }
            T::ok(threeu_ab_guard($P) !== '', "$how: the guard acts");
            T::ok(str_contains(self::cron($P), 'check --auto'), "$how: the check is back on the saved schedule");
            T::ok(!is_file($P['abStateFile']), "$how: 3U's record is gone");
            $notices = (string)@file_get_contents($P['dir'] . '/notices');
            T::eq(1, substr_count($notices, '3U: Back on its own schedule'), "$how: one notification");
            T::eq('', threeu_ab_guard($P), "$how: a second guard does nothing");
            T::ok(is_array((new AppdataBackupHook($P))->status()['fellBack']), "$how: the status keeps why, for the page");
            T::eq($notices, (string)@file_get_contents($P['dir'] . '/notices'), "$how: and sends no second notice");
            if ($how !== 'removed') {
                T::eq('yes', self::stored($P)['defaults']['updateContainer'], "$how: Appdata Backup's update value comes back");
                $cfg = self::stored($P);
                $cfg['postRunScript'] = '';
                file_put_contents($P['appdataBackupConfig'], json_encode($cfg, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
                (new AppdataBackupHook($P))->set(true);
                T::eq(null, (new AppdataBackupHook($P))->status()['fellBack'], "$how: turning it on again clears that");
            }
        }
    }

    /** Without Appdata Backup 3U works as before: no record, no notice, the check on its schedule. */
    public static function testWithoutAppdataBackupNothingChanges(): void {
        $P = self::box(null, false);
        T::eq('missing', (new AppdataBackupHook($P))->status()['state'], 'not installed: missing');
        T::eq('', threeu_ab_guard($P), 'the guard does nothing');
        T::ok(!is_file($P['dir'] . '/notices'), 'no notice');
        T::ok(str_contains(self::cron($P), 'check --auto'), 'the check runs on its schedule');
        T::eq(true, (new AppdataBackupHook($P))->set(false)['ok'], 'off is fine');
        T::eq(['appdata-backup.json' => false, 'config.json' => false], ['appdata-backup.json' => is_file($P['abStateFile']),
            'config.json' => is_file($P['appdataBackupConfig'])], 'and creates no file of 3U or Appdata Backup');
    }

    /** The plugin's removal (restore) does not wait for a running backup. */
    public static function testReleaseIgnoresARunningBackup(): void {
        $P = self::box(self::abConfig(['defaults' => ['updateContainer' => 'yes']]));
        $h = new AppdataBackupHook($P);
        $h->set(true);
        touch($P['appdataBackupRunning']);
        T::eq(false, $h->set(false)['ok'], 'control: off from the page waits for the backup');
        $r = $h->restore();
        T::ok($r['ok'] && $r['changed'], 'the removal goes ahead');
        T::eq('', self::stored($P)['postRunScript'], 'and clears the hook');
        T::eq('yes', self::stored($P)['defaults']['updateContainer'], 'and puts the update value back');
    }

    public static function testOwnScriptIsNeverReplaced(): void {
        $P = self::box(self::abConfig(['postRunScript' => '/boot/config/my-post-run.sh']));
        $before = file_get_contents($P['appdataBackupConfig']);
        $h = new AppdataBackupHook($P);
        $st = $h->status();
        T::eq('other', $st['state'], "the user's own script: other");
        T::eq('/boot/config/my-post-run.sh', $st['script'], 'and its path is reported');
        $r = $h->set(true);
        T::eq(false, $r['ok'], 'turning on is refused');
        T::ok(str_contains($r['message'], self::HOOK . ' "$@"'), 'and says how to call the hook from that script');
        T::eq(true, $h->set(false)['ok'], 'turning off is fine');
        T::eq($before, file_get_contents($P['appdataBackupConfig']), 'and neither touches the file');
    }

    public static function testNothingChangesWhileABackupRuns(): void {
        $P = self::box(self::abConfig());
        touch($P['appdataBackupRunning']);
        $before = file_get_contents($P['appdataBackupConfig']);
        $h = new AppdataBackupHook($P);
        T::eq(true, $h->status()['busy'], 'the running state file: busy');
        T::eq(false, $h->set(true)['ok'], 'turning on is refused while it runs');
        T::eq($before, file_get_contents($P['appdataBackupConfig']), 'the file is unchanged');
        unlink($P['appdataBackupRunning']);
        $h->set(true);
        touch($P['appdataBackupRunning']);
        T::eq(false, $h->set(false)['ok'], 'turning off is refused while it runs too');
        T::eq(self::HOOK, self::stored($P)['postRunScript'], 'and the hook stays');
    }

    public static function testKeepsModeAndAddsAMissingKey(): void {
        $cfg = json_decode(self::abConfig(), true);
        unset($cfg['postRunScript']);
        $P = self::box(json_encode($cfg, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        chmod($P['appdataBackupConfig'], 0600);
        $h = new AppdataBackupHook($P);
        T::eq('off', $h->status()['state'], 'an older config.json without the key: off');
        T::eq(true, $h->set(true)['ok'], 'turning on adds the key');
        clearstatcache();
        T::eq(0600, fileperms($P['appdataBackupConfig']) & 0777, 'the file keeps its mode');
    }

    public static function testExtraScheduleOwnScripts(): void {
        $P = self::box(self::abConfig(['extraSchedule' => 'yes', 'extraScripts' => 'own', 'extraPostRunScript' => '']));
        $h = new AppdataBackupHook($P);
        $h->set(true);
        T::eq(self::HOOK, self::stored($P)['extraPostRunScript'], "an empty extra post-run script gets 3U's hook too");
        T::eq(false, $h->status()['extraOwn'], 'so the extra schedule is covered');
        $h->set(false);
        T::eq('', self::stored($P)['extraPostRunScript'], 'and off clears it again');
        $P = self::box(self::abConfig(['extraSchedule' => 'yes', 'extraScripts' => 'own', 'extraPostRunScript' => '/boot/x.sh']));
        $h = new AppdataBackupHook($P);
        $h->set(true);
        T::eq('/boot/x.sh', self::stored($P)['extraPostRunScript'], "the extra schedule's own script is left alone");
        T::eq(true, $h->status()['extraOwn'], 'and reported as not covered');
        $P = self::box(self::abConfig(['extraSchedule' => 'yes', 'extraScripts' => '']));
        T::eq(false, (new AppdataBackupHook($P))->status()['extraOwn'],
            'an extra schedule using the main scripts runs the hook too');
    }

    /**
     * The hook script: `3u check --auto` only after a successful backup; exit 0
     * to Appdata Backup whatever 3U's code, which goes to the log. A stub runner
     * records its arguments.
     */
    public static function testPostRunHookRunsOnlyAfterSuccess(): void {
        $root = dirname(__DIR__);
        $d = threeu_tmpdir('abhook-run');
        $stub = "$d/runner";
        file_put_contents($stub, "#!/bin/sh\necho \"\$@\" >> \"$d/calls\"\nexit \${STUB_RC:-0}\n");
        chmod($stub, 0755);
        $run = function (array $args, int $rc = 0) use ($root, $stub): array {
            $cmd = 'THREEU_RUNNER=' . escapeshellarg($stub) . ' STUB_RC=' . $rc . ' '
                . escapeshellarg($root . '/tools/php') . ' ' . escapeshellarg($root . '/source/scripts/ab-post-run');
            foreach ($args as $a) $cmd .= ' ' . escapeshellarg($a);
            exec($cmd . ' 2>&1', $out, $code);
            return [$code, implode("\n", $out)];
        };
        [$code, $out] = $run(['post-run', '/mnt/user/backup/ab_20261213', 'false']);
        T::eq(0, $code, 'a failed backup: exit 0');
        T::ok(!is_file("$d/calls"), 'and 3U is not run');
        T::ok(str_contains($out, 'the backup did not succeed'), 'the backup log says why');
        [$code] = $run(['pre-run', '/mnt/user/backup/ab_20261213', 'true']);
        T::ok(!is_file("$d/calls"), 'another hook event does not run 3U either');
        [$code, $out] = $run(['post-run', '/mnt/user/backup/ab_20261213', 'true']);
        T::eq(0, $code, 'a successful backup: the runner exit code, 0');
        T::eq("check --auto\n", (string)@file_get_contents("$d/calls"), 'runs check --auto once');
        T::ok(str_contains($out, 'check --auto exit 0 (done)'), 'and logs the exit code');
        foreach ([2 => 'busy: another 3U run holds the lock', 3 => 'some updates failed', 4 => 'Docker or the network is down', 1 => 'failed'] as $rc => $why) {
            [$code, $out] = $run(['post-run', '/mnt/user/backup/ab_20261213', 'true'], $rc);
            T::eq(0, $code, "3U exit $rc: still 0 to Appdata Backup, so the backup gets no warning");
            T::ok(str_contains($out, "exit $rc ($why)"), "and 3U's code $rc is logged with the reason");
        }
        threeu_rrmdir($d);
    }
}
