<?php
/** HistoryTest — the update history: what a run records, and how the file grows. */
final class HistoryTest {
    public static function testARunRecordsUpdatesAndFailuresOnly(): void {
        $before = [
            'plugin' => ['a.plg' => ['name' => 'a', 'installedVersion' => '2026.01.01', 'upstreamVersion' => '2026.02.01'],
                         'b.plg' => ['name' => 'b', 'installedVersion' => '1.0.0', 'upstreamVersion' => '2.0.0'],
                         'c.plg' => ['name' => 'c', 'installedVersion' => '3.0.0', 'upstreamVersion' => '3.0.0']],
        ];
        $after = ['plugin' => ['a.plg' => ['installedVersion' => '2026.02.01']]];
        $e = History::entriesFor('2026-11-30T10:00:00-05:00', 'auto', ['plugin' => ['a.plg', 'b.plg', 'c.plg']],
            $before, $after, ['a.plg'], ['b.plg' => ['exit' => 1, 'reason' => 'download failed']]);
        T::eq(2, count($e), 'one entry per updated or failed item; an item already current adds nothing');
        T::eq(['updated', '2026.01.01', '2026.02.01', 'auto'], [$e[0]['result'], $e[0]['from'], $e[0]['to'], $e[0]['trigger']],
            'an update records the version it came from and the one it reached');
        T::eq(['failed', '1.0.0', '2.0.0', 'download failed'], [$e[1]['result'], $e[1]['from'], $e[1]['to'], $e[1]['reason']],
            'a failure records the version it was going to, and why it failed');
        $m = History::entriesFor('t', 'update-all', ['container' => ['x']], ['container' => ['x' => ['name' => 'x']]], [], ['x'], []);
        T::eq('manual', $m[0]['trigger'], 'any run but the scheduled one is manual');
        T::eq(null, $m[0]['from'], 'an unknown version is null, never an empty string');
    }

    public static function testTheFileKeepsTheNewestEntriesFirst(): void {
        $dir = threeu_tmpdir('history');
        $h = new History($dir . '/history.json');
        T::eq([], $h->entries(), 'no file: no history');
        $h->append([['id' => 'old']]);
        $h->append([['id' => 'new1'], ['id' => 'new2']]);
        T::eq(['new1', 'new2', 'old'], array_column($h->entries(), 'id'), 'a run goes in front, in its own order');
        $many = array_map(fn ($i) => ['id' => "n$i"], range(1, History::MAX_ENTRIES + 10));
        $h->append($many);
        T::eq(History::MAX_ENTRIES, count($h->entries()), 'the list is capped');
        T::eq('n1', $h->entries()[0]['id'], 'and the oldest entries are the ones dropped');
        T::eq(false, (new History($dir . '/missing/history.json'))->append([['id' => 'x']]),
            'no directory is ever created for it');
        threeu_rrmdir($dir);
    }
}
