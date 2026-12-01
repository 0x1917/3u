<?php
/**
 * DeployWorkflowTest — the developer deploy loop (docs/deployment.md).
 *
 * Every case runs the real workflow scripts (tools/deploy.sh, tools/install.sh,
 * build/build.sh) against a fake `ssh` on PATH, so the copy and the
 * verification are exercised end to end without contacting a server. The tests
 * also assert the guards: the deploy writes only to a /plugins/3u directory
 * and never updates another plugin or container.
 */
final class DeployWorkflowTest {

    private static function root(): string { return dirname(__DIR__); }

    /** @return array{0:int,1:string,2:string} exit, stdout, stderr */
    private static function run(array $argv, array $env = [], string $stdin = ''): array {
        $base = getenv();
        if (!is_array($base)) $base = [];
        $full = array_merge($base, $env);
        $full['PATH'] = $base['PATH'] ?? '/usr/local/bin:/usr/bin:/bin';
        // Never read a developer's own .deploy.env; a case opts in explicitly.
        $full['THREEU_DEPLOY_ENV_FILE'] = $full['THREEU_DEPLOY_ENV_FILE'] ?? '/dev/null';
        $pipelines = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $proc = proc_open($argv, $pipelines, $pipes, self::root(), $full);
        if (!is_resource($proc)) return [-1, '', 'proc_open failed'];
        fwrite($pipes[0], $stdin);
        fclose($pipes[0]);
        $out = (string)stream_get_contents($pipes[1]);
        $err = (string)stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        return [proc_close($proc), $out, $err];
    }

    private static function payloadDir(): string {
        return self::root() . '/source';
    }

