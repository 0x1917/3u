<?php
/**
 * CheckNarrationTest — the check's detection summary (the one console line
 * that says what a refresh FOUND).
 *
 * Before this the console ended a check on the phase counts — "plugins checked
 * (9)", "containers checked (93)" — and never said what they added up to, so
 * the reader had to count the flagged rows by hand to learn whether the run
 * had found anything. `Check::detectedSummary()` is the pure sentence behind
 * the `…:3u: updates detected: …` line; the publish site is Check::run, which
 * prints it between the last phase and the DONE line.
 */
final class CheckNarrationTest {
    /** Nothing pending is stated plainly — a clean result is a result. */
    public static function testNothingDetectedSaysSo(): void {
        T::eq('no updates detected', Check::detectedSummary([]), 'an empty state detects nothing');
        T::eq('no updates detected',
            Check::detectedSummary(['plugins' => ['a.plg' => ['available' => false]],
                                    'containers' => ['c1' => ['available' => false]]]),
            'rows that carry no pending update are not counted');
    }

    /** One type pending is named on its own, with the right number word. */
    public static function testOneTypeIsNamedAlone(): void {
        T::eq('updates detected: 3 plugins',
            Check::detectedSummary(['plugins' => [
                'a.plg' => ['available' => true], 'b.plg' => ['available' => true],
                'c.plg' => ['available' => true],
            ]]), 'only plugins pending names only plugins');
        T::eq('updates detected: 1 container',
            Check::detectedSummary(['containers' => ['c1' => ['available' => true]]]),
            'a single container reads singular');
    }

    /** Both types pending read as one line, containers after plugins. */
    public static function testBothTypesReadTogether(): void {
        T::eq('updates detected: 2 plugins, 5 containers',
            Check::detectedSummary([
                'plugins' => ['a.plg' => ['available' => true], 'b.plg' => ['available' => true]],
                'containers' => ['c1' => ['available' => true], 'c2' => ['available' => true],
                                 'c3' => ['available' => true], 'c4' => ['available' => true],
                                 'c5' => ['available' => true]],
            ]), 'the line counts both sides');
    }

    /** The count is the `available` flag alone: a row in error, held back by
     *  policy, or carrying no flag at all is not a detected update. */
    public static function testOnlyTheAvailableFlagCounts(): void {
        T::eq('updates detected: 1 plugin',
            Check::detectedSummary(['plugins' => [
                'a.plg' => ['available' => true],
                'b.plg' => ['available' => false, 'error' => 'no-upstream'],
                'c.plg' => ['available' => null],
                'd.plg' => ['error' => 'no-upstream'],
                'e.plg' => 'not a row',
            ]]), 'an error row and a malformed row are never counted');
        T::eq('no updates detected', Check::detectedSummary(['plugins' => null, 'containers' => null]),
            'a missing section reads as empty, not as a failure');
    }

    /**
     * The run PUBLISHES the summary, between the last phase and the DONE line.
     * The pure sentence above is only half the claim: the console has to
     * actually receive it, and it has to arrive before the line that ends the
     * run (the frontend closes the dialog on `[3u] DONE`). A whole check is
     * driven against the injected executor and fetcher seams — no network, no
     * docker — and its stdout narration is read back.
     */
    public static function testTheRunPublishesTheSummaryBeforeDone(): void {
        $tmp = threeu_tmpdir('check-narration');
        $paths = [
            'stateDir'     => $tmp,
            'flashDir'     => $tmp . '/flash',
            'stateFile'    => $tmp . '/state.json',
            'cacheFile'    => $tmp . '/cache.json',
            'lockFile'     => $tmp . '/3u.lock',
            'settingsFile' => $tmp . '/flash/settings.json',
            'defaultsFile' => dirname(__DIR__) . '/source/default-settings.json',
            'tmpPlugins'   => $tmp . '/staged',
            'varLogPlugins'=> $tmp . '/installed',
            'updateStatus' => $tmp . '/update-status.json',
            'dockerJson'   => $tmp . '/docker.json',
            'templatesUser'=> $tmp . '/templates-user',
        ];
        /* every external command answers "ran, said nothing" — the inventory is
           the empty scratch tree, so the check has no rows to project. The one
           probe that reads its output is the docker guard, which counts pgrep
           hits (one hit or none means the service is down), so that one answers
           as a running docker would. */
        $executor = function (string $cmd): array {
            if (str_contains($cmd, 'pgrep')) { return ["1001\n1002", 0]; }
            return ['', 0];
        };
        $fetcher  = function (string $url) { return ['body' => '{}', 'code' => 200]; };

        $check = new Check($paths, $executor, $fetcher);
        ob_start();
        $code = $check->run(false);
        $out = (string)ob_get_clean();

        T::eq(0, $code, 'the check completes against the empty scratch tree');
        $msgs = T::logMsgs($out);
        T::ok(in_array('no updates detected', $msgs, true),
            'the run narrates what it found, in its own words');
        $found = array_search('no updates detected', $msgs, true);
        $done  = array_search('DONE check', $msgs, true);
        T::ok($found !== false && $done !== false && $found < $done,
            'the summary arrives before the DONE line that ends the run');
        T::ok(!str_contains($out, 'updates detected: 0'), 'a zero count never reads as a plural');
    }

