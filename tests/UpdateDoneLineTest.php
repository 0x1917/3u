<?php
/**
 * UpdateDoneLineTest — the human half of an update run's closing line.
 *
 *
 * The console used to end every update with the bare token `DONE update-all`,
 * which tells a reader neither what happened nor what to do next. The DONE line
 * now keeps that exact machine message — the frontend ends a run on the
 * `…:3u: DONE <mode>` line — and adds a sentence with the per-item counts and the
 * next action. This pins that sentence's shapes; the runner-level assertions
 * live in RunnerUpdateReportTest, which reads a real child process's output.
 */
final class UpdateDoneLineTest {
    /** A wholly successful run says so and asks for nothing. */
    public static function testAllUpdatedSaysNothingIsLeft(): void {
        T::eq('2 of 2 updated. Nothing else to do.',
            Updater::doneSummary(['a', 'b'], ['a', 'b'], [], []),
            'a clean run counts the updates and stops there');
    }

    /** A single failure names the count and the next action. */
    public static function testOneFailureNamesTheRetry(): void {
        T::eq('1 of 2 updated, 1 failed. See the failure reason above, then retry that item.',
            Updater::doneSummary(['a', 'b'], ['a'], [], ['b' => ['exit' => 1, 'reason' => 'x']]),
            'one failure is counted and told to be retried');
    }

    /** Several failures read as plural. */
    public static function testSeveralFailuresReadAsPlural(): void {
        T::eq('1 of 3 updated, 2 failed. See the failure reasons above, then retry those items.',
            Updater::doneSummary(['a', 'b', 'c'], ['a'], [],
                                 ['b' => [], 'c' => []]),
            'two failures are counted and told to be retried');
    }

    /** Nothing updated is stated as 0 of N, never hidden. */
    public static function testEverythingFailedSaysZeroUpdated(): void {
        T::eq('0 of 2 updated, 2 failed. See the failure reasons above, then retry those items.',
            Updater::doneSummary(['a', 'b'], [], [], ['a' => [], 'b' => []]),
            'a wholly failed run says nothing was updated');
    }

    /** An already-current skip is neither a success nor a failure. */
    public static function testAlreadyCurrentIsCountedAsSuch(): void {
        T::eq('0 of 1 updated, 1 already up to date. Nothing else to do.',
            Updater::doneSummary(['x'], [], ['x'], []),
            'a row the OS would only refuse reads as already up to date');
    }

    /** Updated and skipped together report both counts. */
    public static function testUpdatedAndSkippedAreBothCounted(): void {
        T::eq('1 of 2 updated, 1 already up to date. Nothing else to do.',
            Updater::doneSummary(['a', 'b'], ['a'], ['b'], []),
            'a mixed run reports the update and the skip');
    }

    /** An empty run says no update was applied — true for a check --auto that
     *  found nothing eligible too, where "nothing needed updating" would lie. */
    public static function testEmptyRunSaysNothingWasApplied(): void {
        T::eq('no updates were applied',
            Updater::doneSummary([], [], [], []),
            'a run with no items does not pretend to have a ratio');
    }
}
