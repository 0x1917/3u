<?php
/** StatusProjectionTest — the docker.json `updated` inversion guard and the plugin projection. */
final class StatusProjectionTest {
    public static function testDigestProjection(): void {
        $status = threeu_json_read(__DIR__ . '/fixtures/update-status.sample.json');

        // local ≠ remote ⇒ available
        $r = Check::projectContainerUpdate($status['ghcr.io/hotio/prowlarr:latest']);
        T::eq(true, $r['available'], 'local≠remote ⇒ available=true');
        T::eq(null, $r['error'], 'no error on healthy entry');
        // local == remote ⇒ up to date
        $r = Check::projectContainerUpdate($status['influxdata/telegraf:1.20.2-alpine']);
        T::eq(false, $r['available'], 'local==remote ⇒ available=false');
        T::eq(null, $r['error'], 'up-to-date is not an error');
        // missing/empty local + status undef ⇒ 3U cannot fetch upstream
        // information about the image: an error state
        $r = Check::projectContainerUpdate($status['gitea/gitea:1.24.5']);
        T::eq(false, $r['available'], 'undef entry ⇒ available=false');
        T::eq('digest-missing', $r['error'], 'undef entry ⇒ error digest-missing');
        T::eq(null, $r['warning'], '...and no warning rides beside it');
        // entry entirely missing
        $r = Check::projectContainerUpdate(null);
        T::eq(false, $r['available'], 'missing entry ⇒ available=false');
        T::eq('no-plane-entry', $r['error'], 'missing entry ⇒ error no-plane-entry');
        T::eq(null, $r['warning'], '...and no warning rides beside it');
        // remote missing only
        $r = Check::projectContainerUpdate(['local' => 'sha256:aa', 'remote' => '', 'status' => 'false']);
        T::eq(false, $r['available'], 'empty remote ⇒ available=false');
        T::eq('digest-missing', $r['error'], 'empty remote ⇒ error digest-missing');
    }

    /** The documented trap: docker.json `updated:"true"`
     *  means UP-TO-DATE — the projection must NEVER invert it into available. */
    public static function testUpdatedFlagNeverConsulted(): void {
        $dockerJson = threeu_json_read(__DIR__ . '/fixtures/docker-state.sample.json');
        T::eq('false', $dockerJson['prowlarr']['updated'], 'prowlarr flagged stale by dockerman');
        T::eq('true', $dockerJson['telegraf']['updated'], 'telegraf updated:true == UP TO DATE');
        T::eq(null, $dockerJson['gitea-stack']['updated'], 'compose rows carry updated:null');

        // projection over the SAME image digests must ignore `updated` entirely:
        // swap the flag between two otherwise-identical entries and require the
        // same projection result.
        $entry = ['local' => 'sha256:aaa', 'remote' => 'sha256:bbb'];
        $a = Check::projectContainerUpdate($entry + ['status' => 'false']);
        $b = Check::projectContainerUpdate($entry + ['status' => 'true']);
        T::eq($a, $b, 'projection identical regardless of status flag — digests decide');
        T::eq(true, $a['available'], 'digest difference is the only availability signal');

        // and the real fixture rows: telegraf updated:"true" BUT equal digests
        // (up to date), prowlarr updated:"false" AND differing digests (update).
        $status = threeu_json_read(__DIR__ . '/fixtures/update-status.sample.json');
        T::eq(true, Check::projectContainerUpdate($status['ghcr.io/hotio/prowlarr:latest'])['available'],
            'prowlarr: digests differ ⇒ update');
        T::eq(false, Check::projectContainerUpdate($status['influxdata/telegraf:1.20.2-alpine'])['available'],
            'telegraf: digests equal ⇒ up-to-date (updated:"true" NOT inverted into available)');
    }

    public static function testPluginProjection(): void {
        // calver pair: newer by date → available
        $r = Check::projectPluginUpdate('2026.09.21', '2026.10.05', null, '7.3.2');
        T::eq(true, $r['available'], 'calver newer ⇒ available');
        T::eq('calver', $r['scheme'], 'scheme calver');
        T::eq(gmmktime(0, 0, 0, 10, 5, 2026), $r['releaseTs'], 'releaseTs from version date');
        // non-zero-padded month: strcmp would under-report
        $r = Check::projectPluginUpdate('2026.9.1', '2026.10.1', null, '7.3.2');
        T::eq(true, $r['available'], '2026.9.1 → 2026.10.1 detected (date compare)');
        // equal versions → not available
        T::eq(false, Check::projectPluginUpdate('2026.09.21', '2026.09.21', null, '7.3.2')['available'], 'equal ⇒ no update');
        // same day: a build counter or a letter suffix is a new release
        T::eq(true, Check::projectPluginUpdate('2026.09.21', '2026.09.21.1', null, '7.3.2')['available'],
            'a same-day build counter is an update');
        T::eq(true, Check::projectPluginUpdate('2026.09.21.9', '2026.09.21.10', null, '7.3.2')['available'],
            'the counter counts as a number: .10 follows .9');
        T::eq(false, Check::projectPluginUpdate('2026.09.21.2', '2026.09.21.1', null, '7.3.2')['available'],
            'a lower counter is not an update');
        T::eq(true, Check::projectPluginUpdate('2026.09.21', '2026.09.21a', null, '7.3.2')['available'],
            'a letter suffix is an update');
        // semver pair bump
        $r = Check::projectPluginUpdate('535.183.06', '545.29.06', null, '7.3.2');
        T::eq(true, $r['available'], 'semver newer ⇒ available');
        T::eq(null, $r['releaseTs'], 'semver has no date');
        // min gate: upstream demands newer OS than 7.3.2 → gated
        $r = Check::projectPluginUpdate('2026.09.21', '2026.10.05', '7.4.0', '7.3.2');
        T::eq(false, $r['minGatePass'], 'min 7.4.0 vs OS 7.3.2 fails gate');
        T::eq(false, $r['available'], 'gate fail ⇒ not available');
        // min gate pass
        $r = Check::projectPluginUpdate('2026.09.21', '2026.10.05', '7.0.0', '7.3.2');
        T::eq(true, $r['minGatePass'], 'min 7.0.0 vs OS 7.3.2 passes');
        T::eq(true, $r['available'], 'available with gate pass');
        // missing versions → safe defaults
        $r = Check::projectPluginUpdate(null, null, null, null);
        T::eq(false, $r['available'], 'no versions ⇒ no update');
        T::eq(true, $r['minGatePass'], 'no min ⇒ gate pass');
    }

    /**
     * Manager-aware taxonomy: the OS digest plane refreshes
     * update state for dockerman-managed containers only. `error` means the
     * check failed; `warning` means 3U cannot verify the row and names why —
     * no digest plane coverage for compose/unmanaged, or a plane answer with
     * no usable digest (a locally built image).
     */
    public static function testManagerAwareWarningTaxonomy(): void {
        $r = Check::projectContainerUpdate(null, 'dockerman');
        T::eq('no-plane-entry', $r['error'],
            'a dockerman row with no entry is an error: upstream cannot be fetched');
        T::eq('no-plane-entry', Check::projectContainerUpdate(null)['error'],
            'default manager is dockerman — the old single-argument contract holds');

        foreach (['composeman', 'none'] as $m) {
            $r = Check::projectContainerUpdate(null, $m);
            T::eq(null, $r['error'], "$m row with no entry is NOT an error");
            T::eq('digest-plane-uncovered', $r['warning'], "$m row warns the plane does not cover it");
            T::eq(false, $r['available'], "$m uncovered row is not available");
        }

        // a present-but-unusable entry is a warning whatever the manager
        $undef = ['local' => '', 'remote' => 'sha256:aa', 'status' => 'undef'];
        foreach (['dockerman', 'composeman', 'none'] as $m) {
            $r = Check::projectContainerUpdate($undef, $m);
            T::eq('digest-missing', $r['error'], "an unusable entry is an error ($m)");
        }
    }

