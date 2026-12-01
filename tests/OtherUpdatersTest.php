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
                'fcpPlugin' => "$d/plugins/fix.common.problems.plg",
                'fcpIgnoreList' => "$d/fcp-ignoreList.json", 'dockerTmp' => "$d/docker-tmp",
                'fcpSettings' => "$d/fcp-settings.json", 'caAppsPlugin' => "$d/plugins/community.applications.plg",
                'caAppsCfg' => "$d/ca.cfg", 'dir' => $d];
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

        // Fix Common Problems is named only while one of its warnings is live
        $fcp = fn () => array_values(array_filter(threeu_other_updaters($P), fn ($o) => $o['name'] === 'Fix Common Problems'))[0] ?? null;
        touch($P['fcpPlugin']);
        T::eq(null, $fcp(), "Unraid's checks on: Fix Common Problems has nothing to warn about");
        unlink($P['dynamixFlash'] . '/plugin-check.cron');
        T::ok(str_contains($fcp()['action'] ?? '', '"Plugin Update Check not enabled"'),
            "the plugin check off: name its warning and say to ignore it");
        file_put_contents($P['fcpIgnoreList'], json_encode(['Plugin Update Check not enabled' => 'true']));
        T::eq(null, $fcp(), 'a warning already on its ignore list is not repeated');
        unlink($P['dynamixFlash'] . '/docker-update.cron');
        unlink(dirname($P['caSettings']) . '/docker_update.cron');
        T::eq(null, $fcp(), 'the Docker check off while Docker is stopped: FCP does not warn');
        mkdir($P['dockerTmp']);
        T::ok(str_contains($fcp()['action'] ?? '', '"Docker Update Check not enabled"'), 'with Docker running it does');
        touch(dirname($P['caSettings']) . '/docker_update.cron');
        T::eq(null, $fcp(), 'CA Auto Update scheduling containers silences that FCP warning too');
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

    /** CA's own update check is on unless its setting says no; it runs on every Apps tab visit. */
    public static function testCommunityApplicationsUpdateCheck(): void {
        $P = self::box();
        $has = fn () => in_array("Community Applications' update check", self::names($P), true);
        T::eq(false, $has(), 'CA not installed: nothing to say');
        touch($P['caAppsPlugin']);
        T::eq(true, $has(), 'installed with no setting saved: its default is on');
        file_put_contents($P['caAppsCfg'], "notifications=\"yes\"\nupdateCheck=\"yes\"\n");
        T::eq(true, $has(), 'updateCheck yes: named');
        file_put_contents($P['caAppsCfg'], "updateCheck=\"no\"\n");
        T::eq(false, $has(), 'updateCheck no: not named');
    }

    /** Fix Common Problems' scheduled scan notifies about out-of-date plugins while it runs with warning notifications. */
    public static function testFixCommonProblemsOwnScan(): void {
        $P = self::box();
        touch($P['dynamixFlash'] . '/plugin-check.cron');
        touch($P['dynamixFlash'] . '/docker-update.cron');
        touch($P['fcpPlugin']);
        $fcp = fn () => array_values(array_filter(threeu_other_updaters($P), fn ($o) => $o['name'] === 'Fix Common Problems'))[0]['action'] ?? null;
        T::eq(null, $fcp(), 'no background scan (its default): nothing to say');
        file_put_contents($P['fcpSettings'], json_encode(['frequency' => 'daily', 'notifications' => 'all']));
        T::ok(str_contains((string)$fcp(), 'Errors Only'), 'a daily scan that notifies warnings: say how to quiet it');
        file_put_contents($P['fcpSettings'], json_encode(['frequency' => 'daily', 'notifications' => 'errors']));
        T::eq(null, $fcp(), 'errors-only notifications: its out-of-date warnings stay quiet');
        file_put_contents($P['fcpSettings'], json_encode(['frequency' => 'daily', 'notifications' => 'all']));
        file_put_contents($P['caSettings'], json_encode(['Global' => 'true']));
        T::eq(null, $fcp(), 'CA Auto Update updating every plugin: FCP skips the check');
    }
}
