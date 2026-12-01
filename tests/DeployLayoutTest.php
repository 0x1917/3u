<?php
/**
 * DeployLayoutTest — the install layout of the deploy payload.
 *
 * The page shells live in source/pages/ in the checkout but install at the plugin root: Unraid's webGUI discovers plugin
 * pages with the single-level glob("plugins/<name>/*.page")
 * (webGui/template.php -> build_pages()), so a copied pages/ directory would
 * never be found and the server would serve stale root page markup.
 * build/build.sh applies the mapping to the package (lifts staged pages/*.page
 * to the install root); these tests pin tools/deploy.sh to the same mapping:
 * the dry-run listing, the md5 verification paths, and the bytes that land on
 * the server — plus the copy contract around it (every other payload file
 * still lands byte for byte; nothing outside the plugin directory moves).
 */
final class DeployLayoutTest {

    private static function root(): string { return dirname(__DIR__); }

    /** @return array{0:int,1:string,2:string} exit, stdout, stderr */
    private static function run(array $argv, array $env = []): array {
        $base = getenv();
        if (!is_array($base)) $base = [];
        $full = array_merge($base, $env);
        $full['PATH'] = $base['PATH'] ?? '/usr/local/bin:/usr/bin:/bin';
        // Never read a developer's own .deploy.env; these cases need no config.
        $full['THREEU_DEPLOY_ENV_FILE'] = $full['THREEU_DEPLOY_ENV_FILE'] ?? '/dev/null';
        $pipelines = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $proc = proc_open($argv, $pipelines, $pipes, self::root(), $full);
        if (!is_resource($proc)) return [-1, '', 'proc_open failed'];
        fclose($pipes[0]);
        $out = (string)stream_get_contents($pipes[1]);
        $err = (string)stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        return [proc_close($proc), $out, $err];
    }

    /** Checkout-relative paths of the page shells (source/pages/*.page). */
    private static function pageShells(): array {
        $out = [];
        foreach (glob(self::root() . '/source/pages/*.page') ?: [] as $p) {
            $out[] = 'pages/' . basename($p);
        }
        sort($out);
        return $out;
    }