    /**
     * Age guarantee: a detected update always has a display age — the
     * release age when the upstream date is known, else how long 3U has seen
     * the update. No update ⇒ no age (the em dash renders).
     */
    public static function testDisplayAgeAlwaysPresentForDetectedUpdate(): void {
        $now = 1750000000;
        T::eq(12, Check::displayAgeDays(12, true, $now - 400000, $now),
            'release age wins when the policy computed one');
        T::eq(4, Check::displayAgeDays(null, true, $now - 4 * 86400 - 10, $now),
            'digest update falls back to days since first seen');
        T::eq(0, Check::displayAgeDays(null, true, $now - 100, $now),
            'update detected today ⇒ 0, never empty');
        T::eq(null, Check::displayAgeDays(null, false, $now - 400000, $now),
            'no update ⇒ no age');
        T::eq(null, Check::displayAgeDays(null, true, null, $now),
            'no first-seen stamp ⇒ no age');
    }

    /**
     * Under one day the day count floors to 0, so the UI shows
     * the hours instead. displayAgeHours() reports the same span in hours,
     * from the same date the day count uses (the upstream release when it is
     * known, else how long 3U has seen the update).
     */
    public static function testDisplayAgeHoursForASubDayAge(): void {
        $now = 1750000000;
        T::eq(5, Check::displayAgeHours(0, true, $now - 5 * 3600 - 30, null, $now),
            'release date: five hours, floored from the timestamp the day count uses');
        T::eq(4, Check::displayAgeHours(null, true, null, $now - 4 * 3600 - 10, $now),
            'first-seen fallback: hours since 3U first saw the update');
        T::eq(0, Check::displayAgeHours(null, true, null, $now - 100, $now),
            'under an hour is 0 hours (the UI renders "<1h", never "0h")');
        T::eq(null, Check::displayAgeHours(null, false, null, $now - 400000, $now),
            'no update ⇒ no age in hours either');
        T::eq(null, Check::displayAgeHours(0, true, null, null, $now),
            'a policy age with no date behind it has no hours to report');

        /* the one place both the policy input and the projection read the date */
        T::eq(123, Check::releaseTsOf(['releaseTs' => 123]), 'a row\'s own release date is used');
        T::eq(null, Check::releaseTsOf([]), 'no date anywhere is null');
    }

    /**
     * End-to-end taxonomy + age over the containers phase, with the docker CLI
     * injected: the documented live row shapes covering the
     * library/ key recovery, the ghost drop, the uncovered note, and the
     * first-seen carry across snapshots.
     */
    public static function testCheckContainersPipelineTaxonomyAndFirstSeen(): void {
        $dir = threeu_tmpdir('invpipe');
        $dockerJson = $dir . '/docker.json';
        $statusJson = $dir . '/update-status.json';
        // base rows: two dockerman (template), two compose, one ghost
        $base = [];
        foreach (['prowlarr', 'adminer', 'gitea-stack', 'compose-extra', 'ghost-removed-1'] as $n) {
            $template = in_array($n, ['prowlarr', 'adminer'], true)
                ? '/boot/config/plugins/dockerMan/templates-user/my-' . $n . '.xml' : null;
            $base[$n] = ['running' => true, 'url' => '', 'icon' => '', 'Support' => '',
                         'Project' => '', 'template' => $template, 'updated' => null];
        }
        file_put_contents($dockerJson, json_encode($base));
        // digest plane: prowlarr differs (update), adminer up to date under the
        // library/ key, gitea-stack answered with status undef
        file_put_contents($statusJson, json_encode([
            'ghcr.io/hotio/prowlarr:latest' => ['local' => 'sha256:aa', 'remote' => 'sha256:bb', 'status' => 'false'],
            'library/adminer:latest'          => ['local' => 'sha256:cc', 'remote' => 'sha256:cc', 'status' => 'true'],
            'gitea/gitea:1.24.5'              => ['local' => '', 'remote' => 'sha256:dd', 'status' => 'undef'],
        ]));
        $compose = ['com.docker.compose.project' => 'gitea'];
        $inspect = [
            ['Name' => '/prowlarr', 'Config' => ['Image' => 'ghcr.io/hotio/prowlarr:latest',
                'Labels' => ['net.unraid.docker.managed' => 'dockerman']], 'State' => ['Running' => true]],
            ['Name' => '/adminer', 'Config' => ['Image' => 'adminer',
                'Labels' => ['net.unraid.docker.managed' => 'dockerman']], 'State' => ['Running' => true]],
            ['Name' => '/gitea-stack', 'Config' => ['Image' => 'gitea/gitea:1.24.5',
                'Labels' => $compose], 'State' => ['Running' => true]],
            ['Name' => '/compose-extra', 'Config' => ['Image' => 'valkey/valkey:8',
                'Labels' => $compose], 'State' => ['Running' => true]],
        ];
        $exec = function (string $cmd) use ($inspect) {
            if (str_starts_with($cmd, 'docker ps -aq')) return ["id1\nid2\nid3\nid4", 0];
            if (str_starts_with($cmd, 'docker inspect ')) return [json_encode($inspect), 0];
            if (str_starts_with($cmd, 'docker image inspect '))
                return [json_encode([['Config' => ['Labels' => []], 'Created' => '2026-01-02T03:04:05Z']]), 0];
            return ['', 0];
        };
        $check = new Check(['dockerJson' => $dockerJson, 'updateStatus' => $statusJson],
            $exec, function () { return false; }, null, function () { return false; });

        $err = [];
        $rows = $check->checkContainers($err, false, []);

        T::eq(false, isset($rows['ghost-removed-1']), 'ghost row dropped in the pipeline');
        T::eq(4, count($rows), 'only live containers remain');
        T::eq('library/adminer:latest', $rows['adminer']['image'], 'single-component image keyed library/');
        T::eq(false, $rows['adminer']['available'], 'adminer: library/ key finds the up-to-date entry');
        T::eq(null, $rows['adminer']['error'], 'adminer recovered — not digest-unknown');
        T::ok($rows['prowlarr']['available'], 'prowlarr digest difference ⇒ update');
        T::ok(!empty($rows['prowlarr']['firstSeenTs']), 'detected update carries a first-seen stamp');
        T::eq(null, $rows['compose-extra']['error'], 'compose row with no entry is not an error');
        T::eq('digest-plane-uncovered', $rows['compose-extra']['warning'], 'compose row warns the uncovered plane');
        T::eq('composeman', $rows['compose-extra']['manager'], 'compose manager detected');
        T::eq('digest-missing', $rows['gitea-stack']['error'],
            'an answered-but-unusable entry is an error: upstream cannot be fetched');
        T::eq(null, $rows['gitea-stack']['warning'], '...and no warning rides beside it');

        // second snapshot: the first-seen stamp is carried, not reset
        $prevTs = $rows['prowlarr']['firstSeenTs'] - 5 * 86400;
        $err2 = [];
        $rows2 = $check->checkContainers($err2, false, ['prowlarr' => ['firstSeenTs' => $prevTs]]);
        T::eq($prevTs, $rows2['prowlarr']['firstSeenTs'], 'first-seen carried across snapshots');
        T::eq(5, Check::displayAgeDays(null, true, $rows2['prowlarr']['firstSeenTs'], $prevTs + 5 * 86400),
            'age fallback reads 5 days from the carried stamp');
        threeu_rrmdir($dir);
    }

