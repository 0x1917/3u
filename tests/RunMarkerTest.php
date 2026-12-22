<?php
/**
 * The update run marker (helpers.php): the update runner writes its mode and
 * pid to state.json while it holds the lock, and its shutdown handler clears
 * them, so another tab or a reload sees the run.
 */
final class RunMarkerTest {
    public static function testRunMarkerIsWrittenAndClearedByItsOwner(): void {
        $dir = threeu_tmpdir('runmarker');
        $file = $dir . '/state.json';
        file_put_contents($file, json_encode(['plugins' => [], 'lastCheck' => '2026-12-22T00:00:00Z']));
        threeu_run_begin($file, 'update-all');
        $state = threeu_json_read($file);
        T::eq('update-all', $state['runningMode'] ?? null, 'begin marks the run mode');
        T::eq(getmypid(), $state['runningPid'] ?? null, 'begin marks the runner pid');
        T::eq('2026-12-22T00:00:00Z', $state['lastCheck'] ?? null, 'begin keeps the rest of the document');
        threeu_run_end($file);
        $state = threeu_json_read($file);
        T::eq(null, array_key_exists('runningMode', $state) ? $state['runningMode'] : 'missing',
            'end clears the mode');
        T::eq(null, array_key_exists('runningPid', $state) ? $state['runningPid'] : 'missing',
            'end clears the pid');
        T::eq('2026-12-22T00:00:00Z', $state['lastCheck'] ?? null, 'end keeps the rest of the document');
        threeu_rrmdir($dir);
    }

    public static function testEndLeavesAnotherProcessesMarker(): void {
        $dir = threeu_tmpdir('runmarker');
        $file = $dir . '/state.json';
        file_put_contents($file, json_encode(['runningMode' => 'update', 'runningPid' => getmypid() + 987654]));
        threeu_run_end($file);
        $state = threeu_json_read($file);
        T::eq('update', $state['runningMode'] ?? null, 'another pid\'s marker stands');
        threeu_rrmdir($dir);
    }

    public static function testLiveModeNeedsALiveRunnerPid(): void {
        T::eq(null, threeu_live_run_mode([]), 'no marker: no live mode');
        T::eq(null, threeu_live_run_mode(['runningMode' => '', 'runningPid' => 0]), 'empty mode: no live mode');
        if (!is_dir('/proc/self')) { T::ok(true, 'skipped: no /proc on this host'); return; }
        $dead = 999999;
        while (is_dir('/proc/' . $dead)) { $dead++; }
        T::eq(null, threeu_live_run_mode(['runningMode' => 'update', 'runningPid' => $dead]),
            'a marker whose pid is gone is stale');
        $proc = proc_open(['bash', '-c', 'exec -a /usr/local/emhttp/plugins/3u/scripts/3u sleep 30'], [], $pipes);
        $pid = (int)proc_get_status($proc)['pid'];
        usleep(100000);
        T::eq('update-all', threeu_live_run_mode(['runningMode' => 'update-all', 'runningPid' => $pid]),
            'a marker whose pid is a live runner reads its mode');
        T::eq(null, threeu_live_run_mode(['runningMode' => 'update', 'runningPid' => getmypid()]),
            'a recycled pid running another program is stale');
        proc_terminate($proc);
        proc_close($proc);
    }
}