    /**
     * A scheduled run with nothing to apply is not an update run: the last
     * real one (a failed manual update here) survives it in lastUpdate, and a
     * clean run ends the recorded failure so the next one is news again.
     */
    public static function testAnEmptyAutoPhaseKeepsTheLastUpdate(): void {
        $tmp = threeu_tmpdir('check-empty-auto');
        $paths = [
            'stateDir'     => $tmp,
            'flashDir'     => $tmp . '/flash',
            'stateFile'    => $tmp . '/state.json',
            'cacheFile'    => $tmp . '/cache.json',
            'lockFile'     => $tmp . '/3u.lock',
            'settingsFile' => $tmp . '/flash/settings.json',
            'defaultsFile' => dirname(__DIR__) . '/source/default-settings.json',
            'ledgerFile'   => $tmp . '/flash/announced.json',
            'tmpPlugins'   => $tmp . '/staged',
            'varLogPlugins'=> $tmp . '/installed',
            'updateStatus' => $tmp . '/update-status.json',
            'dockerJson'   => $tmp . '/docker.json',
            'templatesUser'=> $tmp . '/templates-user',
        ];
        $last = ['ts' => '2026-11-18T14:00:00+00:00', 'mode' => 'update', 'attempted' => ['plex'],
                 'updated' => [], 'skipped' => [],
                 'failures' => [['id' => 'plex', 'exit' => 1, 'reason' => 'pull failed']]];
        threeu_json_write($paths['stateFile'], ['lastUpdate' => $last]);
        threeu_json_write($tmp . '/notify-sig.json', ['failure' => 'old']);
        $executor = function (string $cmd): array {
            if (str_contains($cmd, 'pgrep')) { return ["1001\n1002", 0]; }
            return ['', 0];
        };
        $check = new Check($paths, $executor, fn (string $url) => ['body' => '{}', 'code' => 200]);
        ob_start();
        $code = $check->run(true);
        $out = (string)ob_get_clean();

        T::eq(0, $code, 'the scheduled run completes');
        T::eq($last, (threeu_json_read($paths['stateFile']) ?? [])['lastUpdate'] ?? null,
            'the failed manual update is still the last update on record');
        T::ok(!str_contains($out, 'RESULT '), 'no update result is narrated for a run that applied nothing');
        T::ok(in_array('DONE auto: no updates were applied', T::logMsgs($out), true),
            'the automatic phase still closes with its DONE line');
        T::ok(!array_key_exists('failure', threeu_json_read($tmp . '/notify-sig.json') ?? []),
            'a clean run clears the recorded failure');
        threeu_rrmdir($tmp);
    }

    /**
     * A scheduled run tells what the check found before what it applied: the
     * "Updates Available" notice names every update found, the one about to be
     * applied included, and the "Auto-update" notice follows it.
     */
    public static function testTheFoundNoticeComesBeforeTheAutoUpdateNotice(): void {
        $tmp = threeu_tmpdir('check-notice-order');
        @mkdir($tmp . '/flash', 0755, true);
        $log = $tmp . '/notices.log';
        $notify = $tmp . '/notify';
        // a stub notify script: one "<subject> | <message>" line per notice, in the order sent
        file_put_contents($notify, "#!/bin/sh\ns=; m=\nwhile [ \$# -gt 0 ]; do case \"\$1\" in -s) s=\$2;; -m) m=\$2;; esac; shift; done\n"
            . "printf '%s | %s\\n' \"\$s\" \"\$(echo \$m)\" >> " . escapeshellarg($log) . "\n");
        chmod($notify, 0755);
        $paths = ['stateDir' => $tmp, 'flashDir' => $tmp . '/flash', 'stateFile' => $tmp . '/state.json',
                  'cacheFile' => $tmp . '/cache.json', 'lockFile' => $tmp . '/3u.lock',
                  'ledgerFile' => $tmp . '/flash/announced.json', 'notifyScript' => $notify,
                  'tmpPlugins' => $tmp . '/staged', 'varLogPlugins' => $tmp . '/installed'];
        // two updates found; a 30-day minimum age holds the young one back from the automatic phase
        $settings = ['notify' => ['enabled' => true, 'bitmask' => 5],
                     'autoUpdate' => ['plugins' => true, 'containers' => false],
                     'releaseAge' => ['pluginMinDays' => 30, 'imageMinDays' => 0],
                     'plugins' => ['ignored' => []], 'containers' => ['ignored' => []]];
        $state = ['containers' => [], 'plugins' => [
            'settled.plg' => ['name' => 'settled', 'available' => true, 'installedVersion' => '1.0.0',
                              'upstreamVersion' => '1.1.0', 'releaseTs' => time() - 60 * 86400],
            'young.plg' => ['name' => 'young', 'available' => true, 'installedVersion' => '2.0.0',
                            'upstreamVersion' => '2.1.0', 'releaseTs' => time() - 86400]]];
        $check = new Check($paths, fn (string $cmd) => ['', 0]);
        ob_start();
        (new ReflectionMethod(Check::class, 'autoPhase'))->invoke($check, $state, $settings);
        ob_end_clean();
        $sent = file_exists($log) ? file($log, FILE_IGNORE_NEW_LINES) : [];
        T::eq(2, count($sent), 'two notices');
        T::ok(str_starts_with($sent[0] ?? '', '3U: Updates Available | '), 'what the check found comes first');
        T::ok(str_contains($sent[0] ?? '', 'settled') && str_contains($sent[0] ?? '', 'young'),
            'and it names every update found, the one about to be applied included');
        T::ok(str_starts_with($sent[1] ?? '', '3U: Auto-update | ') && str_contains($sent[1] ?? '', 'settled')
            && !str_contains($sent[1] ?? '', 'young'), 'then what was applied, and only that');
        threeu_rrmdir($tmp);
    }

