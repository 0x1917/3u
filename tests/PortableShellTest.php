<?php
/**
 * PortableShellTest — the build and deploy scripts run on Linux (CI, the
 * server) and on macOS (a developer's machine). sed's in-place flag differs
 * between the two: GNU takes `sed -i script`, while BSD sed reads the script
 * as a backup suffix and fails. The scripts edit files in place with
 * `perl -pi -e`, which behaves the same everywhere and writes no backup.
 *
 * macOS also ships bash 3.2 (no mapfile or readarray), sorts by locale unless
 * told otherwise, and has its tar pack ._* AppleDouble files and Apple
 * extended attributes unless COPYFILE_DISABLE=1 and --no-xattrs say not to.
 */
final class PortableShellTest {
    /** Non-comment lines of the build and deploy scripts matching $re, as file:line. */
    private static function offending(string $re, ?string $unless = null): array {
        $root = dirname(__DIR__);
        $files = array_merge(glob($root . '/build/*.sh') ?: [], glob($root . '/tools/*.sh') ?: []);
        T::ok(count($files) > 0, 'the build and deploy scripts are found');
        $bad = [];
        foreach ($files as $f) {
            foreach (file($f) ?: [] as $n => $line) {
                if (preg_match('/^\s*#/', $line)) continue;
                if (preg_match($re, $line) !== 1) continue;
                if ($unless !== null && preg_match($unless, $line) === 1) continue;
                $bad[] = basename($f) . ':' . ($n + 1);
            }
        }
        return $bad;
    }

    public static function testNoInPlaceSed(): void {
        T::eq([], self::offending('/\bsed\s+(-[a-zA-Z]*\s+)*-[a-zA-Z]*i/'),
            'no script edits in place with sed -i; use perl -pi -e');
    }

    public static function testNoBash4Builtins(): void {
        T::eq([], self::offending('/\b(mapfile|readarray)\b|\b(declare|local)\s+-A\b/'),
            'no script needs bash 4 (mapfile, readarray, associative arrays); macOS has bash 3.2');
    }

    public static function testSortIsByteOrder(): void {
        T::eq([], self::offending('/\|\s*sort\b/', '/LC_ALL=C sort\b/'),
            'every sort runs as LC_ALL=C sort, so macOS and Linux order paths the same');
    }

    public static function testTarPacksNoMacMetadata(): void {
        T::eq([], self::offending('/\btar\s+(-[a-zA-Z-]+\s+|--[a-z-]+(=\S+)?\s+)*-[a-zA-Z]*c/',
            '/COPYFILE_DISABLE=1 tar --no-xattrs\b/'),
            'every archive the scripts create is made with COPYFILE_DISABLE=1 tar --no-xattrs');
    }
}
