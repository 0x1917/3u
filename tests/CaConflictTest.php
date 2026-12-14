<?php
/**
 * CaConflictTest — the warning that Auto Update Applications Plugin will
 * also update items 3U updates automatically. AAU is "on" for a type while its
 * own cron file carries a live schedule; it is disabled when both are disabled,
 * so 3U reads the schedule rather than CA's per-item switches.
 */
final class CaConflictTest {
    private static function box(?string $pluginCron = "0 3 * * * /usr/local/emhttp/plugins/ca.update.applications/scripts/updateApplications.php",
                                ?string $dockerCron = "0 3 * * * /usr/local/emhttp/plugins/ca.update.applications/scripts/updateDocker.php",
                                bool $installed = true): array {
        $dir = threeu_tmpdir('ca');
        $ca = $dir . '/ca.update.applications';
        @mkdir($ca, 0755, true);
        if ($installed) touch($dir . '/ca.update.applications.plg');
        if ($pluginCron !== null) file_put_contents($ca . '/plugin_update.cron', "# Generated cron settings for plugin autoupdates\n$pluginCron\n");
        if ($dockerCron !== null) file_put_contents($ca . '/docker_update.cron', "# Generated cron settings for docker autoupdates\n$dockerCron\n");
        return ['caPlugin' => $dir . '/ca.update.applications.plg',
                'caSettings' => $ca . '/AutoUpdateSettings.json',
                'caDockerSettings' => $ca . '/DockerUpdateSettings.json'];
    }

    private static function settings(bool $plugins, bool $containers): array {
        return ['autoUpdate' => ['plugins' => $plugins, 'containers' => $containers]];
    }

    public static function testLiveSchedulesConflict(): void {
        T::eq(true, threeu_ca_conflict(self::box(), self::settings(true, true)),
            'both schedules live and both types auto-updated: a conflict');
        T::eq(true, threeu_ca_conflict(self::box(), self::settings(true, false)),
            'the plugin schedule alone conflicts while 3U auto-updates plugins');
        T::eq(true, threeu_ca_conflict(self::box(), self::settings(false, true)),
            'the container schedule alone conflicts while 3U auto-updates containers');
    }

    public static function testDisabledSchedulesAreOff(): void {
        T::eq(false, threeu_ca_conflict(self::box(null, null), self::settings(true, true)),
            'both schedules disabled: AAU is off');
        T::eq(false, threeu_ca_conflict(self::box('', null), self::settings(true, true)),
            'an empty cron file is disabled');
        T::eq(false, threeu_ca_conflict(self::box("# Generated only", null), self::settings(true, true)),
            'a cron file with only comments is disabled');
    }

    public static function testOtherGates(): void {
        T::eq(false, threeu_ca_conflict(self::box(null, null, false), self::settings(true, true)),
            'AAU not installed');
        T::eq(false, threeu_ca_conflict(self::box(), self::settings(false, false)),
            '3U auto-updates neither type: nothing to fight over');
    }
}
