<?php
/** ConfigTest: settings load, merge, validation and save. */
final class ConfigTest {
    private static function mk(?array $userSettings = null, ?string $rawUser = null, ?array $defaults = null): Config {
        $dir = threeu_tmpdir('config');
        $defaultsFile = $dir . '/default-settings.json';
        $userFile = $dir . '/settings.json';
        file_put_contents($defaultsFile, json_encode($defaults ?? [
            'version' => 1,
            'plugins' => ['ignored' => []],
            'containers' => ['ignored' => []],
            'schedule' => ['preset' => 'daily', 'cron' => '0 3 * * *'],
            'autoUpdate' => ['plugins' => false, 'containers' => false],
            'notify' => ['onUpdatesFound' => true, 'onAutoUpdated' => true, 'onFailure' => true,
                         'bitmask' => 5],
            'releaseAge' => ['pluginMinDays' => 0, 'imageMinDays' => 0],
        ]));
        if ($rawUser !== null) file_put_contents($userFile, $rawUser);
        elseif ($userSettings) file_put_contents($userFile, json_encode($userSettings));
        return new Config($defaultsFile, $userFile);
    }

    public static function testDefaultsMerge(): void {
        $c = self::mk(); // no user file → pure defaults
        $s = $c->load();
        T::eq([], $s['plugins']['ignored'], 'default plugins.ignored');
        T::eq('daily', $s['schedule']['preset'], 'the default schedule is the daily preset');
        T::eq('0 3 * * *', $s['schedule']['cron'], 'default cron is the daily preset');
        T::eq(5, $s['notify']['bitmask'], 'default bitmask');
        T::eq(0, $s['releaseAge']['pluginMinDays'], 'default plugin release age');
        T::eq(0, $s['releaseAge']['imageMinDays'], 'default image release age');
        T::eq('', $c->loadError, 'no load error');
        // partial user settings merge over defaults
        $c = self::mk(['plugins' => ['ignored' => ['a.plg']]]);
        $s = $c->load();
        T::eq(['a.plg'], $s['plugins']['ignored'], 'user ignore list replaces');
        T::eq([], $s['containers']['ignored'], 'sibling defaults intact');
        T::eq(false, $s['autoUpdate']['plugins'], 'deep defaults intact');
    }

    /** JSON `{}` decodes to []: over an object it is an empty object, not a list. */
    public static function testEmptyObjectMergesAsAnObject(): void {
        $m = Config::merge(['github' => ['token' => 'x'], 'plugins' => ['ignored' => ['a.plg']]],
                           ['github' => [], 'plugins' => ['ignored' => []]]);
        T::eq(['token' => 'x'], $m['github'], 'an empty object keeps the section it merges into');
        T::eq([], $m['plugins']['ignored'], 'an empty list still replaces a list');
    }

    /** A payload that omits a section keeps the STORED value, not the default. */
    public static function testPartialSaveKeepsStoredValues(): void {
        $dir = threeu_tmpdir('partial');
        $full = self::mk()->load();
        $defaultsFile = $dir . '/default-settings.json';
        file_put_contents($defaultsFile, json_encode($full));
        $c = new Config($defaultsFile, $dir . '/settings.json');
        $s = $full;
        $s['github']['token'] = 'ghp_example';
        $s['plugins']['ignored'] = ['a.plg'];
        T::ok($c->save($s)['ok'], 'first save ok');
        $partial = $full;
        unset($partial['github'], $partial['plugins']);
        T::ok((new Config($defaultsFile, $dir . '/settings.json'))->save($partial)['ok'], 'partial save ok');
        $after = (new Config($defaultsFile, $dir . '/settings.json'))->load();
        T::eq('ghp_example', $after['github']['token'], 'an omitted github section keeps the stored token');
        T::eq(['a.plg'], $after['plugins']['ignored'], 'an omitted plugins section keeps the stored ignore list');
    }

    public static function testRoundtripSaveLoadAtomic(): void {
        $dir = threeu_tmpdir('roundtrip');
        // a full settings object: the UI sends the whole form
        $full = self::mk()->load();
        $defaultsFile = $dir . '/default-settings.json';
        file_put_contents($defaultsFile, json_encode($full));
        $c = new Config($defaultsFile, $dir . '/settings.json');
        $s = $full;
        $s['releaseAge']['pluginMinDays'] = 14;
        $s['releaseAge']['imageMinDays'] = 30;
        $before = scandir($dir);
        $r = $c->save($s);
        T::ok($r['ok'], 'save ok');
        $after = scandir($dir);
        T::ok(count($after) === count($before) + 1, 'atomic write: exactly one new file (temp renamed, none left behind)');
        T::ok(!in_array('settings.json.tmp.' . getmypid(), $after, true), 'no temp file remains');
        $c2 = new Config($defaultsFile, $dir . '/settings.json');
        T::eq(14, $c2->load()['releaseAge']['pluginMinDays'], 'the plugin value persists');
        T::eq(30, $c2->load()['releaseAge']['imageMinDays'], 'the container value persists on its own');
        // overwriting an existing file also leaves no temp
        $r = $c->save($s);
        T::ok($r['ok'], 'resave ok');
        T::eq(count($after), count(scandir($dir)), 'resave replaces in place, no temp left');
    }