    /** A compose row computes its own digest pair (the OS plane skips it), so
     *  `available` is the same digest comparison a template row gets. */
    public static function testComposeRowComputesItsOwnDigestPair(): void {
        $dir = threeu_tmpdir('composeown');
        $dockerJson = $dir . '/docker.json';
        $statusJson = $dir . '/update-status.json';
        file_put_contents($statusJson, json_encode([])); // no OS-plane entries at all
        $compose = ['com.docker.compose.project' => 'acme'];
        $inspect = [
            ['Name' => '/app', 'Config' => ['Image' => 'ghcr.io/acme/app:latest', 'Labels' => $compose],
             'State' => ['Running' => true]],
        ];
        $exec = function (string $cmd) use ($inspect) {
            if (str_starts_with($cmd, 'docker ps -aq')) return ["id1", 0];
            if (str_starts_with($cmd, 'docker inspect ')) return [json_encode($inspect), 0];
            if (str_starts_with($cmd, 'docker image inspect '))
                return [json_encode([[
                    'Id' => 'sha256:cfg', 'Created' => '2026-01-02T03:04:05Z',
                    'RepoDigests' => ['ghcr.io/acme/app@sha256:local1'],
                    'Config' => ['Labels' => []],
                ]]), 0];
            return ['', 0];
        };
        $regFetch = function (string $url, array $headers, string $method) {
            if (str_contains($url, 'ghcr.io/token'))
                return ['body' => json_encode(['token' => 't']), 'code' => 200, 'headers' => []];
            if ($method === 'HEAD' && str_contains($url, '/manifests/latest'))
                return ['body' => '', 'code' => 200, 'headers' => ['docker-content-digest' => 'sha256:remote1']];
            return ['body' => '', 'code' => 404, 'headers' => []];
        };
        $check = new Check(['dockerJson' => $dockerJson, 'updateStatus' => $statusJson],
            $exec, function () { return false; }, null, $regFetch);
        $err = [];
        $rows = $check->checkContainers($err, false, []);
        T::ok(isset($rows['app']), 'the compose row survives the check');
        T::eq(true, $rows['app']['available'], 'differing digests ⇒ update, computed by 3U not the OS plane');
        T::eq(null, $rows['app']['warning'], 'a covered compose row drops the plane warning');
        T::eq('sha256:local1', $rows['app']['localDigest'], 'the local digest is the image RepoDigests');
        T::eq('sha256:remote1', $rows['app']['remoteDigest'], 'the remote digest is the manifest HEAD');
        threeu_rrmdir($dir);
    }

    /**
     * End-to-end: the baikal row shape over the real containers phase, with
     * the docker CLI and both fetch seams injected — the live finding (image
     * label 0.12.1, image rebuilt under the same tag, digests differ). The
     * upstream version now comes from the registry config of the row's own
     * tag, and GitHub is never asked for a version.
     */
    public static function testPinnedRowReportsUpstreamEvenWhenNotNewer(): void {
        $dir = threeu_tmpdir('upstreampin');
        $dockerJson = $dir . '/docker.json';
        $statusJson = $dir . '/update-status.json';
        file_put_contents($dockerJson, json_encode([
            'baikal' => ['running' => true, 'url' => '', 'icon' => '', 'Support' => '',
                         'Project' => '', 'template' => '/boot/config/plugins/dockerMan/templates-user/my-baikal.xml',
                         'updated' => null],
        ]));
        // digest drift: the OS plane says a newer image exists for the tag
        file_put_contents($statusJson, json_encode([
            'ghcr.io/aalmenar/baikal:latest' => ['local' => 'sha256:e8cd', 'remote' => 'sha256:929f', 'status' => 'false'],
        ]));
        $labels = [
            'net.unraid.docker.managed' => 'dockerman',
            'org.opencontainers.image.source' => 'https://github.com/aalmenar/baikal-docker',
            'org.opencontainers.image.version' => '0.12.1',
        ];
        $inspect = [['Name' => '/baikal', 'Config' => ['Image' => 'ghcr.io/aalmenar/baikal:latest', 'Labels' => $labels],
                     'State' => ['Running' => true]]];
        $exec = function (string $cmd) use ($inspect, $labels) {
            if (str_starts_with($cmd, 'docker ps -aq')) return ['id1', 0];
            if (str_starts_with($cmd, 'docker inspect ')) return [json_encode($inspect), 0];
            if (str_starts_with($cmd, 'docker image inspect '))
                return [json_encode([['Config' => ['Labels' => $labels], 'Created' => '2026-10-04T14:07:31Z']]), 0];
            return ['', 0];
        };
        $ghUrls = [];
        $fetcher = function (string $url) use (&$ghUrls) {
            $ghUrls[] = $url;
            return false;
        };
        /* the registry answers for the row's remote digest: label + build date */
        $regFetch = function (string $url, array $headers, string $method) {
            if (str_contains($url, 'ghcr.io/token'))
                return ['body' => json_encode(['token' => 't']), 'code' => 200, 'headers' => []];
            if (str_contains($url, '/v2/aalmenar/baikal/manifests/sha256:929f'))
                return ['body' => json_encode(['config' => ['digest' => 'sha256:cfg']]), 'code' => 200, 'headers' => []];
            if (str_contains($url, '/v2/aalmenar/baikal/blobs/sha256:cfg'))
                return ['body' => json_encode(['created' => '2026-08-31T11:43:24Z',
                    'config' => ['Labels' => ['org.opencontainers.image.version' => '0.12.1']]]),
                        'code' => 200, 'headers' => []];
            return false;
        };
        $check = new Check(['dockerJson' => $dockerJson, 'updateStatus' => $statusJson,
                            'stateDir' => $dir, 'cacheFile' => $dir . '/cache.json'],
                           $exec, $fetcher, null, $regFetch);

        $err = [];
        $rows = $check->checkContainers($err, false, []);
        $row = $rows['baikal'];

        T::eq('digest', $row['scheme'], 'a mutable tag is not pinned, whatever the image label says');
        T::eq('0.12.1', $row['installedVersion'], 'installed version from the image label');
        T::eq('0.12.1', $row['upstreamVersion'], 'the Upstream column reports the registry image\'s version');
        T::eq(true, $row['available'], 'digest drift still marks the update available');
        T::eq(strtotime('2026-08-31T11:43:24Z'), $row['releaseTs'],
            'the row dates from the remote image\'s build date');
        T::eq(null, $row['error'], 'a resolved registry answer is not an error');
        T::eq([], array_filter($ghUrls, fn ($u) => str_contains($u, '/releases/')),
            'the version path never asks GitHub for a release');
        T::eq([], $err, 'no run-level error from the containers phase');
        threeu_rrmdir($dir);
    }

    /**
     * An offered update whose registry gives no build date (quay.io is not a
     * served registry) is never dated by the INSTALLED image: that date is
     * months old, and the release-age hold would wave a brand-new release
     * through. The update ages from when 3U first saw it; a row with no update
     * keeps the installed image's date for its age column.
     */
    public static function testAnUndatedUpdateIsNotAgedByTheInstalledImage(): void {
        $dir = threeu_tmpdir('undatedupdate');
        $dockerJson = $dir . '/docker.json';
        $statusJson = $dir . '/update-status.json';
        $tpl = '/boot/config/plugins/dockerMan/templates-user/my-%s.xml';
        file_put_contents($dockerJson, json_encode([
            'fresh' => ['running' => true, 'template' => sprintf($tpl, 'fresh')],
            'current' => ['running' => true, 'template' => sprintf($tpl, 'current')],
        ]));
        file_put_contents($statusJson, json_encode([
            'quay.io/acme/fresh:latest' => ['local' => 'sha256:aa', 'remote' => 'sha256:bb', 'status' => 'false'],
            'quay.io/acme/current:latest' => ['local' => 'sha256:cc', 'remote' => 'sha256:cc', 'status' => 'true'],
        ]));
        $labels = ['net.unraid.docker.managed' => 'dockerman'];
        $inspect = [
            ['Name' => '/fresh', 'Config' => ['Image' => 'quay.io/acme/fresh:latest', 'Labels' => $labels], 'State' => ['Running' => true]],
            ['Name' => '/current', 'Config' => ['Image' => 'quay.io/acme/current:latest', 'Labels' => $labels], 'State' => ['Running' => true]],
        ];
        $installed = gmdate('Y-m-d\TH:i:s\Z', strtotime('-90 days'));
        $exec = function (string $cmd) use ($inspect, $installed) {
            if (str_starts_with($cmd, 'docker ps -aq')) return ["id1\nid2", 0];
            if (str_starts_with($cmd, 'docker inspect ')) return [json_encode($inspect), 0];
            if (str_starts_with($cmd, 'docker image inspect '))
                return [json_encode([['Config' => ['Labels' => []], 'Created' => $installed]]), 0];
            return ['', 0];
        };
        $check = new Check(['dockerJson' => $dockerJson, 'updateStatus' => $statusJson,
                            'stateDir' => $dir, 'cacheFile' => $dir . '/cache.json'],
                           $exec, fn () => false, null, fn () => false);
        $err = [];
        $rows = $check->checkContainers($err, false, []);

        T::eq(true, $rows['fresh']['available'], 'digest drift offers the update');
        T::eq(null, $rows['fresh']['releaseTs'], 'the offered update has no release date');
        T::ok(time() - (int)$rows['fresh']['firstSeenTs'] < 60, 'it ages from when 3U first saw it');
        $settings = ['containers' => ['ignored' => []], 'releaseAge' => ['imageMinDays' => 7],
                     'autoUpdate' => ['containers' => true]];
        $pol = Policy::evaluate(Check::policyItem('container', 'fresh', $rows['fresh']), $settings, time());
        T::eq('age', $pol['heldReason'], 'so a 7-day hold holds it');
        T::eq(false, $pol['autoEligible'], 'and the automatic phase does not take it');
        T::eq(strtotime($installed), $rows['current']['releaseTs'],
            'a row with no update keeps the installed image date for its age column');
        threeu_rrmdir($dir);
    }

