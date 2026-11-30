<?php
/**
 * The names of installed builds (ImageVersions): a build keeps the name it had after
 * its tags move on, and a build nothing names is not looked up on every check.
 */
final class ImageVersionsTest {
    public static function testTheStoreKeepsNamesAndForgetsNothingNamesSlowly(): void {
        $dir = threeu_tmpdir('names');
        $f = $dir . '/image-versions.json';
        $n = new ImageVersions($f);
        $now = 1_800_000_000;
        T::eq(['hit' => false, 'name' => null], $n->lookup('acme/app:latest', 'sha256:a', $now), 'an unknown build is asked about');
        $n->remember('acme/app:latest', 'sha256:a', null, 'registry', $now);
        T::eq(['hit' => true, 'name' => null], $n->lookup('acme/app:latest', 'sha256:a', $now + 3600),
            'a build nothing names is not asked about again soon');
        T::eq(false, $n->lookup('acme/app:latest', 'sha256:a', $now + ImageVersions::NONE_TTL)['hit'],
            'after a week it is asked about again: a publisher can still tag it');
        $n->remember('acme/app:latest', 'sha256:a', '6.3.0', 'registry', $now);
        T::eq('6.3.0', $n->lookup('docker.io/acme/app:6.3', 'sha256:a', $now + 10 * ImageVersions::NONE_TTL)['name'],
            'a name never expires, and any tag spelling of the repo finds it');
        $n->remember('acme/app:latest', 'sha256:a', null, 'registry', $now);
        T::eq('6.3.0', $n->lookup('acme/app:latest', 'sha256:a', $now)['name'], 'a miss never erases a name');
        $n->remember('acme/app:latest', 'sha256:a', '6.3.0-ls9', 'update', $now);
        $n->remember('acme/app:latest', 'sha256:a', '6.3', 'registry', $now);
        T::eq('6.3.0-ls9', $n->lookup('acme/app:latest', 'sha256:a', $now)['name'], 'the update that installed it outranks a lookup');
        T::eq(null, $n->lookup('acme/other:latest', 'sha256:a', $now)['name'] ?? null, 'the repo is part of the key');

        T::ok($n->save(), 'saved');
        $n->remember('acme/app:latest', 'sha256:b', '7.0.0', 'registry', $now);
        $n->keepOnly([['acme/app:latest', 'sha256:b']]);
        $n->save();
        $again = new ImageVersions($f);
        T::eq(null, $again->lookup('acme/app:latest', 'sha256:a', $now)['name'], 'a build no longer installed is pruned');
        T::eq('7.0.0', $again->lookup('acme/app:latest', 'sha256:b', $now)['name'], 'the installed one is kept on disk');

        $mtime = filemtime($f);
        clearstatcache();
        $again->save();
        T::eq($mtime, filemtime($f), 'no change, no write');
        $nowhere = new ImageVersions($dir . '/missing/image-versions.json');
        $nowhere->remember('acme/app:latest', 'sha256:a', '1.0.0', 'registry', $now);
        T::eq(false, $nowhere->save(), 'a directory that is not there is never created');
        T::ok(!is_dir($dir . '/missing'), 'and nothing was written');
        threeu_rrmdir($dir);
    }