    public static function testValidationMatrix(): void {
        $base = self::mk()->load();
        $bad = function (array $over) use ($base) {
            $s = $base;
            foreach ($over as $path => $v) {
                $parts = explode('.', $path);
                $ref = &$s;
                foreach ($parts as $p) $ref = &$ref[$p];
                $ref = $v;
                unset($ref);
            }
            return Config::validate($s)['errors'];
        };
        // enums
        T::ok(isset($bad(['schedule.preset' => 'biweekly'])['schedule.preset']), 'bad preset rejected');
        T::ok(!isset($bad(['schedule.preset' => 'monthly'])['schedule.preset']), 'monthly preset accepted');
        T::ok(!isset($bad(['schedule.preset' => 'off'])['schedule.preset']), 'off preset accepted');
        // cron
        T::ok(isset($bad(['schedule.cron' => '61 3 * * *'])['schedule.cron']), 'minute 61 rejected');
        T::ok(isset($bad(['schedule.cron' => '* * *'])['schedule.cron']), '3 fields rejected');
        T::ok(isset($bad(['schedule.cron' => '* * * * 8'])['schedule.cron']), 'dow 8 rejected');
        T::ok(isset($bad(['schedule.cron' => '* 25 * * *'])['schedule.cron']), 'hour 25 rejected');
        T::ok(isset($bad(['schedule.cron' => '*/0 * * * *'])['schedule.cron']), 'step 0 rejected');
        T::ok(!isset($bad(['schedule.cron' => '* * * * sun'])['schedule.cron']), 'dow name sun accepted');
        T::ok(!isset($bad(['schedule.cron' => '17 3 * jan *'])['schedule.cron']), 'month name jan accepted');
        T::ok(!isset($bad(['schedule.cron' => '*/15 3-5 * * 1-5'])['schedule.cron']), 'steps+ranges accepted');
        T::ok(!isset($bad(['schedule.cron' => '1,30 3 * * *'])['schedule.cron']), 'lists accepted');
        // bounds
        T::ok(isset($bad(['notify.bitmask' => 8])['notify.bitmask']), 'bitmask 8 rejected');
        T::ok(isset($bad(['notify.bitmask' => -1])['notify.bitmask']), 'bitmask -1 rejected');
        T::ok(!isset($bad(['notify.bitmask' => 7])['notify.bitmask']), 'bitmask 7 accepted');
        T::ok(isset($bad(['releaseAge.pluginMinDays' => -1])['releaseAge.pluginMinDays']), 'pluginMinDays -1 rejected');
        T::ok(isset($bad(['releaseAge.pluginMinDays' => 366])['releaseAge.pluginMinDays']), 'pluginMinDays 366 rejected');
        T::ok(!isset($bad(['releaseAge.pluginMinDays' => 365])['releaseAge.pluginMinDays']), 'pluginMinDays 365 accepted');
        T::ok(isset($bad(['releaseAge.imageMinDays' => -1])['releaseAge.imageMinDays']), 'imageMinDays -1 rejected');
        T::ok(isset($bad(['releaseAge.imageMinDays' => 366])['releaseAge.imageMinDays']), 'imageMinDays 366 rejected');
        T::ok(!isset($bad(['releaseAge.imageMinDays' => 365])['releaseAge.imageMinDays']), 'imageMinDays 365 accepted');
        // version mismatch
        T::ok(isset($bad(['version' => 2])['version']), 'version 2 rejected');
        // ignored-list pattern
        T::ok(isset($bad(['plugins.ignored' => ['ok.plg', 'bad name!']])['plugins.ignored']), 'bad ignored id rejected');
        T::ok(!isset($bad(['plugins.ignored' => ['user.scripts.plg', 'ca.update.applications.plg']])['plugins.ignored']), 'legal ignored ids accepted');
        // booleans
        T::ok(isset($bad(['autoUpdate.plugins' => 'yes'])['autoUpdate.plugins']), 'non-bool gate rejected');
    }