    /**
     * Pinnedness is the container's own Unraid template: an explicit,
     * non-rolling tag in <Repository> pins the row; an untagged repository
     * (the implicit `latest`) or no template at all does not. A version string
     * — the tag's or the image label's — never pins anything.
     */
    public static function testPinnedIsTheTemplateDeclaredTag(): void {
        $dir = threeu_tmpdir('tpinned');
        $dockerJson = $dir . '/docker.json';
        $statusJson = $dir . '/update-status.json';
        $pinnedTmpl = $dir . '/my-hermes.xml';
        $rollingTmpl = $dir . '/my-unpackerr.xml';
        $tikaTmpl = $dir . '/my-tika.xml';
        file_put_contents($pinnedTmpl,
            "<Container version=\"2\">\n<Repository>nousresearch/hermes-agent:v0.22.4-desktop</Repository>\n</Container>\n");
        /* an untagged repository: Unraid supplies the implicit `latest` */
        file_put_contents($rollingTmpl,
            "<Container version=\"2\">\n<Repository>golift/unpackerr</Repository>\n</Container>\n");
        /* the tika case: the template names 3.3.3.0, the image's
           version label is its Ubuntu base's stamp (26.04) — the template
           wins for a pinned row */
        file_put_contents($tikaTmpl,
            "<Container version=\"2\">\n<Repository>apache/tika:3.3.3.0</Repository>\n</Container>\n");
        file_put_contents($dockerJson, json_encode([
            'hermes' => ['running' => true, 'url' => '', 'icon' => '', 'Support' => '',
                         'Project' => '', 'template' => $pinnedTmpl, 'updated' => null],
            'tika' => ['running' => true, 'url' => '', 'icon' => '', 'Support' => '',
                       'Project' => '', 'template' => $tikaTmpl, 'updated' => null],
            'rolling' => ['running' => true, 'url' => '', 'icon' => '', 'Support' => '',
                          'Project' => '', 'template' => $rollingTmpl, 'updated' => null],
            'bare' => ['running' => true, 'url' => '', 'icon' => '', 'Support' => '',
                       'Project' => '', 'template' => null, 'updated' => null],
            'composedb' => ['running' => true, 'url' => '', 'icon' => '', 'Support' => '',
                            'Project' => '', 'template' => null, 'updated' => null],
            'composepin' => ['running' => true, 'url' => '', 'icon' => '', 'Support' => '',
                             'Project' => '', 'template' => null, 'updated' => null],
        ]));
        file_put_contents($statusJson, json_encode([
            'nousresearch/hermes-agent:v0.22.4-desktop' => ['local' => 'sha256:h1', 'remote' => 'sha256:h1', 'status' => 'true'],
            'apache/tika:3.3.3.0' => ['local' => 'sha256:t1', 'remote' => 'sha256:t1', 'status' => 'true'],
            'golift/unpackerr:latest' => ['local' => 'sha256:u1', 'remote' => 'sha256:u2', 'status' => 'false'],
            'acme/bare:latest' => ['local' => 'sha256:b1', 'remote' => 'sha256:b1', 'status' => 'true'],
            'docker.io/pgvector/pgvector:pg16' => ['local' => 'sha256:p1', 'remote' => 'sha256:p1', 'status' => 'true'],
            'docker.io/acme/app:0.8.0' => ['local' => 'sha256:p2', 'remote' => 'sha256:p2', 'status' => 'true'],
        ]));
        $labelsFor = function (string $image): array {
            $src = str_contains($image, 'hermes')
                ? 'https://github.com/nousresearch/hermes-agent'
                : (str_contains($image, 'unpackerr') ? 'https://github.com/davidnewhall/unpackerr' : '');
            $labels = ['net.unraid.docker.managed' => 'dockerman'];
            if ($src !== '') $labels['org.opencontainers.image.source'] = $src;
            $labels['org.opencontainers.image.version'] = str_contains($image, 'hermes') ? 'v0.22.4-desktop'
                : (str_contains($image, 'unpackerr') ? '1.0.0'
                : (str_contains($image, 'tika') ? '26.04' : ''));
            return $labels;
        };
        $inspect = [
            ['Name' => '/hermes', 'Config' => ['Image' => 'nousresearch/hermes-agent:v0.22.4-desktop', 'Labels' => $labelsFor('hermes')], 'State' => ['Running' => true]],
            ['Name' => '/tika', 'Config' => ['Image' => 'apache/tika:3.3.3.0', 'Labels' => $labelsFor('tika')], 'State' => ['Running' => true]],
            ['Name' => '/rolling', 'Config' => ['Image' => 'golift/unpackerr:latest', 'Labels' => $labelsFor('unpackerr')], 'State' => ['Running' => true]],
            ['Name' => '/bare', 'Config' => ['Image' => 'acme/bare:latest', 'Labels' => $labelsFor('bare')], 'State' => ['Running' => true]],
            /* a compose container: no template, its own compose labels */
            ['Name' => '/composedb', 'Config' => ['Image' => 'docker.io/pgvector/pgvector:pg16',
                'Labels' => ['com.docker.compose.project' => 'securo']], 'State' => ['Running' => true]],
            ['Name' => '/composepin', 'Config' => ['Image' => 'docker.io/acme/app:0.8.0',
                'Labels' => ['com.docker.compose.project' => 'securo']], 'State' => ['Running' => true]],
        ];
        $exec = function (string $cmd) use ($inspect, $labelsFor) {
            if (str_starts_with($cmd, 'docker ps -aq')) return ['id1', 0];
            if (str_starts_with($cmd, 'docker inspect ')) return [json_encode($inspect), 0];
            if (str_starts_with($cmd, 'docker image inspect ')) {
                return [json_encode([['Config' => ['Labels' => $labelsFor($cmd)], 'Created' => '2026-10-04T14:07:31Z']]), 0];
            }
            return ['', 0];
        };
        /* the registry plane: hermes' config (a build date), unpackerr's
           remote label 1.0.1, nothing for the compose images */
        $regFetch = function (string $url, array $headers, string $method) {
            if (str_contains($url, 'auth.docker.io/token'))
                return ['body' => json_encode(['token' => 't']), 'code' => 200, 'headers' => []];
            if (str_contains($url, '/v2/nousresearch/hermes-agent/manifests/'))
                return ['body' => json_encode(['config' => ['digest' => 'sha256:hcfg']]), 'code' => 200, 'headers' => []];
            if (str_contains($url, '/v2/nousresearch/hermes-agent/blobs/'))
                return ['body' => json_encode(['created' => '2026-10-20T00:00:00Z', 'config' => ['Labels' => []]]),
                        'code' => 200, 'headers' => []];
            if (str_contains($url, '/v2/golift/unpackerr/manifests/'))
                return ['body' => json_encode(['config' => ['digest' => 'sha256:ucfg']]), 'code' => 200, 'headers' => []];
            if (str_contains($url, '/v2/golift/unpackerr/blobs/'))
                return ['body' => json_encode(['created' => '2026-10-21T00:00:00Z',
                    'config' => ['Labels' => ['org.opencontainers.image.version' => '1.0.1']]]),
                        'code' => 200, 'headers' => []];
            return false;
        };
        $check = new Check(['dockerJson' => $dockerJson, 'updateStatus' => $statusJson,
                            'stateDir' => $dir, 'cacheFile' => $dir . '/cache.json'],
                           $exec, function () { return false; }, null, $regFetch);
        $err = [];
        $rows = $check->checkContainers($err, false, []);

        T::eq('v0.22.4-desktop', $rows['hermes']['tag'],
            'the tag comes from the running image ref');
        T::eq('pinned', $rows['hermes']['scheme'], 'a fixed tag on the running image pins the row');
        /* the tika case: the template's tag outranks the base-image label */
        T::eq('3.3.3.0', $rows['tika']['installedVersion'],
            'a pinned row displays the tag its template declares, not the image label');
        T::eq('pinned', $rows['tika']['scheme'], '3.3.3.0 is a fixed tag');
        T::eq('v0.22.4-desktop', $rows['hermes']['upstreamVersion'],
            'a version-shaped pinned tag is its own upstream identity');
        T::eq(strtotime('2026-10-04T14:07:31Z'), $rows['hermes']['releaseTs'],
            'an up-to-date row is dated by its own image: the installed build is the remote one, no registry read');

        T::eq('latest', $rows['rolling']['tag'],
            'an untagged repository declaration runs as the implicit latest');
        T::eq('digest', $rows['rolling']['scheme'],
            'a rolling tag is mutable, whatever version label the image carries');
        T::eq('1.0.1', $rows['rolling']['upstreamVersion'],
            'a rolling tag\'s upstream version is the remote config\'s label');
        T::eq(true, $rows['rolling']['available'], 'and its digest drift still offers the update');

        T::eq('digest', $rows['bare']['scheme'], 'a rolling image ref is mutable, template or not');

        /* a compose container has no Unraid template at all: the running image
           ref is the only source, and it decides by the same rule */
        T::eq('composeman', $rows['composedb']['manager'], 'the compose row is recognized as such');
        T::eq(null, $rows['composedb']['template'], 'it has no Unraid template');
        T::eq('pg16', $rows['composedb']['tag'], 'its tag comes from the running image ref');
        T::eq('pinned', $rows['composedb']['scheme'], 'pg16 names a fixed release: pinned');
        T::eq('pg16', $rows['composedb']['upstreamVersion'],
            'a version-shaped pinned tag is its own upstream identity, registry or not');
        T::eq('pinned', $rows['composepin']['scheme'], 'a version tag pins a compose row like any other');
        T::eq('0.8.0', $rows['composepin']['upstreamVersion'],
            'a version-shaped tag answers its own upstream version with no registry read');

        /* the reader the row's tag comes from: registry ports and bare refs */
        T::eq(['library/nginx:latest', 'latest', 'docker.io'], Inventory::normalizeImage('nginx'),
            'a bare ref normalizes to the implicit latest');
        T::eq('pg16', Inventory::normalizeImage('docker.io/pgvector/pgvector:pg16')[1],
            'the tag rides the image ref');
        T::eq('latest', Inventory::normalizeImage('localhost:5000/acme/app')[1],
            'a registry port is not a tag');
        threeu_rrmdir($dir);
    }

