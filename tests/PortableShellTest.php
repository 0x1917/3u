<?php
/**
 * PortableShellTest — the build and deploy scripts run on Linux (CI, the
 * server) and on macOS (a developer's machine). sed's in-place flag differs
 * between the two: GNU takes `sed -i script`, while BSD sed reads the script
 * as a backup suffix and fails. The scripts edit files in place with
 * `perl -pi -e`, which behaves the same everywhere and writes no backup.
 */
final class PortableShellTest {
    public static function testNoInPlaceSed(): void {
        $root = dirname(__DIR__);
        $files = array_merge(glob($root . '/build/*.sh') ?: [], glob($root . '/tools/*.sh') ?: []);
        T::ok(count($files) > 0, 'the build and deploy scripts are found');
        $bad = [];
        foreach ($files as $f) {
            foreach (file($f) ?: [] as $n => $line) {
                if (preg_match('/^\s*#/', $line)) continue;
                if (preg_match('/\bsed\s+(-[a-zA-Z]*\s+)*-[a-zA-Z]*i/', $line) === 1) $bad[] = basename($f) . ':' . ($n + 1);
            }
        }
        T::eq([], $bad, 'no script edits in place with sed -i; use perl -pi -e');
    }
}
