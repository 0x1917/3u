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
    }

    public static function testAppdataBackupFollowsItsOwnDefaultRule(): void {
        $P = self::box();
        $write = fn (array $c) => file_put_contents($P['appdataBackupConfig'], json_encode($c));
        $has = fn () => in_array('Appdata Backup', self::names($P), true);

        $write(['containerSettings' => ['plex' => ['updateContainer' => '', 'skip' => 'no']]]);
        T::eq(false, $has(), 'an empty value takes the default, which is no');
        $write(['defaults' => ['updateContainer' => 'yes'], 'extraDefaultUpdateContainer' => null,
                'containerSettings' => ['plex' => ['updateContainer' => '', 'skip' => 'no']]]);
        T::eq(true, $has(), 'the Settings tab default (defaults.updateContainer) of yes updates an unset container');
        $write(['defaults' => ['updateContainer' => 'yes'],
                'containerSettings' => ['plex' => ['updateContainer' => 'no', 'skip' => 'no']]]);
        T::eq(false, $has(), 'a container set to no overrides that default');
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

    /** Fix Common Problems counts only while its own container update check is on (its default). */
    public static function testFixCommonProblemsContainerCheck(): void {
        $P = self::box();
        $has = fn () => in_array('Fix Common Problems', self::names($P), true);
        T::eq(false, $has(), 'not installed: nothing to say');
        touch($P['fcpPlugin']);
        T::eq(true, $has(), 'installed with no setting saved: the check defaults to yes');
        file_put_contents($P['fcpSettings'], json_encode(['dockerContainerCheck' => 'true', 'frequency' => 'daily']));
        T::eq(true, $has(), 'the check on: named');
        file_put_contents($P['fcpSettings'], json_encode(['dockerContainerCheck' => 'false', 'notifications' => 'all']));
        T::eq(false, $has(), 'the check off: not named, whatever its other settings');
    }

    /** The Appdata Backup advice points to the route that keeps a backup before each update. */
    public static function testAppdataBackupAdvicePointsToRunAfterBackup(): void {
        $P = self::box();
        file_put_contents($P['appdataBackupConfig'], json_encode(
            ['containerSettings' => ['plex' => ['updateContainer' => 'yes', 'skip' => 'no']]]));
        $ab = array_values(array_filter(threeu_other_updaters($P), fn ($o) => $o['name'] === 'Appdata Backup'));
        T::ok(str_contains($ab[0]['action'] ?? '', 'Run after Appdata Backup'),
            'the action names Run after Appdata Backup in 3U Settings');
        T::ok(str_contains($ab[0]['action'] ?? '', '"Update containers after backup" to No'),
            'and still says which Appdata Backup setting to change');
    }
}