    /**
     * The registry cache vs the digest plane: a config answer is keyed on the
     * remote digest, so an unchanged digest is a cache hit and a moved digest
     * refetches by construction — the reverse of the old release cache, which
     * had to be busted by hand.
     */
    public static function testMovedRemoteDigestBustsTheRegistryCache(): void {
        $dir = threeu_tmpdir('regbust');
        $dockerJson = $dir . '/docker.json';
        $statusJson = $dir . '/update-status.json';
        file_put_contents($dockerJson, json_encode([
            'agent' => ['running' => true, 'url' => '', 'icon' => '', 'Support' => '',
                        'Project' => 'https://github.com/acme/app',
                        'template' => '/boot/config/plugins/dockerMan/templates-user/my-agent.xml',
                        'updated' => null],
        ]));
        $status = function (string $remote) use ($statusJson) {
            file_put_contents($statusJson, json_encode([
                'acme/app:latest-desktop' => ['local' => 'sha256:old', 'remote' => $remote, 'status' => 'false'],
            ]));
        };
        $labels = ['net.unraid.docker.managed' => 'dockerman'];
        $inspect = [['Name' => '/agent', 'Config' => ['Image' => 'acme/app:latest-desktop', 'Labels' => $labels],
                     'State' => ['Running' => true]]];
        $exec = function (string $cmd) use ($inspect, $labels) {
            if (str_starts_with($cmd, 'docker ps -aq')) return ['id1', 0];
            if (str_starts_with($cmd, 'docker inspect ')) return [json_encode($inspect), 0];
            if (str_starts_with($cmd, 'docker image inspect '))
                return [json_encode([['Config' => ['Labels' => $labels], 'Created' => '2026-10-21T17:06:41Z']]), 0];
            return ['', 0];
        };
        $calls = 0;
        $regFetch = function (string $url, array $headers, string $method) use (&$calls) {
            if (str_contains($url, 'auth.docker.io/token'))
                return ['body' => json_encode(['token' => 't']), 'code' => 200, 'headers' => []];
            if (str_contains($url, '/v2/acme/app/manifests/')) {
                $calls++;
                return ['body' => json_encode(['config' => ['digest' => 'sha256:cfg']]), 'code' => 200, 'headers' => []];
            }
            if (str_contains($url, '/v2/acme/app/blobs/')) {
                $ver = $calls === 1 ? 'v0.22.4' : 'v0.22.5';
                return ['body' => json_encode(['created' => '2026-10-21T18:49:24Z',
                    'config' => ['Labels' => ['org.opencontainers.image.version' => $ver]]]),
                        'code' => 200, 'headers' => []];
            }
            return false;
        };
        $check = new Check(['dockerJson' => $dockerJson, 'updateStatus' => $statusJson,
                            'stateDir' => $dir, 'cacheFile' => $dir . '/cache.json'],
                           $exec, function () { return false; }, null, $regFetch);

        // snapshot 1: first sight fetches the config for the digest
        $status('sha256:aa');
        $err = [];
        $rows = $check->checkContainers($err, false, []);
        T::eq('v0.22.4', $rows['agent']['upstreamVersion'], 'first check resolves the registry version');
        T::eq(1, $calls, 'one manifest read');
        T::eq(strtotime('2026-10-21T18:49:24Z'), $rows['agent']['releaseTs'],
            'the build date rides the same answer');

        // snapshot 2: same remote digest — the digest-keyed cache answers
        $err2 = [];
        $rows2 = $check->checkContainers($err2, false, ['agent' => ['remoteDigest' => 'sha256:aa']]);
        T::eq('v0.22.4', $rows2['agent']['upstreamVersion'], 'unchanged digest keeps the cached answer');
        T::eq(1, $calls, 'no refetch without digest movement');

        // snapshot 3: the remote digest MOVED — a new image appeared upstream
        $status('sha256:bb');
        $err3 = [];
        $rows3 = $check->checkContainers($err3, false, ['agent' => ['remoteDigest' => 'sha256:aa']]);
        T::eq('v0.22.5', $rows3['agent']['upstreamVersion'], 'a moved digest refetches by cache key alone');
        T::eq(2, $calls, 'exactly one refetch on movement');
        threeu_rrmdir($dir);
    }

