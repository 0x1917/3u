<?php
/**
 * UpdaterTest — the batch-exit-code regression. The plugin update-all
 * path must drive the per-plugin `plugin update <id>` primitive sequentially
 * and split succeeded vs failed on each real exit code. The old
 * `multiplugin update "a*b"` batch discards its children's exit status and
 * always exits 0, so every attempted id looked "updated".
 */
final class UpdaterTest {
    /** Updater whose executor replays canned [output, exit] responses. */
    private static function fake(array $responses, array &$cmds): Updater {
        $cmds = [];
        return new Updater(['pluginCli' => '/stub/plugin'], function (string $cmd) use (&$cmds, &$responses) {
            $cmds[] = $cmd;
            return array_shift($responses) ?? ['', 0];
        }, function (string $line) {});
    }

    public static function testPerItemSuccessReportsAllUpdated(): void {
        $cmds = [];
        $u = self::fake([['installed ok', 0], ['installed ok', 0]], $cmds);
        $r = $u->updatePlugins(['a.plg', 'b.plg']);
        T::ok($r['ok'], 'all-success loop is ok');
        T::eq(['a.plg', 'b.plg'], $r['updated'], 'both ids reported updated');
        T::eq([], $r['failures'], 'no failures when every item exits 0');
        T::eq(['a.plg', 'b.plg'], $r['attempted'], 'attempted set recorded');
        T::eq(2, count($cmds), 'one invocation per item, not one batch');
        T::ok(str_contains($cmds[0], '/stub/plugin') && str_contains($cmds[0], ' update '),
            'uses the per-plugin primitive');
        T::ok(str_contains($cmds[0], 'a.plg') && str_contains($cmds[1], 'b.plg'),
            'each id is driven separately');
    }

    public static function testMixedOutcomeSplitsPerItem(): void {
        $cmds = [];
        $u = self::fake([['ok', 0], ['boom', 1]], $cmds);
        $r = $u->updatePlugins(['a.plg', 'b.plg']);
        T::ok(!$r['ok'], 'mixed outcome is not ok');
        T::eq(3, $r['exit'], 'aggregate contract code 3 on any failure');
        T::eq(['a.plg'], $r['updated'], 'only the item that exited 0 is updated');
        T::eq(['b.plg'], $r['failures'], 'only the item that exited non-zero failed');
        T::eq(['a.plg', 'b.plg'], $r['attempted'], 'attempted preserved for narration');
    }

    public static function testAllFailReportsNoUpdates(): void {
        $cmds = [];
        $u = self::fake([['boom', 1], ['boom', 1]], $cmds);
        $r = $u->updatePlugins(['a.plg', 'b.plg']);
        T::ok(!$r['ok'], 'all-fail loop is not ok');
        T::eq(3, $r['exit'], 'aggregate contract code 3');
        T::eq([], $r['updated'], 'nothing reported updated when every item failed');
        T::eq(['a.plg', 'b.plg'], $r['failures'], 'every attempted id reported failed');
    }

    public static function testEmptySetIsNoop(): void {
        $cmds = [];
        $u = self::fake([], $cmds);
        $r = $u->updatePlugins([]);
        T::ok($r['ok'], 'empty set ok');
        T::eq([], $r['updated'], 'no updates');
        T::eq([], $r['failures'], 'no failures');
        T::eq(0, count($cmds), 'no exec for an empty set');
    }

    public static function testInvalidIdsFilteredBeforeRun(): void {
        $cmds = [];
        $u = self::fake([['', 0]], $cmds);
        $r = $u->updatePlugins(['good.plg', 'bad name!']);
        T::eq(['good.plg'], $r['attempted'], 'shell-unsafe id filtered out');
        T::eq(['good.plg'], $r['updated'], 'only the valid id is updated');
        T::eq(1, count($cmds), 'one invocation for the one valid id');
    }

    public static function testUpdateContainersSplitsPartialFailure(): void {
        $u = new Updater([], function (string $cmd) {
            return str_contains($cmd, 'alpha') ? ['ok', 0] : ['boom', 1];
        }, function (string $line) {});
        $r = $u->updateContainers(['alpha', 'beta']);
        T::eq(['alpha'], $r['updated'], 'successful container split out');
        T::eq(['beta'], $r['failures'], 'failed container split out');
        T::ok(!$r['ok'], 'partial batch not ok');
    }

    public static function testMutableTagClassification(): void {
        /* channels carry no version text */
        T::ok(Version::mutableTag('latest') && Version::mutableTag('') && Version::mutableTag('Stable')
            && Version::mutableTag('nightly') && Version::mutableTag('stable-tensorrt')
            && Version::mutableTag('latest-desktop') && Version::mutableTag('master-omnibus')
            && Version::mutableTag('cuda') && Version::mutableTag('core'),
            'a channel word is mutable');
        /* version text means pinned, whatever the parser calls it */
        T::ok(!Version::mutableTag('v1.2.3') && !Version::mutableTag('2026.10.07')
            && !Version::mutableTag('1.40.1') && !Version::mutableTag('v1.0.0-rc1')
            && !Version::mutableTag('v1.0.0-dev') && !Version::mutableTag('2-lts')
            && !Version::mutableTag('8-alpine') && !Version::mutableTag('12.4-cuda'),
            'a version-shaped tag is pinned, whatever channel word it carries');
        /* a release line moves to each release in it, like a channel */
        T::ok(Version::mutableTag('17') && Version::mutableTag('v17') && Version::mutableTag('17.0')
            && Version::mutableTag('11.4'),
            'a bare major or major.minor tag is a rolling release line');
        T::ok(!Version::lineTag('17.0.2') && !Version::lineTag('8-alpine') && !Version::lineTag('pg16')
            && !Version::lineTag('latest') && !Version::lineTag(''),
            'a third field, a suffix, or a word names something other than a line');
        T::ok(!Version::mutableTag('pg16') && !Version::mutableTag('alpine')
            && !Version::mutableTag('management'),
            'a tag with neither version text nor a channel word is fixed');
        /* the parser misses four components and dated release names; the text
           still says version */
        T::ok(!Version::mutableTag('0.60.471.0') && !Version::mutableTag('RELEASE.2026-08-06T00-00-00Z')
            && !Version::mutableTag('stable.2026-01-01'),
            'dotted numbers and dates pin a tag the parser calls unknown');
        T::ok(!Version::mutableTag('latestest'), 'a word that only starts like a channel is not one');

    }
}