    /** @return string[] sorted relative paths of the payload files */
    private static function payloadFiles(): array {
        $base = self::payloadDir();
        $out = [];
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS)
        );
        foreach ($it as $f) {
            if (!$f->isFile()) continue;
            $rel = substr($f->getPathname(), strlen($base) + 1);
            /* the controller's fragments never ship: build/build.sh assembles
               them into javascript/threeu.js, and deploy_stage() applies the
               same mapping for the copy and the verification */
            if (str_starts_with($rel, 'javascript/threeu/')) continue;
            $out[] = $rel;
        }
        $out[] = 'javascript/threeu.js';
        $out[] = '3u.png';
        sort($out);
        return $out;
    }

    /**
     * The install path of a checkout-relative payload path: the page shells
     * live in source/pages/ but install at the plugin root, the mapping
     * build/build.sh applies to the package (pinned end to end by
     * tests/DeployLayoutTest.php).
     */
    private static function installPath(string $rel): string {
        if (str_starts_with($rel, 'pages/') && str_ends_with($rel, '.page')) {
            return substr($rel, strlen('pages/'));
        }
        return $rel;
    }

    /** A fake `ssh` that runs its last argument locally. */
    private static function fakeSsh(string $dir, string $body): string {
        $path = $dir . '/ssh';
        file_put_contents($path, "#!/bin/sh\n" . $body . "\n");
        chmod($path, 0755);
        return $path;
    }

    private static function runLastArg(): string {
        return "for last in \"\$@\"; do :; done\nshift \$((\$# - 1))\n";
    }

    /** A fresh base directory; the plugin path under it ends in /plugins/3u. */
    private static function remoteBase(string $tag): string {
        return threeu_tmpdir($tag);
    }

    public static function testHelpSucceeds(): void {
        [$code, $out] = self::run(['bash', 'tools/deploy.sh', '--help']);
        T::eq(0, $code, '--help exits 0');
        T::ok(str_contains($out, 'make deploy'), '--help names the one-command path');
        T::ok(str_contains($out, 'THREEU_DEPLOY_HOST'), '--help names the target setting');
    }

    public static function testMissingTargetIsAConfigError(): void {
        [$code, $out, $err] = self::run(['bash', 'tools/deploy.sh', '--dry-run'],
            ['THREEU_DEPLOY_HOST' => '']);
        T::eq(2, $code, 'no target exits 2');
        T::ok(str_contains($out . $err, 'no deploy target'), 'the message names the problem');
        T::ok(str_contains($out . $err, 'THREEU_DEPLOY_HOST'), 'the message names the setting');
    }

    public static function testDryRunListsExactlyThePayloadFiles(): void {
        [$code, $out] = self::run(['bash', 'tools/deploy.sh', '--dry-run'],
            ['THREEU_DEPLOY_HOST' => 'root@192.0.2.10']);
        T::eq(0, $code, 'dry run exits 0');
        $listed = [];
        $inside = false;
        foreach (explode("\n", $out) as $line) {
            if (str_contains($line, 'dry run (nothing is copied)')) { $inside = true; continue; }
            if (!$inside) continue;
            if (trim($line) === '') break;
            if (str_starts_with($line, '  ')) $listed[] = substr($line, 2);
        }
        sort($listed);
        $expected = array_map([self::class, 'installPath'], self::payloadFiles());
        sort($expected);
        T::eq($expected, $listed, 'the dry run lists exactly the payload files at their install paths');
        T::eq(count(self::payloadFiles()), count($listed),
            'the payload holds every file in the checkout');
    }

    public static function testDryRunNeverConnects(): void {
        $dir = threeu_tmpdir('deploy-noconnect');
        $marker = $dir . '/called';
        $ssh = self::fakeSsh($dir, self::runLastArg() . "touch " . escapeshellarg($marker) . "\nexit 0");
        [$code, , $err] = self::run(['bash', 'tools/deploy.sh', '--dry-run'],
            ['THREEU_DEPLOY_HOST' => 'root@192.0.2.10', 'THREEU_SSH_BIN' => $ssh]);
        T::eq(0, $code, 'dry run exits 0');
        T::ok(!file_exists($marker), 'dry run never invokes ssh');
        T::eq('', $err, 'dry run writes nothing to stderr');
        threeu_rrmdir($dir);
    }

    public static function testRefusesAForeignRemoteDirectory(): void {
        [$code, $out, $err] = self::run(
            ['bash', 'tools/deploy.sh', '--dry-run', '--dir', '/usr/local/emhttp/plugins/other'],
            ['THREEU_DEPLOY_HOST' => 'root@192.0.2.10']
        );
        T::eq(2, $code, 'a foreign directory exits 2');
        T::ok(str_contains($out . $err, 'plugins/3u'), 'the message states the allowed directory');
    }

    public static function testFakeServerRoundTrip(): void {
        $dir = threeu_tmpdir('deploy-roundtrip');
        $ssh = self::fakeSsh($dir, self::runLastArg() . "exec sh -c \"\$1\"");
        $base = self::remoteBase('deploy-remote');
        $remote = $base . '/usr/local/emhttp/plugins/3u';
        mkdir($remote, 0777, true);
        [$code, $out, $err] = self::run(['bash', 'tools/deploy.sh'],
            ['THREEU_DEPLOY_HOST' => 'root@192.0.2.10', 'THREEU_SSH_BIN' => $ssh,
             'THREEU_DEPLOY_DIR' => $remote]);
        T::eq(0, $code, 'the deploy exits 0: ' . $out . $err);
        T::ok(str_contains($out, 'verify'), 'the deploy prints a verify step');
        T::ok(str_contains($out, count(self::payloadFiles()) . ' files match the checkout'),
            'the verify step reports the file count');
        $diff = [];
        foreach (self::payloadFiles() as $rel) {
            $local = self::payloadDir() . '/' . $rel;
            $copy = $remote . '/' . self::installPath($rel);
            if (!is_file($copy)) { $diff[] = "missing $rel"; continue; }
            /* the controller ships assembled from its fragments, so its bytes
               are the concatenation, not a file under source/ */
            $want = $rel === 'javascript/threeu.js' ? md5(threeu_js())
                : md5_file($rel === '3u.png' ? self::root() . '/assets/icons/3u-icon-48.png' : $local);
            if ($want !== md5_file($copy)) $diff[] = "differs $rel";
        }
        T::eq([], $diff, 'every payload file reached the server byte for byte at its install path');
        threeu_rrmdir($dir);
        threeu_rrmdir($base);
    }

    public static function testUnreachableHostIsReported(): void {
        $dir = threeu_tmpdir('deploy-unreachable');
        $ssh = self::fakeSsh($dir, self::runLastArg() . "exit 255");
        [$code, $out, $err] = self::run(['bash', 'tools/deploy.sh'],
            ['THREEU_DEPLOY_HOST' => 'root@192.0.2.10', 'THREEU_SSH_BIN' => $ssh,
             'THREEU_DEPLOY_DIR' => "$dir/usr/local/emhttp/plugins/3u"]);
        T::eq(3, $code, 'an unreachable host exits 3');
        T::ok(str_contains($out . $err, 'cannot reach'), 'the message says the host is unreachable');
        T::ok(str_contains($out . $err, 'ssh exit 255'), 'the message carries the real ssh exit code');
        threeu_rrmdir($dir);
    }

    public static function testCopyFailureIsReported(): void {
        $dir = threeu_tmpdir('deploy-copyfail');
        $ssh = self::fakeSsh($dir, self::runLastArg()
            . "case \"\$1\" in *'tar -C'*) exit 1 ;; esac\nexec sh -c \"\$1\"");
        $base = self::remoteBase('deploy-copyfail-remote');
        $remote = $base . '/usr/local/emhttp/plugins/3u';
        mkdir($remote, 0777, true);
        [$code, $out, $err] = self::run(['bash', 'tools/deploy.sh'],
            ['THREEU_DEPLOY_HOST' => 'root@192.0.2.10', 'THREEU_SSH_BIN' => $ssh,
             'THREEU_DEPLOY_DIR' => $remote]);
        T::eq(4, $code, 'a failed copy exits 4');
        T::ok(str_contains($out . $err, 'copy failed'), 'the message names the copy step');
        T::ok(str_contains($out . $err, 'exit 1'), 'the message carries the real exit code');
        T::ok(str_contains($out . $err, 'make deploy'), 'the message tells the developer what to do next');
        threeu_rrmdir($dir);
        threeu_rrmdir($base);
    }

    public static function testVerificationFailureIsReported(): void {
        $dir = threeu_tmpdir('deploy-verifyfail');
        $ssh = self::fakeSsh($dir, self::runLastArg()
            . "case \"\$1\" in *'tar -C'*)\n"
            . "  sh -c \"\$1\" || exit \$?\n"
            . "  echo corrupt >> \"\$THREEU_TEST_REMOTE/api.php\"\n"
            . "  exit 0 ;;\n"
            . "esac\nexec sh -c \"\$1\"");
        $base = self::remoteBase('deploy-verifyfail-remote');
        $remote = $base . '/usr/local/emhttp/plugins/3u';
        mkdir($remote, 0777, true);
        [$code, $out, $err] = self::run(['bash', 'tools/deploy.sh'],
            ['THREEU_DEPLOY_HOST' => 'root@192.0.2.10', 'THREEU_SSH_BIN' => $ssh,
             'THREEU_DEPLOY_DIR' => $remote, 'THREEU_TEST_REMOTE' => $remote]);
        T::eq(5, $code, 'a corrupted copy exits 5');
        T::ok(str_contains($out . $err, 'verification failed'), 'the message names the verify step');
        T::ok(str_contains($out . $err, 'api.php'), 'the message names the file that differs');
        threeu_rrmdir($dir);
        threeu_rrmdir($base);
    }

    public static function testSyncTouchesNoOtherPluginOrContainer(): void {
        foreach (['tools/deploy.sh', 'tools/deploy-lib.sh'] as $rel) {
            $text = (string)file_get_contents(self::root() . '/' . $rel);
            foreach (['docker', 'upgradepkg', 'installplg', 'plugin update', 'plugin check', 'plugin install'] as $forbidden) {
                T::ok(!str_contains($text, $forbidden),
                    "$rel never runs '$forbidden' on the server");
            }
        }
        $deploy = (string)file_get_contents(self::root() . '/tools/deploy.sh');
        T::ok(str_contains($deploy, 'mkdir -p $THREEU_DEPLOY_DIR'),
            'the sync path is the only remote write');
    }

    public static function testInstallScriptInstallsOnly3u(): void {
        $text = (string)file_get_contents(self::root() . '/tools/install.sh');
        T::ok(str_contains($text, 'plugin install $FLASH_DIR/3u.plg forced'),
            'the install script installs 3U only');
        // upgradepkg is deliberate: Unraid SKIPS a package whose version is
        // already installed, so the plg install alone leaves the RAM payload on
        // the previous build and every same-version deploy silently no-ops.
        T::ok(str_contains($text, 'upgradepkg --reinstall $FLASH_DIR/3u-$VERSION-x86_64-1.txz'),
            'the install script refreshes the payload itself (the plugin manager skips the same version)');
        T::ok(!preg_match('/rm -rf [^"$]|removepkg/', $text),
            'the install script deletes nothing on the server (its only rm -rf clears its own $TMP)');
        foreach (['docker', 'plugin update', 'plugin check', 'update_container'] as $forbidden) {
            T::ok(!str_contains($text, $forbidden), "tools/install.sh never runs '$forbidden'");
        }
    }

    public static function testTheTargetStaysLocal(): void {
        $gitignore = (string)file_get_contents(self::root() . '/.gitignore');
        T::ok(str_contains($gitignore, '.deploy.env'),
            '.deploy.env is git-ignored (the test-box address stays local)');
        $example = self::root() . '/.deploy.env.example';
        T::ok(is_file($example), '.deploy.env.example ships as the template');
        $text = (string)file_get_contents($example);
        // the scripts read .deploy.env only; a copied example can reach no real host
        if (preg_match_all('/\b(\d{1,3}\.\d{1,3}\.\d{1,3}\.\d{1,3})\b/', $text, $m)) {
            foreach ($m[1] as $ip) {
                T::ok(str_starts_with($ip, '192.0.2.'), "the example address $ip is in the documentation range");
            }
        }
    }

    public static function testEnvFileIsReadAndAnEnvironmentValueWins(): void {
        $dir = threeu_tmpdir('deploy-envfile');
        $env = $dir . '/deploy.env';
        file_put_contents($env, "# a local target\nTHREEU_DEPLOY_HOST=root@192.0.2.11\n");
        [, $out] = self::run(['bash', 'tools/deploy.sh', '--dry-run'],
            ['THREEU_DEPLOY_HOST' => '', 'THREEU_DEPLOY_ENV_FILE' => $env]);
        T::ok(str_contains($out, 'root@192.0.2.11'), 'the deploy reads the target from the env file');
        [, $out2] = self::run(['bash', 'tools/deploy.sh', '--dry-run'],
            ['THREEU_DEPLOY_HOST' => 'root@192.0.2.12', 'THREEU_DEPLOY_ENV_FILE' => $env]);
        T::ok(str_contains($out2, 'root@192.0.2.12'),
            'an environment variable wins over the env file');
        [, $out3] = self::run(['bash', 'tools/deploy.sh', '--dry-run', '--host', 'root@192.0.2.13'],
            ['THREEU_DEPLOY_HOST' => 'root@192.0.2.12', 'THREEU_DEPLOY_ENV_FILE' => $env]);
        T::ok(str_contains($out3, 'root@192.0.2.13'), 'a flag wins over the environment');
        threeu_rrmdir($dir);
    }

    public static function testInstallReadsTheTargetFromTheEnvFile(): void {
        $dir = threeu_tmpdir('install-envfile');
        $env = $dir . '/deploy.env';
        file_put_contents($env, "# a local target\nTHREEU_DEPLOY_HOST=root@192.0.2.11\n");
        $marker = $dir . '/called';
        $ssh = self::fakeSsh($dir, self::runLastArg() . "touch " . escapeshellarg($marker) . "\nexit 0");
        [$code, $out, $err] = self::run(['bash', 'tools/install.sh', '--dry-run'],
            ['THREEU_DEPLOY_HOST' => '', 'THREEU_DEPLOY_ENV_FILE' => $env,
             'THREEU_SSH_BIN' => $ssh]);
        T::eq(0, $code, 'install resolves the target from the env file: ' . $out . $err);
        T::ok(str_contains($out, 'root@192.0.2.11'), 'the install plan names the env-file target');
        T::ok(!file_exists($marker), 'the install dry run never invokes ssh');
        [, $out2] = self::run(['bash', 'tools/install.sh', '--dry-run'],
            ['THREEU_DEPLOY_HOST' => 'root@192.0.2.12', 'THREEU_DEPLOY_ENV_FILE' => $env]);
        T::ok(str_contains($out2, 'root@192.0.2.12'),
            'an environment variable wins over the env file for install');
        [, $out3] = self::run(['bash', 'tools/install.sh', '--dry-run', '--host', 'root@192.0.2.13'],
            ['THREEU_DEPLOY_HOST' => 'root@192.0.2.12', 'THREEU_DEPLOY_ENV_FILE' => $env]);
        T::ok(str_contains($out3, 'root@192.0.2.13'), 'a flag wins over the environment for install');
        threeu_rrmdir($dir);
    }

    public static function testBuildStampsThePackagedVersionConstant(): void {
        // The packaged plugin must report the version it was built as, or the
        // install verify gate fails while the plugin manager reports success.
        // Build with an override that differs from the constant in the
        // checkout, so the assertion can only pass when the build stamps
        // THREEU_VERSION into the packaged helpers.php.
        $helpersRel = 'include/helpers.php';
        $before = (string)file_get_contents(self::payloadDir() . '/' . $helpersRel);
        T::ok(preg_match("/define\\('THREEU_VERSION', '([^']*)'\\)/", $before, $hm) === 1,
            'helpers.php defines THREEU_VERSION');
        $plg = (string)file_get_contents(self::root() . '/3u.plg');
        preg_match_all('/###(\S+)/', $plg, $cm);
        $override = '';
        foreach ($cm[1] as $v) {
            $override = $v !== $hm[1] ? $v : $v . 'z';
            break;
        }
        T::ok($override !== '',
            '3u.plg CHANGES offers a version that differs from the constant ' . $hm[1]);
        if ($override === '') return;
        [$code, $out, $err] = self::run(['bash', 'build/build.sh'], ['THREEU_VERSION' => $override]);
        T::eq(0, $code, "a THREEU_VERSION=$override build exits 0: " . $out . $err);
        [$c2, $pkg] = self::run(['bash', '-c',
            'tar -xJOf dist/3u-' . $override . '-x86_64-1.txz'
            . ' ./usr/local/emhttp/plugins/3u/include/helpers.php']);
        T::eq(0, $c2, 'the packaged helpers.php extracts from the txz');
        T::ok(str_contains($pkg, "define('THREEU_VERSION', '$override')"),
            "the packaged constant reports the built version $override, not the checkout copy");
        T::ok($before === (string)file_get_contents(self::payloadDir() . '/' . $helpersRel),
            'the build never rewrites the checkout helpers.php');
    }

    public static function testBareBuildStampsThePlgEntityVersion(): void {
        $plg = (string)file_get_contents(self::root() . '/3u.plg');
        T::ok(preg_match('/^<!ENTITY version "([^"]*)">/m', $plg, $m) === 1,
            'the 3u.plg template declares a version entity');
        $entity = $m[1];
        [$code, $out, $err] = self::run(['bash', 'build/build.sh'], ['THREEU_VERSION' => '']);
        T::eq(0, $code, 'a bare build (no THREEU_VERSION) exits 0: ' . $out . $err);
        T::ok(str_contains($out, "build ok: dist/3u-$entity-x86_64-1.txz + dist/3u.plg (version $entity)"),
            "the bare build stamps the 3u.plg entity version $entity");
        T::ok(is_file(self::root() . "/dist/3u-$entity-x86_64-1.txz"),
            'the package is named after the entity version');
        $stamped = (string)file_get_contents(self::root() . '/dist/3u.plg');
        T::ok(str_contains($stamped, "<!ENTITY version \"$entity\">"),
            'dist/3u.plg carries the entity version');
    }

    /**
     * The version is CalVer of the BUILD day; a later build that day takes the
     * next letter. Unraid compares plugin versions as strings, so every next
     * version must also sort after the one before it by strcmp.
     */
    public static function testTheVersionCounterAdvancesAndKeepsThePackageName(): void {
        /* (version, pinned build day) => next version */
        $cases = [
            ['2026.11.04b', '2026.11.12', '2026.11.12'],     // a new day drops the old letter
            ['2026.11.12', '2026.11.12', '2026.11.12a'],     // same day, second build
            ['2026.11.12a', '2026.11.12', '2026.11.12b'],
            ['2026.11.12y', '2026.11.12', '2026.11.12z'],
        ];
        foreach ($cases as [$in, $today, $want]) {
            [$code, $out] = self::run(['bash', 'build/bump-version.sh', $in, $today]);
            T::eq(0, $code, "bump accepted '$in'");
            T::eq($want, trim($out), "'$in' built on $today becomes '$want'");
            T::ok(strcmp($want, $in) > 0, "'$want' sorts after '$in' as Unraid compares them");
        }
        [$code, , $err] = self::run(['bash', 'build/bump-version.sh', '2026.11.12z', '2026.11.12']);
        T::eq(2, $code, 'there is no build letter after z');
        T::ok(str_contains($err, '--version'), 'and it says how to pin one');
        foreach (['2026.11.01-v1', '2026.11.01ab', '2026.11.12.9', 'bad', ''] as $bad) {
            [$code, $out, $err] = self::run(['bash', 'build/bump-version.sh', $bad, '2026.11.12']);
            T::eq(2, $code, "bump rejects '$bad'");
            T::ok(str_contains($err . $out, 'YYYY.MM.DD'),
                "and says which shapes it accepts ('$bad')");
        }
        /* the build day is validated too, so a bad clock cannot mint a version */
        [$code, , $err] = self::run(['bash', 'build/bump-version.sh', '2026.11.12', '12.11.2026']);
        T::eq(2, $code, 'a malformed build date is refused');
        T::ok(str_contains($err, 'build date'), 'and says which value is wrong');
        // A hyphen would make upgradepkg read the package as '3u-2026.11.01'
        // version 'v1' and install a SECOND package beside the real one.
        [, $out2] = self::run(['bash', 'build/bump-version.sh', '2026.11.01-v1', '2026.11.12']);
        T::ok(!str_contains($out2, '2026.11.01-v1.'), 'the hyphen form never reaches a filename');
    }

    /** Releasing and deploying are separate: a deploy never edits the version. */
    public static function testDeployKeepsTheVersion(): void {
        $text = (string)file_get_contents(self::root() . '/tools/install.sh');
        T::ok(!str_contains($text, 'bump-version.sh'), 'deploy never computes a new version');
        T::ok(!preg_match('/perl -pi[^\n]*3u\.plg/', $text), 'and never writes 3u.plg');
        $plg = (string)file_get_contents(self::root() . '/3u.plg');
        preg_match('/^<!ENTITY version "([^"]*)">/m', $plg, $m);
        [$code, $out] = self::run(['bash', 'tools/install.sh', '--dry-run'],
            ['THREEU_DEPLOY_HOST' => 'root@192.0.2.10']);
        T::eq(0, $code, 'the dry run succeeds');
        T::ok(str_contains($out, 'version : ' . $m[1]), 'and previews the 3u.plg version unchanged');
    }

    /**
     * build/prepare-release.sh in a scratch repository: a tagged release, then
     * commits, then a prepared release and a same-day second one.
     */
    public static function testPrepareReleaseStampsTheVersionAndNotes(): void {
        $dir = sys_get_temp_dir() . '/3u-release-' . getmypid();
        @mkdir("$dir/build", 0777, true);
        @mkdir("$dir/source/include", 0777, true);
        foreach (['3u.plg', 'source/include/helpers.php', 'build/prepare-release.sh', 'build/bump-version.sh'] as $f) {
            copy(self::root() . "/$f", "$dir/$f");
        }
        $plg = (string)file_get_contents("$dir/3u.plg");
        preg_match('/^<!ENTITY version "([^"]*)">/m', $plg, $m);
        $cur = $m[1];
        $git = function (string ...$args) use ($dir): array {
            return self::run(array_merge(['git', '-C', $dir, '-c', 'user.name=t', '-c', 'user.email=t@example.com'], $args));
        };
        $script = ['bash', "$dir/build/prepare-release.sh"];
        $git('init', '-q');
        $git('add', '-A');
        $git('commit', '-qm', 'Base');
        $git('tag', $cur);

        [$code, , $err] = self::run($script);
        T::eq(2, $code, 'nothing committed since the release is refused');
        T::ok(str_contains($err, 'nothing is committed'), 'and says so');

        $git('commit', '-q', '--allow-empty', '-m', 'Fix A & B <fast>');
        $git('commit', '-q', '--allow-empty', '-m', 'Add C');
        [$code, $out] = self::run(array_merge($script, ['--dry-run']));
        T::eq(0, $code, 'the dry run succeeds');
        T::eq($plg, (string)file_get_contents("$dir/3u.plg"), 'and changes nothing');

        [$code, , $err] = self::run(array_merge($script, ['--version', '2000.01.01']));
        T::eq(2, $code, 'a pinned version that sorts before the current one is refused');

        [$code, $out, $err] = self::run(array_merge($script, ['--version', '2099.01.02']));
        T::eq(0, $code, 'a release is prepared: ' . $out . $err);
        $after = (string)file_get_contents("$dir/3u.plg");
        T::ok(str_contains($after, '<!ENTITY version "2099.01.02">'), 'the plg carries the new version');
        T::ok(str_contains((string)file_get_contents("$dir/source/include/helpers.php"),
            "define('THREEU_VERSION', '2099.01.02')"), 'and so does helpers.php');
        T::ok(str_contains($after, "<CHANGES>\n###2099.01.02\n- Add C\n- Fix A &amp; B &lt;fast&gt;\n###$cur"),
            'the CHANGES section lists the commits, XML-escaped, above the last release');
        $xml = @simplexml_load_string($after);
        T::ok($xml !== false && str_contains((string)$xml->CHANGES, '- Fix A & B <fast>'),
            'the plg still parses, and the notes read back unescaped');

        [$code, , $err] = self::run($script);
        T::eq(2, $code, 'an untagged version is already prepared, so a second run is refused');

        $git('commit', '-qam', 'Release 2099.01.02');
        $git('tag', '2099.01.02');
        $git('commit', '-q', '--allow-empty', '-m', 'Fix D');
        [$code] = self::run(array_merge($script, ['--version', '2099.01.02a']));
        T::eq(0, $code, 'a second release the same day is prepared');
        $after = (string)file_get_contents("$dir/3u.plg");
        T::ok(str_contains($after, "###2099.01.02\n- Fix D\n- Add C"), 'and joins that day\'s section');
        T::eq(1, substr_count($after, '###2099.01.02'), 'with one heading per day');
        self::run(['rm', '-rf', $dir]);
    }
}