    /**
     * The registry plane end to end: rows whose images publish no OCI labels.
     * A row with a registry answer reports that answer — version from the
     * config label, or from the digest reverse lookup when the label is
     * absent; the build date dates the row for the age rule. A row whose
     * registry answers with nothing invents nothing, and the version path
     * never touches GitHub. The repository fields (projectUrl, the template
     * <Project> fallback) still resolve — they feed the changelog dialog and
     * the repository button, not the version cells.
     */
    public static function testDigestRowReportsRegistryUpstream(): void {
        $dir = threeu_tmpdir('ctrrepo');
        $dockerJson = $dir . '/docker.json';
        $statusJson = $dir . '/update-status.json';
        $tpl = '/boot/config/plugins/dockerMan/templates-user/my-agent.xml';
        /* The same repository, one step further down: docker.json's cached
           `Project` is empty (the OS never refreshes a value it wrote), so the
           row reads `<Project>` from its own template file. */
        $tplFile = $dir . '/my-tplonly.xml';
        file_put_contents($tplFile, '<?xml version="1.0"?><Container><Name>Tplonly</Name>' .
            '<Repository>acme/tplrepo:latest</Repository>' .
            '<Project>https://github.com/acme/tplrepo</Project></Container>');
        $rows = [
            'agent'   => 'https://github.com/NousResearch/hermes-agent',
            'calapp'  => 'https://github.com/acme/calrepo',
            'quietapp' => 'https://github.com/acme/quiet',
            'plain'   => '',
            'tplonly' => '',
        ];
        $base = [];
        foreach ($rows as $name => $project) {
            $base[$name] = ['running' => true, 'url' => '', 'icon' => '', 'Support' => '',
                            'Project' => $project,
                            'template' => $name === 'agent' ? $tpl : ($name === 'tplonly' ? $tplFile : null),
                            'updated' => null];
        }
        file_put_contents($dockerJson, json_encode($base));
        file_put_contents($statusJson, json_encode([
            'nousresearch/hermes-agent:latest-desktop' => ['local' => 'sha256:04c1', 'remote' => 'sha256:7fd6', 'status' => 'false'],
            'acme/calrepo:latest' => ['local' => 'sha256:aa', 'remote' => 'sha256:bb', 'status' => 'false'],
            'acme/quiet:latest'   => ['local' => 'sha256:cc', 'remote' => 'sha256:dd', 'status' => 'false'],
            'acme/plain:latest'   => ['local' => 'sha256:ee', 'remote' => 'sha256:ff', 'status' => 'false'],
            'acme/tplrepo:latest' => ['local' => 'sha256:11', 'remote' => 'sha256:22', 'status' => 'false'],
        ]));
        // the image publishes no OCI source/version label — the reported shape
        $inspect = [];
        foreach (['agent' => 'nousresearch/hermes-agent:latest-desktop',
                  'calapp' => 'acme/calrepo:latest',
                  'quietapp' => 'acme/quiet:latest',
                  'tplonly' => 'acme/tplrepo:latest',
                  'plain' => 'acme/plain:latest'] as $name => $image) {
            $inspect[] = ['Name' => '/' . $name,
                'Config' => ['Image' => $image, 'Labels' => ['net.unraid.docker.managed' => 'dockerman']],
                'State' => ['Running' => true]];
        }
        $exec = function (string $cmd) use ($inspect) {
            if (str_starts_with($cmd, 'docker ps -aq')) return ['id1', 0];
            if (str_contains($cmd, 'docker inspect ')) return [json_encode($inspect), 0];
            return ['', 0];
        };
        $ghUrls = [];
        $fetcher = function (string $url) use (&$ghUrls) {
            $ghUrls[] = $url;
            return ['code' => 404, 'body' => '{"message":"Not Found"}'];
        };
        /* Registry answers: hermes' config has NO version label, so the digest
           reverse lookup names it; calrepo's config carries a CalVer label;
           the rest answer nothing. */
        $regFetch = function (string $url, array $headers, string $method) {
            $ok = fn (array $doc) => ['body' => json_encode($doc), 'code' => 200, 'headers' => []];
            if (str_contains($url, 'auth.docker.io/token')) return $ok(['token' => 't']);
            if (str_contains($url, '/v2/nousresearch/hermes-agent/manifests/'))
                return $ok(['config' => ['digest' => 'sha256:h']]);
            if (str_contains($url, '/v2/nousresearch/hermes-agent/blobs/'))
                return $ok(['created' => '2026-10-14T03:21:46Z', 'config' => ['Labels' => []]]);
            if (str_contains($url, 'hub.docker.com/v2/repositories/nousresearch/hermes-agent/tags'))
                return $ok(['results' => [
                    ['name' => 'latest-desktop', 'digest' => 'sha256:7fd6'],
                    ['name' => 'v0.22.0', 'digest' => 'sha256:7fd6'],
                    ['name' => 'v0.21.9', 'digest' => 'sha256:older'],
                ], 'next' => null]);
            if (str_contains($url, '/v2/acme/calrepo/manifests/'))
                return $ok(['config' => ['digest' => 'sha256:c']]);
            if (str_contains($url, '/v2/acme/calrepo/blobs/'))
                return $ok(['created' => '2026-09-24T10:00:00Z',
                    'config' => ['Labels' => ['org.opencontainers.image.version' => 'v2026.09.24']]]);
            return ['body' => '{}', 'code' => 404, 'headers' => []];
        };
        $check = new Check(['dockerJson' => $dockerJson, 'updateStatus' => $statusJson,
                            'stateDir' => $dir, 'cacheFile' => $dir . '/cache.json'],
                           $exec, $fetcher, null, $regFetch);

        $err = [];
        $out = $check->checkContainers($err, false, []);

        $agent = $out['agent'];
        T::eq(null, $agent['imageSourceRepo'], 'the image label is absent — it never carried the repo');
        T::eq('https://github.com/NousResearch/hermes-agent', $agent['projectUrl'],
            'the project repository is the row\'s projectUrl (dockerMan <Project>)');
        T::eq('digest', $agent['scheme'], 'the installed tag carries no version scheme → digest');
        T::eq('latest-desktop:04c1', $agent['installedVersion'],
            'no label and no local reverse match → the tag and the local digest last six');
        T::eq('v0.22.0', $agent['upstreamVersion'],
            'no version label → the digest reverse lookup names what latest-desktop is');
        T::eq(strtotime('2026-10-14T03:21:46Z'), $agent['releaseTs'],
            'the row dates from the remote image\'s build date');
        T::eq(true, $agent['available'], 'the digest plane still decides availability');
        T::eq(null, $agent['error'], 'a resolved registry answer is not an error');

        T::eq('v2026.09.24', $out['calapp']['upstreamVersion'],
            'a registry image with a CalVer label reports it');
        T::eq(strtotime('2026-09-24T10:00:00Z'), $out['calapp']['releaseTs'],
            'and its build date dates the row the same way');
        /* The cell is never blank while the digest plane holds a
           digest. It reports the digest token, which invents no VERSION - the
           registry said nothing, so nothing about a release is claimed. */
        T::eq('latest:ff', $out['plain']['upstreamVersion'],
            'a row whose registry answers nothing reports its digest, never a version');
        T::eq(null, $out['plain']['releaseTs'], 'and no date either');
        T::eq('latest:dd', $out['quietapp']['upstreamVersion'],
            'a quiet registry degrades to the digest token, not to a version');
        T::eq(null, $out['quietapp']['error'], 'and is not an error on the row');
        /* The cached copy in docker.json is empty and the OS never refreshes
           it, so this row reads <Project> out of its own template file: the
           repository resolves for the repository button and the changelog
           dialog — never for a version cell. */
        T::eq('https://github.com/acme/tplrepo', $out['tplonly']['projectUrl'],
            'an empty docker.json Project falls back to the template file');
        T::eq('latest:22', $out['tplonly']['upstreamVersion'],
            'the project repository still feeds no version cell (the digest does)');
        T::eq([], array_filter($ghUrls, fn ($u) => str_contains($u, '/releases/')),
            'the check phase never asks GitHub for a release');
        T::eq([], $err, 'no run-level error from the containers phase');
        threeu_rrmdir($dir);
    }

