<?php
/**
 * OtherUpdatersTest — the update tools the first-install notice names: only
 * those actually on, read the way each tool reads its own setting.
 */
final class OtherUpdatersTest {
    private static function box(): array {
        $d = threeu_tmpdir('others');
        foreach (['dynamix', 'ca.update.applications', 'appdata.backup', 'plugins'] as $s) @mkdir("$d/$s", 0755, true);
        return ['dynamixFlash' => "$d/dynamix", 'caSettings' => "$d/ca.update.applications/AutoUpdateSettings.json",
                'caPlugin' => "$d/plugins/ca.update.applications.plg",
                'appdataBackupConfig' => "$d/appdata.backup/config.json",
                'fcpPlugin' => "$d/plugins/fix.common.problems.plg", 'dir' => $d];
    }

    private static function names(array $P): array {
        return array_column(threeu_other_updaters($P), 'name');
    }

    public static function testOnlyToolsInUseAreNamed(): void {
        $P = self::box();
        T::eq([], self::names($P), 'nothing installed or scheduled: nothing to say');

        touch($P['dynamixFlash'] . '/plugin-check.cron');
        touch($P['dynamixFlash'] . '/docker-update.cron');
        T::eq(["Unraid's plugin update check", "Unraid's Docker update check"], self::names($P),
            "Unraid's checks while their cron files exist");

        touch($P['caPlugin']);
        T::ok(!in_array('Community Applications Auto Update', self::names($P), true),
            'CA Auto Update installed but scheduling nothing is not named');
        touch(dirname($P['caSettings']) . '/docker_update.cron');
        T::ok(in_array('Community Applications Auto Update', self::names($P), true), 'with a schedule it is');

        touch($P['fcpPlugin']);
        T::ok(in_array('Fix Common Problems', self::names($P), true), 'Fix Common Problems when installed');
        $fcp = threeu_other_updaters($P)[count(threeu_other_updaters($P)) - 1];
        T::ok(str_contains($fcp['action'], 'ignore'), 'and the advice is to ignore its warnings, not to remove it');
    }

    public static function testAppdataBackupFollowsItsOwnDefaultRule(): void {
        $P = self::box();
        $write = fn (array $c) => file_put_contents($P['appdataBackupConfig'], json_encode($c));
        $has = fn () => in_array('Appdata Backup', self::names($P), true);

        $write(['containerSettings' => ['plex' => ['updateContainer' => '', 'skip' => 'no']]]);
        T::eq(false, $has(), 'an empty value takes the default, which is no');
        $write(['extraDefaultUpdateContainer' => 'yes', 'containerSettings' => ['plex' => ['updateContainer' => '']]]);
        T::eq(true, $has(), 'an empty value under a yes default updates after backup');
        $write(['extraDefaultUpdateContainer' => 'yes', 'containerSettings' => ['plex' => ['updateContainer' => 'no']]]);
        T::eq(false, $has(), 'a container set to no overrides the default');
        $write(['containerSettings' => ['plex' => ['updateContainer' => 'yes', 'skip' => 'yes']]]);
        T::eq(false, $has(), 'a skipped container is never updated');
        $write(['containerSettings' => ['plex' => ['updateContainer' => 'yes', 'skip' => 'no']]]);
        T::eq(true, $has(), 'a container set to yes is');
    }
}
