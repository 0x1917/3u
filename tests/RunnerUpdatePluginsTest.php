<?php
/**
 * RunnerUpdatePluginsTest — the batch-exit-code regression at the level that
 * would have caught it: the REAL scripts/3u `update-all plugins` path, driven with no
 * canned executor, against a stub `plugin` child via the THREEU_PLUGIN_CLI
 * hook. The old code shelled out to the `multiplugin` batch, which always
 * exits 0, so every attempted plugin was narrated "updated" and the runner
 * exited 0 even when every update failed. Here the stub FAILS for named ids,
 * so a correct runner must narrate only the failing id as failed and exit 3.
 */
final class RunnerUpdatePluginsTest {
    /** Stub `plugin` CLI: exits 1 for ids listed in $THREEU_STUB_FAIL, else 0. */
    private static function stubPluginCli(): string {
        $path = threeu_tmpdir('plugin-cli') . '/plugin';
        file_put_contents($path, <<<'SH'
#!/bin/sh
# stub `plugin` child for the 3U runner's batch-exit-code regression
id="$2"
echo "plugin: $1 $id"
for f in ${THREEU_STUB_FAIL:-}; do
  if [ "$f" = "$id" ]; then echo "plugin: $id failed" >&2; exit 1; fi
done
exit 0
SH
        );
        chmod($path, 0755);
        return $path;
    }

    /** Scratch state.json with the given plugin ids flagged + actionable. */
    private static function seedState(string $state, array $ids): void {
        $plugins = [];
        foreach ($ids as $id) {
            $plugins[$id] = [
                'id' => $id, 'name' => pathinfo($id, PATHINFO_FILENAME),
                'installedVersion' => '2026.01.01', 'upstreamVersion' => '2026.02.02',
                'scheme' => 'calver', 'available' => true, 'actionable' => true,
                'releaseTs' => null, 'error' => null,
            ];
        }
        file_put_contents($state . '/state.json', json_encode(['schema' => 1, 'plugins' => $plugins]));
    }

    /**
     * Run scripts/3u in a child process with the runner's path constants and
     * the plugin CLI redirected to a scratch tree (env hooks; on-box none is
     * set). $fail is a space-separated list of ids the stub should fail.
     * @return array{0:string,1:int} combined output, exit code
     */
    private static function run(array $args, string $state, string $pluginCli, string $fail): array {
        $root   = dirname(__DIR__);
        $php    = $root . '/tools/php';
        $runner = $root . '/source/scripts/3u';

        $env = [
            'THREEU_STATE_DIR'  => $state,
            'THREEU_FLASH_DIR'  => $state . '/flash',
            'THREEU_PLUGIN_DIR' => $state . '/plug',
            'THREEU_PLUGIN_CLI' => $pluginCli,
            'THREEU_STUB_FAIL'  => $fail,
        ];
        $saved = [];
        foreach ($env as $k => $v) { $saved[$k] = getenv($k); putenv("$k=$v"); }
        $cmdArgs = '';
        foreach ($args as $a) { $cmdArgs .= ' ' . escapeshellarg($a); }
        exec(escapeshellarg($php) . ' ' . escapeshellarg($runner) . $cmdArgs . ' 2>&1', $out, $code);
        foreach ($saved as $k => $v) { putenv($v === false ? $k : "$k=$v"); }
        return [implode("\n", $out), $code];
    }

    public static function testMixedOutcomeFailsOnlyTheFailingId(): void {
        $state = threeu_tmpdir('runner-plugins-mixed');
        self::seedState($state, ['a.plg', 'b.plg']);
        [$out, $code] = self::run(['update-all', 'plugins'], $state, self::stubPluginCli(), 'b.plg');

        T::eq(3, $code, 'runner exits 3 when one plugin fails');
        T::ok(str_contains($out, 'updated a.plg'), 'the succeeding id is narrated updated');
        T::ok(str_contains($out, '1 failed (b.plg)'), 'exactly the failing id is narrated failed');
        T::ok(!str_contains($out, 'updated a.plg, b.plg'),
            'never narrates the failing id as updated');
    }

    public static function testAllFailExits3AndReportsNoneUpdated(): void {
        $state = threeu_tmpdir('runner-plugins-allfail');
        self::seedState($state, ['a.plg', 'b.plg']);
        [$out, $code] = self::run(['update-all', 'plugins'], $state, self::stubPluginCli(), 'a.plg b.plg');

        T::eq(3, $code, 'runner exits 3 when every plugin fails');
        T::ok(str_contains($out, 'updated none; 2 failed (a.plg, b.plg)'),
            'narration reports none updated and both failed');
    }

    public static function testAllSucceedExits0AndReportsUpdated(): void {
        $state = threeu_tmpdir('runner-plugins-ok');
        self::seedState($state, ['a.plg', 'b.plg']);
        [$out, $code] = self::run(['update-all', 'plugins'], $state, self::stubPluginCli(), '');

        T::eq(0, $code, 'runner exits 0 when every plugin succeeds');
        T::ok(str_contains($out, 'updated a.plg, b.plg'), 'both ids narrated updated');
        T::ok(!str_contains($out, 'failed'), 'no failure narrated on the all-ok path');
    }
}