    /**
     * A container on a rolling tag reports the registry image's own version
     * beside its digest verdict, and carries no bump field:
     * the patch/minor/major classification is gone.
     */
    public static function testRollingTagRowReportsItsVersion(): void {
        $dir = threeu_tmpdir('ctrbump');
        $dockerJson = $dir . '/docker.json';
        $statusJson = $dir . '/update-status.json';
        $base = [];
        foreach (['rollsem', 'rollmixed', 'rollfour'] as $name) {
            $base[$name] = ['running' => true, 'url' => '', 'icon' => '', 'Support' => '',
                            'Project' => '', 'template' => null, 'updated' => null];
        }
        file_put_contents($dockerJson, json_encode($base));
        /* both rows pull a moving tag and both have a newer image upstream */
        file_put_contents($statusJson, json_encode([
            'acme/sem:latest'   => ['local' => 'sha256:aa', 'remote' => 'sha256:bb', 'status' => 'false'],
            'acme/mixed:latest' => ['local' => 'sha256:cc', 'remote' => 'sha256:dd', 'status' => 'false'],
        ]));
        $labels = [
            'rollsem' => ['net.unraid.docker.managed' => 'dockerman',
                          'org.opencontainers.image.source' => 'https://github.com/acme/sem',
                          'org.opencontainers.image.version' => '1.2.3'],
            /* the photoprism disease: a shaped label that is a
               base-image stamp, and a real build tag on the digest — the
               reverse lookup outranks the label */
            'rollmixed' => ['net.unraid.docker.managed' => 'dockerman',
                            'org.opencontainers.image.source' => 'https://github.com/acme/mixed',
                            'org.opencontainers.image.version' => '26.04'],
            /* the gbrain shape: four numeric fields — parse() refuses it,
               a human reads it as the version anyway */
            'rollfour' => ['net.unraid.docker.managed' => 'dockerman',
                           'org.opencontainers.image.version' => 'v0.60.471.0'],
        ];
        $images = ['rollsem' => 'acme/sem:latest', 'rollmixed' => 'acme/mixed:latest',
                   'rollfour' => 'acme/four:0.60.471.0'];
        $inspect = [];
        foreach ($images as $name => $image) {
            $inspect[] = ['Name' => '/' . $name,
                'Config' => ['Image' => $image, 'Labels' => $labels[$name]],
                'State' => ['Running' => true]];
        }
        $exec = function (string $cmd) use ($inspect, $labels) {
            if (str_starts_with($cmd, 'docker ps -aq')) return ['id1', 0];
            if (str_starts_with($cmd, 'docker inspect ')) return [json_encode($inspect), 0];
            if (str_starts_with($cmd, 'docker image inspect ')) {
                $set = str_contains($cmd, 'acme/sem') ? $labels['rollsem']
                    : (str_contains($cmd, 'acme/four') ? $labels['rollfour'] : $labels['rollmixed']);
                return [json_encode([['Config' => ['Labels' => $set], 'Created' => '2026-10-01T03:00:00Z']]), 0];
            }
            return ['', 0];
        };
        $regFetch = function (string $url, array $headers, string $method) {
            $ok = fn (array $doc) => ['body' => json_encode($doc), 'code' => 200, 'headers' => []];
            if (str_contains($url, 'auth.docker.io/token')) return $ok(['token' => 't']);
            if (str_contains($url, '/v2/acme/sem/manifests/'))
                return $ok(['config' => ['digest' => 'sha256:s']]);
            if (str_contains($url, '/v2/acme/sem/blobs/'))
                return $ok(['created' => '2026-10-20T10:00:00Z',
                    'config' => ['Labels' => ['org.opencontainers.image.version' => '1.4.0']]]);
            if (str_contains($url, '/v2/acme/mixed/manifests/'))
                return $ok(['config' => ['digest' => 'sha256:m']]);
            if (str_contains($url, '/v2/acme/mixed/blobs/'))
                return $ok(['created' => '2026-10-20T10:00:00Z',
                    'config' => ['Labels' => ['org.opencontainers.image.version' => '1.4.0']]]);
            /* the Current cell's last resort: the local digest
               sha256:cc of the label-less row matches version tag 2.5.0 */
            if (str_contains($url, 'hub.docker.com/v2/repositories/acme/mixed/tags'))
                return $ok(['results' => [
                    ['name' => 'latest', 'digest' => 'sha256:dd'],
                    ['name' => '2.5.0', 'digest' => 'sha256:cc'],
                ]]);
            return false;
        };
        $check = new Check(['dockerJson' => $dockerJson, 'updateStatus' => $statusJson,
                            'stateDir' => $dir, 'cacheFile' => $dir . '/cache.json'],
                           $exec, function () { return false; }, null, $regFetch);

        $err = [];
        $out = $check->checkContainers($err, false, []);

        T::eq('digest', $out['rollsem']['scheme'], 'a rolling tag keeps the digest scheme');
        T::ok($out['rollsem']['available'], 'the digest plane reports the update');
        T::eq('1.4.0', $out['rollsem']['upstreamVersion'], 'the row reports the registry image\'s version');
        T::ok(!array_key_exists('bump', $out['rollsem']), 'no bump field reaches a row');
        T::ok(!array_key_exists('bump', $out['rollmixed']), 'no bump field reaches a label-less row');
        /* the four-field identity (gbrain): a pinned row with no template
           displays its running tag; the label never outranks it */
        T::eq('0.60.471.0', $out['rollfour']['installedVersion'],
            'a pinned row displays its tag, not the image label');
        T::eq('0.60.471.0', $out['rollfour']['upstreamVersion'],
            '...and as the Upstream version (registry order 1)');
        T::eq('pinned', $out['rollfour']['scheme'], 'a fixed tag is pinned');
        /* no tag version; a base-stamp label; the local digest resolves to
           a real build tag — the reverse lookup wins */
        T::eq('2.5.0', $out['rollmixed']['installedVersion'],
            'the build tag that shares the local digest outranks the image label');
        T::eq([], $err, 'no run-level error from the containers phase');
        threeu_rrmdir($dir);
    }
    /* The collision rule: a row that offers an update must not
       print the same version on both sides. When the canonical spellings
       collide, both cells resolve to the build tag their own digest carries;
       when they differ, the canonical release keeps the cells. */
    /**
     * Unraid's own check fails for an image it covers (7.4.0, every lscr.io
     * image: status undef, no remote digest). 3U reads the remote digest from
     * the registry and keeps Unraid's local one; only when that read fails too
     * is the row an error. A usable Unraid entry is never second-guessed.
     */
    public static function testAFailedUnraidCheckFallsBackToTheRegistry(): void {
        $L = 'sha256:' . str_repeat('2', 64);
        $R = 'sha256:' . str_repeat('1', 64);
        $run = function (array $entry, bool $registryUp) use ($L, $R): array {
            $dir = threeu_tmpdir('fallback');
            file_put_contents($dir . '/docker.json', json_encode(['bazarr' => ['running' => true, 'updated' => null]]));
            file_put_contents($dir . '/status.json', json_encode(['lscr.io/linuxserver/bazarr:latest' => $entry]));
            $labels = ['net.unraid.docker.managed' => 'dockerman'];
            $exec = function (string $cmd) use ($labels) {
                if (str_starts_with($cmd, 'docker ps -aq')) return ['id1', 0];
                if (str_starts_with($cmd, 'docker inspect ')) return [json_encode([['Name' => '/bazarr',
                    'Config' => ['Image' => 'lscr.io/linuxserver/bazarr:latest', 'Labels' => $labels],
                    'State' => ['Running' => true]]]), 0];
                if (str_starts_with($cmd, 'docker image inspect '))
                    return [json_encode([['Config' => ['Labels' => $labels], 'Created' => '2026-11-01T00:00:00Z']]), 0];
                return ['', 0];
            };
            $heads = 0;
            $reg = function (string $url, array $headers = [], string $method = 'GET') use ($registryUp, $R, &$heads) {
                $ok = fn(array $d, array $h = []) => ['body' => json_encode($d), 'code' => 200, 'headers' => $h];
                if (!$registryUp) return false;
                if (str_contains($url, '/token')) return $ok(['token' => 't']);
                if ($method === 'HEAD' && str_contains($url, '/manifests/latest')) {
                    $heads++;
                    return $ok([], ['docker-content-digest' => $R]);
                }
                return false;
            };
            $check = new Check(['dockerJson' => $dir . '/docker.json', 'updateStatus' => $dir . '/status.json',
                                'stateDir' => $dir, 'cacheFile' => $dir . '/cache.json'],
                               $exec, fn () => false, null, $reg);
            $err = [];
            $row = $check->checkContainers($err, false, [])['bazarr'] ?? [];
            threeu_rrmdir($dir);
            return [$row, $heads];
        };

        [$row, $heads] = $run(['local' => $L, 'remote' => null, 'status' => 'undef'], true);
        T::eq(null, $row['error'], 'Unraid failed, the registry answered: no error');
        T::eq(true, $row['available'], 'the update is offered');
        T::eq($L, $row['localDigest'], "Unraid's local digest is kept");
        T::eq($R, $row['remoteDigest'], "the registry's digest fills the gap");
        T::eq(1, $heads, 'one manifest HEAD');

        [$row] = $run(['local' => $L, 'remote' => null, 'status' => 'undef'], false);
        T::eq('digest-missing', $row['error'], 'neither could read it: the row is an error');

        [$row, $heads] = $run(['local' => $L, 'remote' => $L, 'status' => 'true'], true);
        T::eq(false, $row['available'], 'a usable Unraid entry decides');
        T::eq(0, $heads, 'and 3U does not ask the registry for the digest');
    }