    /** The changelog warm walks EVERY pending row, no row cap. */
    public static function testTheWarmCoversEveryPendingRow(): void {
        $dir = threeu_tmpdir('warm');
        @mkdir($dir, 0755, true);
        $calls = [];
        $fetcher = function (string $url) use (&$calls) {
            $calls[] = $url;
            return ['body' => json_encode([['tag_name' => 'v1.0.1', 'published_at' => '2026-11-01T00:00:00Z',
                'body' => '### Notes', 'html_url' => 'https://github.com/acme/app/releases/tag/v1.0.1']]),
                    'code' => 200];
        };
        $check = new Check(['cacheFile' => $dir . '/cache.json', 'stateDir' => $dir,
                            'stateFile' => $dir . '/state.json', 'settingsFile' => $dir . '/settings.json'],
            null, $fetcher);
        $rows = [];
        for ($i = 1; $i <= 20; $i++) {
            $rows['c' . $i] = ['available' => true,
                               'imageSourceRepo' => 'https://github.com/acme/app'];
        }
        $rows['quiet'] = ['available' => false, 'imageSourceRepo' => 'https://github.com/acme/app'];
        $rows['norepo'] = ['available' => true];

        $m = new ReflectionMethod('Check', 'warmChangelogCache');
        $m->setAccessible(true);
        $warmed = $m->invoke($check, ['containers' => $rows], ['github' => ['token' => '']]);

        T::eq(20, $warmed, 'every row with a pending update warms, past the old cap of 15');
        /* one repo serves 20 rows: the list request happens once, not per row */
        T::eq(1, count($calls), 'the same repo answers every row from one request');

        /* a FRESH cached list does not shield the refresh: a check fetches */
        $dir2 = threeu_tmpdir('warm2');
        @mkdir($dir2, 0755, true);
        $calls2 = [];
        $fetcher2 = function (string $url) use (&$calls2) {
            $calls2[] = $url;
            return ['body' => json_encode([['tag_name' => 'v1.0.2', 'published_at' => '2026-11-02T00:00:00Z',
                'body' => '### Newer', 'html_url' => 'https://github.com/acme/app/releases/tag/v1.0.2']]),
                    'code' => 200];
        };
        $check2 = new Check(['cacheFile' => $dir2 . '/cache.json', 'stateDir' => $dir2,
                             'stateFile' => $dir2 . '/state.json', 'settingsFile' => $dir2 . '/settings.json'],
            null, $fetcher2);
        /* a list written five minutes ago: inside the 24 h window, so a
           TTL-respecting warm would serve it */
        threeu_json_write($dir2 . '/cache.json', ['ghlist:acme/app' => [
            'fetchedAt' => gmdate('Y-m-d\\TH:i:s\\Z', time() - 300), 'ttlHours' => 24,
            'releases' => [
                ['tag' => 'v1.0.1', 'publishedAt' => '2026-11-01T00:00:00Z', 'body' => '### Old', 'url' => 'u'],
            ]]]);
        $warmed2 = $m->invoke($check2, ['containers' => ['c1' => ['available' => true,
            'imageSourceRepo' => 'https://github.com/acme/app']]], ['github' => ['token' => '']]);
        T::eq(1, $warmed2, 'the row warms');
        T::eq(1, count($calls2), 'and it refetches: a check ignores the cache window');
        $fresh = (threeu_json_read($dir2 . '/cache.json') ?? [])['ghlist:acme/app'] ?? [];
        T::eq('v1.0.2', (string)($fresh['releases'][0]['tag'] ?? ''),
            'and the cache now carries the new list');
    }
}
