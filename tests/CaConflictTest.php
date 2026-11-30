<?php
/**
 * CaConflictTest — the warning that Community Applications Auto Update will
 * also update items 3U updates automatically. The fixtures use CA Auto Update's
 * own formats: plugins in AutoUpdateSettings.json (`Global`, `<name>.plg`
 * set to "true"), containers in DockerUpdateSettings.json (`global` /
 * `dockerUpdateAll`, `containers.<name>.name`), each acted on only while its
 * cron file exists.
 */
final class CaConflictTest {
    private static function box(?array $plugins = null, ?array $docker = null, bool $pluginCron = true,
                                bool $dockerCron = true, bool $installed = true): array {
        $dir = threeu_tmpdir('ca');
        $ca = $dir . '/ca.update.applications';
        @mkdir($ca, 0755, true);
        if ($installed) touch($dir . '/ca.update.applications.plg');
        if ($plugins !== null) file_put_contents($ca . '/AutoUpdateSettings.json', json_encode($plugins));
        if ($docker !== null) file_put_contents($ca . '/DockerUpdateSettings.json', json_encode($docker));
        if ($pluginCron) touch($ca . '/plugin_update.cron');
        if ($dockerCron) touch($ca . '/docker_update.cron');
        return ['caPlugin' => $dir . '/ca.update.applications.plg',
                'caSettings' => $ca . '/AutoUpdateSettings.json',
                'caDockerSettings' => $ca . '/DockerUpdateSettings.json'];
    }

    private static function settings(bool $plugins, bool $containers, array $ignoredP = [], array $ignoredC = []): array {
        return ['autoUpdate' => ['plugins' => $plugins, 'containers' => $containers],
                'plugins' => ['ignored' => $ignoredP], 'containers' => ['ignored' => $ignoredC]];
    }

    public static function testPlugins(): void {
        $on = self::settings(true, false);
        T::eq(true, threeu_ca_conflict(self::box(['Global' => 'true']), $on), 'CA updates every plugin');
        T::eq(false, threeu_ca_conflict(self::box(['Global' => 'false']), $on), 'CA plugin updates off');
        T::eq(false, threeu_ca_conflict(self::box(['Global' => 'true'], null, false), $on),
            'no CA plugin schedule: CA updates nothing');
        T::eq(true, threeu_ca_conflict(self::box(['Global' => 'false', 'tailscale.plg' => 'true']), $on),
            'CA updates one plugin 3U also updates');
        T::eq(false, threeu_ca_conflict(self::box(['Global' => 'false', 'tailscale.plg' => 'true']),
            self::settings(true, false, ['tailscale.plg'])), 'that plugin is ignored in 3U');
        T::eq(false, threeu_ca_conflict(self::box(['Global' => 'true']), self::settings(false, true)),
            '3U does not auto-update plugins');
    }

    public static function testContainers(): void {
        $on = self::settings(false, true);
        T::eq(true, threeu_ca_conflict(self::box(null, ['global' => ['dockerUpdateAll' => 'yes']]), $on),
            'CA updates every container');
        T::eq(false, threeu_ca_conflict(self::box(['dockerUpdateAll' => 'yes'], null), $on),
            'the flag is read from the docker settings, not the plugin settings');
        T::eq(true, threeu_ca_conflict(self::box(null, ['global' => ['dockerUpdateAll' => 'no'],
            'containers' => ['plex' => ['name' => 'plex']]]), $on), 'CA updates one container 3U also updates');
        T::eq(false, threeu_ca_conflict(self::box(null, ['global' => ['dockerUpdateAll' => 'no'],
            'containers' => ['plex' => ['name' => 'plex']]]), self::settings(false, true, [], ['plex'])),
            'that container is ignored in 3U');
        T::eq(false, threeu_ca_conflict(self::box(null, ['global' => ['dockerUpdateAll' => 'yes']], true, false), $on),
            'no CA container schedule');
        T::eq(false, threeu_ca_conflict(self::box(['Global' => 'true'], ['global' => ['dockerUpdateAll' => 'yes']],
            true, true, false), self::settings(true, true)), 'CA Auto Update not installed');
    }
}