    public static function testAVersionCollisionEscalatesBothCellsToTheBuildTag(): void {
        $build = function (string $remoteDigest, string $localDigest, array $tags): array {
            $dir = threeu_tmpdir('collide');
            $dockerJson = $dir . '/docker.json'; $statusJson = $dir . '/status.json';
            file_put_contents($dockerJson, json_encode(['radarr' => [
                'running' => true, 'Project' => 'https://github.com/Radarr/Radarr', 'updated' => null]]));
            file_put_contents($statusJson, json_encode(['linuxserver/radarr:latest' =>
                ['local' => $localDigest, 'remote' => $remoteDigest, 'status' => 'false']]));
            $labels = ['net.unraid.docker.managed' => 'dockerman'];
            $inspect = [['Name' => '/radarr',
                'Config' => ['Image' => 'linuxserver/radarr:latest', 'Labels' => $labels],
                'State' => ['Running' => true]]];
            $exec = function (string $cmd) use ($inspect, $labels) {
                if (str_starts_with($cmd, 'docker ps -aq')) return ['id1', 0];
                if (str_starts_with($cmd, 'docker inspect ')) return [json_encode($inspect), 0];
                if (str_starts_with($cmd, 'docker image inspect '))
                    return [json_encode([['Config' => ['Labels' => $labels],
                        'Created' => '2026-11-01T00:00:00Z']]), 0];
                return ['', 0];
            };
            /* the fixtures state a build date per REF: every ref but the
               remote digest is a different build, which is what the same-build
               probe must see (a constant date would match every tag) */
            $lastRef = '';
            $regFetch = function (string $url) use ($tags, $remoteDigest, &$lastRef) {
                $ok = fn(array $d) => ['body' => json_encode($d), 'code' => 200, 'headers' => []];
                if (str_contains($url, 'auth.docker.io/token')) return $ok(['token' => 't']);
                if (str_contains($url, '/manifests/')) {
                    $lastRef = substr($url, (int)strpos($url, '/manifests/') + 11);
                    return $ok(['config' => ['digest' => 'sha256:' . str_repeat('c', 64)]]);
                }
                if (str_contains($url, '/blobs/'))
                    return $ok(['created' => $lastRef === $remoteDigest
                        ? '2026-11-01T00:00:00Z' : '2026-11-02T00:00:00Z', 'config' => ['Labels' => []]]);
                if (str_contains($url, 'hub.docker.com')) return $ok(['results' => $tags, 'next' => null]);
                return false;
            };
            $check = new Check(['dockerJson' => $dockerJson, 'updateStatus' => $statusJson,
                                'stateDir' => $dir, 'cacheFile' => $dir . '/cache.json'],
                               $exec, function () { return false; }, null, $regFetch);
            $err = [];
            $rows = $check->checkContainers($err, false, []);
            threeu_rrmdir($dir);
            return $rows['radarr'] ?? [];
        };

        $R = 'sha256:' . str_repeat('1', 64);
        $L = 'sha256:' . str_repeat('2', 64);

        /* radarr today: four names on the new digest, only its build tag on
           the installed one - canonical would read 6.4.4 against 6.4.4 */
        $row = $build($R, $L, [
            ['name' => 'latest', 'digest' => $R],
            ['name' => '6.4.4', 'digest' => $R],
            ['name' => 'version-6.4.4.10685', 'digest' => $R],
            ['name' => '6.4.4.10685-ls325', 'digest' => $R],
            ['name' => '6.4.4.10685-ls324', 'digest' => $L],
        ]);
        T::eq('6.4.4.10685-ls324', $row['installedVersion'], 'the collision escalates the Current cell');
        T::eq('6.4.4.10685-ls325', $row['upstreamVersion'], 'and the Upstream cell with it');
        T::eq(true, $row['available'], 'the verdict is still the digest plane');

        /* a real version step: the cells differ, so the canonical spelling
           stays where the digest offers one */
        $row2 = $build($R, $L, [
            ['name' => 'latest', 'digest' => $R],
            ['name' => '6.4.5', 'digest' => $R],
            ['name' => '6.4.5.10700-ls326', 'digest' => $R],
            ['name' => '6.4.4', 'digest' => $R],
            ['name' => '6.4.4.10685-ls324', 'digest' => $L],
        ]);
        T::eq('6.4.4', $row2['installedVersion'],
            'no collision: the installed cell reports the X.Y.Z line the repo publishes');
        T::eq('6.4.5', $row2['upstreamVersion'], 'and the upstream cell stays canonical');

        /* an image that publishes no X.Y.Z tags keeps its build tag on both
           sides (immich shape: 0.60.471.0) */
        $row4 = $build($R, $L, [
            ['name' => 'latest', 'digest' => $R],
            ['name' => '0.60.472.0', 'digest' => $R],
            ['name' => '0.60.471.0', 'digest' => $L],
        ]);
        T::eq('0.60.471.0', $row4['installedVersion'], 'no X.Y.Z tag exists: the build tag is the identity');
        T::eq('0.60.472.0', $row4['upstreamVersion'], 'on both sides');

        /* A digest named only by a floating major line reports the
           digest, never a blank cell */
        $row5 = $build($R, $L, [
            ['name' => 'latest', 'digest' => $R],
            ['name' => '6', 'digest' => $R],
            ['name' => '6.2.0', 'digest' => $L],
        ]);
        T::eq("latest:111111", $row5['upstreamVersion'],
            'the major line names no release: the cell carries the digest token');
        T::eq('6.2.0', $row5['installedVersion'], 'the installed side keeps its release');

        /* up to date: same digest, nothing to disambiguate */
        $row3 = $build($R, $R, [
            ['name' => 'latest', 'digest' => $R],
            ['name' => '6.4.4', 'digest' => $R],
            ['name' => '6.4.4.10685-ls325', 'digest' => $R],
        ]);
        T::eq('6.4.4', $row3['upstreamVersion'], 'an up-to-date row keeps the canonical release');
        T::eq('6.4.4', $row3['installedVersion'], 'on both sides');
    }
}