    /**
     * The adminer shape: the publisher moved every tag to newer builds, so no
     * tag names the installed digest. The first check pays one lookup and
     * records that; the next check asks the registry nothing for it.
     */
    public static function testANamelessBuildCostsOneLookupNotOnePerCheck(): void {
        $dir = threeu_tmpdir('names-check');
        @mkdir($dir . '/flash', 0755, true);
        $dockerJson = $dir . '/docker.json';
        $statusJson = $dir . '/update-status.json';
        file_put_contents($dockerJson, json_encode(['app' => ['running' => true,
            'template' => '/boot/config/plugins/dockerMan/templates-user/my-app.xml']]));
        file_put_contents($statusJson, json_encode(['ghcr.io/acme/app:latest' =>
            ['local' => 'sha256:old', 'remote' => 'sha256:new', 'status' => 'false']]));
        $inspect = [['Name' => '/app', 'Config' => ['Image' => 'ghcr.io/acme/app:latest',
            'Labels' => ['net.unraid.docker.managed' => 'dockerman']], 'State' => ['Running' => true]]];
        $exec = function (string $cmd) use ($inspect) {
            if (str_starts_with($cmd, 'docker ps -aq')) return ['id1', 0];
            if (str_starts_with($cmd, 'docker inspect ')) return [json_encode($inspect), 0];
            if (str_starts_with($cmd, 'docker image inspect '))
                return [json_encode([['Config' => ['Labels' => []], 'Created' => '2026-10-01T00:00:00Z']]), 0];
            return ['', 0];
        };
        $calls = 0;
        $reg = function (string $url, array $headers, string $method) use (&$calls) {
            $calls++;
            $ok = fn ($body, $h = []) => ['body' => json_encode($body), 'code' => 200, 'headers' => $h];
            if (str_contains($url, 'ghcr.io/token')) return $ok(['token' => 't']);
            if (str_contains($url, '/tags/list')) return $ok(['tags' => ['1.0.0', 'latest']]);
            // the one release tag now points at the NEW build, never the installed one
            if ($method === 'HEAD') return $ok([], ['docker-content-digest' => 'sha256:new']);
            if (str_contains($url, '/blobs/')) return $ok(['created' => '2026-11-01T00:00:00Z', 'config' => ['Labels' => []]]);
            return $ok(['config' => ['digest' => 'sha256:cfg']]);
        };
        $paths = ['dockerJson' => $dockerJson, 'updateStatus' => $statusJson, 'stateDir' => $dir,
                  'cacheFile' => $dir . '/cache.json', 'flashDir' => $dir . '/flash'];
        $run = function () use ($paths, $exec, $reg) {
            $err = [];
            ob_start();
            $rows = (new Check($paths, $exec, fn () => false, null, $reg))->checkContainers($err, false, []);
            ob_end_clean();
            return $rows['app'];
        };

        $first = $run();
        T::eq('latest:old', $first['installedVersion'], 'no tag names the installed build: its digest stands in');
        T::eq('1.0.0', $first['upstreamVersion'], 'the offered build is named');
        T::ok($calls > 0, 'the first check asks the registry');
        $names = json_decode((string)file_get_contents($dir . '/image-versions.json'), true);
        $entry = $names['ghcr.io/acme/app@sha256:old'] ?? [];
        T::ok(array_key_exists('name', $entry) && $entry['name'] === null, 'and records that nothing names it');

        $calls = 0;
        $second = $run();
        T::eq($first['installedVersion'], $second['installedVersion'], 'the next check shows the same');
        T::eq(0, $calls, 'without a single registry request');
        threeu_rrmdir($dir);
    }

    /** The update records the name the check offered, but only for the digest it really pulled. */
    public static function testAnUpdateNamesTheBuildItInstalled(): void {
        $dir = threeu_tmpdir('names-update');
        @mkdir($dir . '/flash', 0755, true);
        $pulled = ['ghcr.io/acme/app@sha256:new'];
        $exec = function (string $cmd) use (&$pulled) {
            if (str_contains($cmd, '.RepoDigests')) return [json_encode($pulled), 0];
            return ['', 1];
        };
        $u = new Updater(['stateDir' => $dir, 'stateFile' => $dir . '/state.json'], $exec, fn () => null);
        $rows = ['app' => ['image' => 'ghcr.io/acme/app:latest', 'localDigest' => 'sha256:old',
                           'remoteDigest' => 'sha256:new', 'upstreamVersion' => '1.0.0',
                           'installedVersion' => '0.9.0', 'available' => true]];
        $out = $u->reconcileContainerRows($rows, ['app']);
        T::eq('1.0.0', $out['app']['installedVersion'], 'Current is the version just installed');
        $n = new ImageVersions($dir . '/image-versions.json');
        T::eq('1.0.0', $n->lookup('ghcr.io/acme/app:latest', 'sha256:new', time())['name'], 'and the build keeps that name');

        $pulled = ['ghcr.io/acme/app@sha256:newer'];   // re-pushed between the check and the pull
        $rows['app']['remoteDigest'] = 'sha256:new2';
        (new Updater(['stateDir' => $dir, 'stateFile' => $dir . '/state.json'], $exec, fn () => null))
            ->reconcileContainerRows($rows, ['app']);
        T::eq(false, (new ImageVersions($dir . '/image-versions.json'))->lookup('ghcr.io/acme/app:latest', 'sha256:newer', time())['hit'],
            'a pull that installed another build names nothing');
        threeu_rrmdir($dir);
    }