    public static function testUnknownKeyPreservedAndWarned(): void {
        $c = self::mk(['version' => 1, 'futureThing' => ['a' => 1]]);
        $s = $c->load();
        T::ok(isset($s['futureThing']), 'unknown key preserved in merged settings');
        T::eq(['unknown key \'futureThing\' preserved'], $c->warnings, 'warning emitted');
        $v = Config::validate($s);
        T::ok(!$v['errors'], 'unknown key is not an error');
        T::eq(['unknown key \'futureThing\' preserved'], $v['warnings'], 'validate warns identically');
    }

    public static function testCorruptFlashSettings(): void {
        $c = self::mk(null, '{ this is not json !!');
        $s = $c->load();
        T::eq('daily', $s['schedule']['preset'], 'defaults used when flash JSON corrupt');
        T::eq('settings-defaults-used', $c->loadError, 'loadError flag set');
        // never crashes, validation still works
        T::ok(!Config::validate($s)['errors'], 'defaults validate');
    }

    public static function testSaveRejectsInvalid(): void {
        $dir = threeu_tmpdir('save-reject');
        $defaultsFile = $dir . '/default-settings.json';
        file_put_contents($defaultsFile, json_encode(['version' => 1]));
        $c = new Config($defaultsFile, $dir . '/settings.json');
        $s = $c->defaults();
        $s['releaseAge']['pluginMinDays'] = 999;
        $s['releaseAge']['imageMinDays'] = -1;
        $r = $c->save($s);
        T::ok(!$r['ok'], 'invalid save refused');
        T::eq('must be 0-365', $r['errors']['releaseAge.pluginMinDays'] ?? '', 'the plugin age field is named');
        T::eq('must be 0-365', $r['errors']['releaseAge.imageMinDays'] ?? '', 'the container age field is named');
        T::ok(!is_file($dir . '/settings.json'), 'nothing written on invalid save');
    }

    /** The ignore list: an id list per scope, same grammar as the selection. */
    public static function testIgnoredListPureValidatedAndPersisted(): void {
        $s = self::mk()->load();
        T::eq([], $s['plugins']['ignored'], 'default plugins.ignored is empty');
        T::eq([], $s['containers']['ignored'], 'default containers.ignored is empty');
        // a partial user file merges over the defaults (objects merge, lists replace)
        T::eq([], self::mk(['plugins' => ['ignored' => ['a.plg']]])->load()['containers']['ignored'],
            'the sibling scope keeps its default ignore list');

        // pure add/remove: idempotent, order preserving, scope isolated
        $s = self::mk()->load();
        $s = Config::withIgnored($s, 'plugin', 'a.plg', true);
        $s = Config::withIgnored($s, 'container', 'plex', true);
        $s = Config::withIgnored($s, 'plugin', 'test.plg', true);
        $s = Config::withIgnored($s, 'plugin', 'a.plg', true);
        T::eq(['a.plg', 'test.plg'], $s['plugins']['ignored'], 'ignored ids stored once, in ignore order');
        T::eq(['plex'], $s['containers']['ignored'], 'the other scope is untouched');
        T::ok(!Config::validate($s)['errors'], 'a populated ignore list validates');
        $s = Config::withIgnored($s, 'plugin', 'a.plg', false);
        T::eq(['test.plg'], $s['plugins']['ignored'], 'un-ignore removes the id and keeps the rest');

        // validation: the selection grammar applies to the ignore list too
        $base = self::mk()->load();
        $bad = $base; $bad['plugins']['ignored'] = ['ok.plg', 'bad name!'];
        T::ok(isset(Config::validate($bad)['errors']['plugins.ignored']), 'bad ignored id rejected');
        $bad = $base; $bad['containers']['ignored'] = 'plex';
        T::ok(isset(Config::validate($bad)['errors']['containers.ignored']), 'non-list ignored rejected');
        $ok = $base; $ok['containers']['ignored'] = ['plex', 'sonarr-4k'];
        T::ok(!isset(Config::validate($ok)['errors']['containers.ignored']), 'legal ignored ids accepted');

        // save + reload: the list lives in the settings file (flash, reboot-safe)
        $dir = threeu_tmpdir('ignore-roundtrip');
        $defaultsFile = $dir . '/default-settings.json';
        file_put_contents($defaultsFile, json_encode(self::mk()->load()));
        $c = new Config($defaultsFile, $dir . '/settings.json');
        $r = $c->save(Config::withIgnored($c->load(), 'plugin', 'a.plg', true));
        T::ok($r['ok'], 'save with an ignore list ok');
        T::eq(['a.plg'], (new Config($defaultsFile, $dir . '/settings.json'))->load()['plugins']['ignored'],
            'the ignore list reloads from the settings file');
        threeu_rrmdir($dir);
    }
}
