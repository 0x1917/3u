<?php
/**
 * The run lock (helpers.php): the lock file names the process holding it.
 */
final class LockTest {
    /** The lock file carries the holder's pid, so a refused run can name it
     *  whether a check or an update holds the lock. */
    public static function testTheLockNamesItsHolder(): void {
        $dir = threeu_tmpdir('lockholder');
        $lock = threeu_lock($dir . '/3u.lock');
        T::ok($lock !== false, 'the lock is taken');
        T::eq(getmypid(), threeu_lock_holder($dir . '/3u.lock'), 'the lock file names the holder');
        T::eq(false, threeu_lock($dir . '/3u.lock'), 'a second taker is refused');
        flock($lock, LOCK_UN); fclose($lock);
        T::eq(0, threeu_lock_holder($dir . '/missing.lock'), 'no lock file reads as unknown');
        threeu_rrmdir($dir);
    }
}
