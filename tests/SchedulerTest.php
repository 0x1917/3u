<?php
/** SchedulerTest: cron expression validation and job installation. */
final class SchedulerTest {
    private static function settings(string $preset, string $cron): array {
        return ['schedule' => ['preset' => $preset, 'cron' => $cron]];
    }

    public static function testPresetMapping(): void {
        T::eq('0 * * * *', Cron::lineFor(self::settings('hourly', '37 3 * * *')), 'hourly → 0 * * * *');
        T::eq('0 3 * * *', Cron::lineFor(self::settings('daily', '37 3 * * *')), 'daily → 0 3 * * *');
        T::eq('0 3 * * 0', Cron::lineFor(self::settings('weekly', '37 3 * * *')), 'weekly → 0 3 * * 0');
        T::eq('0 3 1 * *', Cron::lineFor(self::settings('monthly', '37 3 * * *')), 'monthly → 0 3 1 * *');
        // preset wins over the raw cron field (cron field is informational for presets)
        T::eq('0 * * * *', Cron::lineFor(self::settings('hourly', 'garbage')), 'preset maps regardless of stored cron');
        // custom passthrough (validated)
        T::eq('23 */6 * * 1-5', Cron::lineFor(self::settings('custom', '23 */6 * * 1-5')), 'custom passthrough');
        T::eq(null, Cron::lineFor(self::settings('custom', '99 * * * *')), 'custom invalid → null');
        T::eq(null, Cron::lineFor(self::settings('nope', '* * * * *')), 'unknown preset → null');
        T::eq(null, Cron::lineFor(self::settings('off', '37 3 * * *')), 'off → null, whatever the stored cron');
    }

    public static function testDisabled(): void {
        T::ok(Cron::isDisabled(self::settings('off', '37 3 * * *')), 'off preset is disabled');
        T::ok(!Cron::isDisabled(self::settings('daily', '37 3 * * *')), 'daily preset is not disabled');
        T::ok(!Cron::isDisabled(self::settings('custom', '37 3 * * *')), 'custom preset is not disabled');
    }

    /** A step needs a base (`*`, a value or a range): cron refuses a bare `/5`. */
    public static function testBareStepRejected(): void {
        T::ok(!Cron::validateExpr('/5 * * * *'), 'bare step in the minute field is invalid');
        T::ok(!Cron::validateExpr('0 3 /2 * *'), 'bare step in the day field is invalid');
        T::ok(Cron::validateExpr('*/5 * * * *'), 'star step stays valid');
        T::ok(Cron::validateExpr('0-30/5 * * * *'), 'range step stays valid');
    }

    /**
     * Every preset fires on a rounded hour/minute: the minute field is 0 and
     * the hour field is 0 or a whole hour. A preset schedule is the default a
     * fresh install runs, so it must read as a plain time, not a stray minute
     * (regression: the 17/37-minute presets).
     */
    public static function testPresetsAreRounded(): void {
        foreach (Cron::PRESETS as $preset => $expr) {
            $fields = preg_split('/\s+/', $expr);
            T::eq('0', $fields[0], "$preset fires on the hour (minute 0): $expr");
            if ($fields[1] !== '*') {
                T::ok((bool)preg_match('/^\d{1,2}$/', $fields[1]),
                    "$preset fires at a whole hour: $expr");
            }
            T::ok(Cron::validateExpr($expr), "$preset is a valid cron expression: $expr");
        }
        T::eq('0 3 * * 0', Cron::PRESETS['weekly'],
            'the weekly default is the rounded 03:00 line');
    }

    public static function testCronFileContent(): void {
        $dir = threeu_tmpdir('cron');
        $cronFile = $dir . '/3u.cron';
        $runner = '/usr/local/emhttp/plugins/3u/scripts/3u';
        $execs = [];
        $cron = new Cron($cronFile, $runner, function (string $cmd) use (&$execs) {
            $execs[] = $cmd;
            return 0;
        });
        $job = $cron->jobLine('37 3 * * *');
        T::eq('37 3 * * * ' . $runner . ' check --auto nchan >/dev/null 2>&1', $job, 'job = line + runner path + check --auto nchan');
        $changed = $cron->install($job);
        T::ok($changed, 'install reports change on first write');
        T::ok(is_file($cronFile), 'cron file created');
        T::eq($job . "\n", (string)file_get_contents($cronFile), 'file content = job line + newline');
        T::ok(in_array('/usr/local/sbin/update_cron', $execs, true), 'update_cron invoked on change');
        // unchanged → no-op, no exec
        $n = count($execs);
        $changed2 = $cron->install($job);
        T::ok(!$changed2, 'no-op when unchanged');
        T::eq($n, count($execs), 'update_cron NOT re-invoked when unchanged');
        // changed → rewrite + update_cron again
        $job2 = $cron->jobLine('17 * * * *');
        $changed3 = $cron->install($job2);
        T::ok($changed3, 'change detected on rewrite');
        T::eq($job2 . "\n", (string)file_get_contents($cronFile), 'file rewritten');
        T::eq($n + 1, count($execs), 'update_cron re-invoked on change');
    }

    public static function testRemove(): void {
        $dir = threeu_tmpdir('cron-remove');
        $cronFile = $dir . '/3u.cron';
        $runner = '/usr/local/emhttp/plugins/3u/scripts/3u';
        $execs = [];
        $cron = new Cron($cronFile, $runner, function (string $cmd) use (&$execs) {
            $execs[] = $cmd;
            return 0;
        });
        T::eq(null, $cron->remove(), 'remove before install → null');
        $cron->install($cron->jobLine('37 3 * * *'));
        T::ok(is_file($cronFile), 'cron file present before remove');
        $changed = $cron->remove();
        T::ok($changed, 'remove reports change');
        T::ok(!is_file($cronFile), 'cron file removed');
        T::ok(in_array('/usr/local/sbin/update_cron', $execs, true), 'update_cron invoked on removal');
        $n = count($execs);
        T::eq(null, $cron->remove(), 'second remove → null');
        T::eq($n, count($execs), 'update_cron NOT re-invoked when already absent');
    }

}