    /** No tag names the installed build, but its revision label is the commit of a release tag. */
    public static function testTheCommitLabelNamesTheInstalledBuild(): void {
        $dir = threeu_tmpdir('names-rev');
        @mkdir($dir . '/flash', 0755, true);
        file_put_contents($dir . '/docker.json', json_encode(['dns' => ['running' => true,
            'template' => '/boot/config/plugins/dockerMan/templates-user/my-dns.xml']]));
        file_put_contents($dir . '/update-status.json', json_encode(['quay.io/acme/dns:latest' =>
            ['local' => 'sha256:aa', 'remote' => 'sha256:aa', 'status' => 'true']]));
        $inspect = [['Name' => '/dns', 'Config' => ['Image' => 'quay.io/acme/dns:latest',
            'Labels' => ['net.unraid.docker.managed' => 'dockerman']], 'State' => ['Running' => true]]];
        $labels = ['org.opencontainers.image.source' => 'https://github.com/acme/dns-docker',
                   'org.opencontainers.image.revision' => 'bdffcaeb5b73d7f7ec98cbd6f35c18c3407ce3d8'];
        $exec = function (string $cmd) use ($inspect, &$labels) {
            if (str_starts_with($cmd, 'docker ps -aq')) return ['id1', 0];
            if (str_starts_with($cmd, 'docker inspect ')) return [json_encode($inspect), 0];
            if (str_starts_with($cmd, 'docker image inspect '))
                return [json_encode([['Config' => ['Labels' => $labels], 'Created' => '2026-10-21T00:00:00Z']]), 0];
            return ['', 0];
        };
        $ghCalls = 0;
        $gh = function (string $url) use (&$ghCalls) {
            $ghCalls++;
            return str_contains($url, '/repos/acme/dns-docker/tags')
                ? ['body' => json_encode([['name' => 'v1.26.2', 'commit' => ['sha' => 'bdffcaeb5b73d7f7ec98cbd6f35c18c3407ce3d8']]]), 'code' => 200]
                : ['body' => '[]', 'code' => 404];
        };
        $check = function (string $tmp) use ($exec, $gh) {
            @mkdir($tmp . '/flash', 0755, true);
            $err = [];
            ob_start();
            $rows = (new Check(['dockerJson' => $tmp . '/docker.json', 'updateStatus' => $tmp . '/update-status.json',
                'stateDir' => $tmp, 'cacheFile' => $tmp . '/cache.json', 'flashDir' => $tmp . '/flash'],
                $exec, $gh, null, fn () => false))->checkContainers($err, false, []);
            ob_end_clean();
            return $rows['dns']['installedVersion'];
        };
        T::eq('v1.26.2', $check($dir), 'the release tag on the build commit names Current');
        T::eq('revision', (json_decode((string)file_get_contents($dir . '/image-versions.json'), true)
            ['quay.io/acme/dns@sha256:aa']['how'] ?? null), 'and is remembered as such');

        // the same image with its own version label: the free local label wins, GitHub is not asked
        $two = threeu_tmpdir('names-rev2');
        copy($dir . '/docker.json', $two . '/docker.json');
        copy($dir . '/update-status.json', $two . '/update-status.json');
        $labels['org.opencontainers.image.version'] = '1.26.2';
        $ghCalls = 0;
        T::eq('1.26.2', $check($two), 'the image label names Current when it can');
        T::eq(0, $ghCalls, 'without a GitHub request');
        threeu_rrmdir($dir);
        threeu_rrmdir($two);
    }
}