    /** @return string[] sorted checkout-relative payload paths under source/ */
    private static function payloadFiles(): array {
        $base = self::root() . '/source';
        $out = [];
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS)
        );
        foreach ($it as $f) {
            if (!$f->isFile()) continue;
            $rel = substr($f->getPathname(), strlen($base) + 1);
            /* the controller's fragments never ship: build/build.sh assembles
               them into javascript/threeu.js, and tools/deploy-lib.sh's
               deploy_stage() applies the same mapping to the copy and to the
               verification this test compares against */
            if (str_starts_with($rel, 'javascript/threeu/')) continue;
            $out[] = $rel;
        }
        $out[] = 'javascript/threeu.js';
        $out[] = '3u.png';
        sort($out);
        return $out;
    }

    /**
     * The install path of a checkout-relative payload path: the same mapping
     * build/build.sh applies (source/pages/<Name>.page -> <Name>.page at the
     * plugin root; everything else ships verbatim).
     */
    private static function installPath(string $rel): string {
        if (str_starts_with($rel, 'pages/') && str_ends_with($rel, '.page')) {
            return substr($rel, strlen('pages/'));
        }
        return $rel;
    }

    /** The file list a `tools/deploy.sh --dry-run` prints, in order. */
    private static function dryRunListing(string $out): array {
        $listed = [];
        $inside = false;
        foreach (explode("\n", $out) as $line) {
            if (str_contains($line, 'dry run (nothing is copied)')) { $inside = true; continue; }
            if (!$inside) continue;
            if (trim($line) === '') break;
            if (str_starts_with($line, '  ')) $listed[] = substr($line, 2);
        }
        return $listed;
    }

    public static function testDryRunListsThePageShellsAtThePluginRoot(): void {
        [$code, $out] = self::run(['bash', 'tools/deploy.sh', '--dry-run'],
            ['THREEU_DEPLOY_HOST' => 'root@192.0.2.10']);
        T::eq(0, $code, 'dry run exits 0: ' . $out);
        $listed = self::dryRunListing($out);
        foreach (self::pageShells() as $shell) {
            T::ok(in_array(basename($shell), $listed, true),
                "the dry run lists $shell at the plugin root as " . basename($shell));
        }
        foreach ($listed as $rel) {
            T::ok(!str_contains($rel, 'pages/'), "the dry run ships no pages/ path (got $rel)");
        }
        $expected = array_map([self::class, 'installPath'], self::payloadFiles());
        sort($expected);
        T::eq($expected, $listed, 'the dry run lists exactly the payload mapped to install paths');
    }

    public static function testMd5VerificationNamesTheMappedRemotePaths(): void {
        [$code, $out, $err] = self::run(
            ['bash', '-c', 'set -e; . tools/deploy-lib.sh; STAGE="$(mktemp -d)"; trap "rm -rf \"$STAGE\"" EXIT; deploy_stage "$STAGE"; deploy_payload_md5 "$STAGE"'],
            ['THREEU_DEPLOY_HOST' => 'root@192.0.2.10']
        );
        T::eq(0, $code, 'deploy_payload_md5 runs: ' . $out . $err);
        $sums = []; // remote path => md5
        foreach (explode("\n", trim($out)) as $line) {
            if ($line === '') continue;
            $parts = explode('  ', $line, 2); // md5sum -c format: hash, two spaces, path
            if (count($parts) !== 2) { T::ok(false, "an md5 line is 'hash  path': $line"); continue; }
            $sums[$parts[1]] = $parts[0];
        }
        foreach (self::pageShells() as $shell) {
            $base = basename($shell);
            T::ok(isset($sums[$base]),
                "the md5 line for $shell verifies at the mapped remote path $base");
            if (isset($sums[$base])) {
                T::eq(md5_file(self::root() . '/source/' . $shell), $sums[$base],
                    "the md5 for $shell hashes the source/pages/ bytes");
            }
            T::ok(!isset($sums[$shell]), "no md5 line names the undiscoverable remote path $shell");
        }
        $expected = array_map([self::class, 'installPath'], self::payloadFiles());
        sort($expected);
        $paths = array_keys($sums);
        sort($paths);
        T::eq($expected, $paths, 'verification covers every payload file at its install path');
    }

    public static function testTheCopyInstallsPageShellsAtTheRootAndNothingElse(): void {
        $dir = threeu_tmpdir('deploylayout-ssh');
        $path = $dir . '/ssh';
        // A fake `ssh` that runs its last argument (the remote command) locally.
        file_put_contents($path, "#!/bin/sh\n"
            . "for last in \"\$@\"; do :; done\nshift \$(($# - 1))\n"
            . "exec sh -c \"\$1\"\n");
        chmod($path, 0755);
        $base = threeu_tmpdir('deploylayout-remote');
        $remote = $base . '/usr/local/emhttp/plugins/3u';
        mkdir($remote, 0777, true);
        [$code, $out, $err] = self::run(['bash', 'tools/deploy.sh'],
            ['THREEU_DEPLOY_HOST' => 'root@192.0.2.10', 'THREEU_SSH_BIN' => $path,
             'THREEU_DEPLOY_DIR' => $remote]);
        T::eq(0, $code, 'the deploy exits 0: ' . $out . $err);

        foreach (self::pageShells() as $shell) {
            $baseName = basename($shell);
            $copy = $remote . '/' . $baseName;
            T::ok(is_file($copy), "$shell lands at the plugin root as $baseName");
            if (is_file($copy)) {
                T::eq(md5_file(self::root() . '/source/' . $shell), md5_file($copy),
                    "$baseName arrives byte for byte from source/$shell");
            }
        }
        T::ok(!is_dir($remote . '/pages'), 'no pages/ directory is created on the server');

        $diff = [];
        foreach (self::payloadFiles() as $rel) {
            $local = self::root() . '/source/' . $rel;
            $copy = $remote . '/' . self::installPath($rel);
            if (!is_file($copy)) { $diff[] = "missing $rel"; continue; }
            /* the controller ships assembled from its fragments, so its bytes
               are the concatenation, not a file under source/ */
            $want = $rel === 'javascript/threeu.js' ? md5(threeu_js())
                : md5_file($rel === '3u.png' ? self::root() . '/assets/icons/3u-icon-48.png' : $local);
            if ($want !== md5_file($copy)) $diff[] = "differs $rel";
        }
        T::eq([], $diff, 'every payload file reached the server byte for byte (copy contract unchanged)');
        threeu_rrmdir($dir);
        threeu_rrmdir($base);
    }
}
