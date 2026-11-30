<?php
/**
 * ContainerUpdateOutcomeTest — a container update that the OS
 * primitive completed leaves the update list.
 *
 * The reported case: a user updated Baikal, the install succeeded, and the entry
 * was still listed as outdated. The row's `available` flag is a check-time
 * digest snapshot; the plugin path has reconciled its rows from the local
 * manifest pair, but the container path had no equivalent,
 * so the stored row kept advertising the update. The GUI's removal on the run's
 * own `updated <id>` line is page-scoped memory: the next page
 * load — 3U's tabs are separate pages — painted the entry as outdated again.
 *
 * What it pins:
 *  - reconciliation clears the `available` flag and its display stamps for the
 *    container the run updated, and touches nothing else on that row,
 *  - containers the run did not update keep their rows exactly as they were,
 *  - a FAILED attempt is not reconciled: the update is still there to apply,
 *  - recordRun performs that reconciliation in the same write as the run
 *    record.
 */
final class ContainerUpdateOutcomeTest {
    /** Scratch state dir. */
    private static function tree(string $tag): string {
        $base = threeu_tmpdir('container-outcome-' . $tag);
        mkdir($base . '/state', 0777, true);
        return $base . '/state';
    }

    /** An Updater over a scratch state file with an inert child executor. */
    private static function updater(string $state): Updater {
        return new Updater(['stateFile' => $state . '/state.json'],
            function (string $cmd): array { return ['', 0]; },
            function (string $line): void { });
    }

    /** A stored container row, shaped like Check::checkContainers writes it. */
    private static function container(string $name, array $over = []): array {
        return $over + [
            'id' => $name, 'name' => $name, 'image' => 'ghcr.io/aalmenar/' . $name . ':latest',
            'tag' => 'latest', 'registry' => 'ghcr.io', 'manager' => 'dockerman',
            'hasTemplate' => true, 'scheme' => 'pinned', 'installedVersion' => '0.12.1',
            'upstreamVersion' => '0.12.1', 'available' => true, 'actionable' => true,
            'localDigest' => 'sha256:1111', 'remoteDigest' => 'sha256:2222',
            'releaseTs' => 123, 'firstSeenTs' => 456,
            'watch' => null, 'error' => null, 'warning' => null,
        ];
    }

    /**
     * the updated row leaves the list immediately — the availability
     * flag and the pending-update stamp are cleared. The release stamp STAYS:
     * the age column is a persistent gauge of how old the upstream version is,
     * so it keeps counting from the release the run installed. The digest pair
     * is re-derived locally (local becomes the remote the pull installed), and
     * a version label the image does not answer leaves the stored version in
     * place.
     */
    public static function testUpdatedContainerRowLeavesTheList(): void {
        $state = self::tree('unit');
        $u = self::updater($state);
        $rows = [
            'baikal' => self::container('baikal'),
            'prowlarr' => self::container('prowlarr',
                ['image' => 'lscr.io/linuxserver/prowlarr:latest', 'localDigest' => 'sha256:aaaa',
                 'remoteDigest' => 'sha256:bbbb']),
        ];

        $out = $u->reconcileContainerRows($rows, ['baikal']);

        T::eq(false, $out['baikal']['available'],
            'the updated container stops being available — it leaves the update list');
        T::eq(123, $out['baikal']['releaseTs'],
            'the release stamp stays: the age keeps gauging the upstream version');
        T::eq(null, $out['baikal']['firstSeenTs'], 'only the pending-update stamp is cleared');
        T::eq('sha256:2222', $out['baikal']['localDigest'],
            'the local digest becomes the remote the pull installed');
        T::eq('sha256:2222', $out['baikal']['remoteDigest'], 'so the pair matches by construction');
        T::eq('0.12.1', $out['baikal']['installedVersion'],
            'with no version label from the image, the stored version stands');
        T::eq('dockerman', $out['baikal']['manager'], 'no other field is touched');
        T::eq($rows['prowlarr'], $out['prowlarr'],
            'a container this run did not update keeps its row exactly as it was');
    }

    /** an id the state does not hold adds nothing. */
    public static function testUnknownContainerLeavesTheMapAlone(): void {
        $state = self::tree('unknown');
        $u = self::updater($state);
        $rows = ['baikal' => self::container('baikal')];

        $out = $u->reconcileContainerRows($rows, ['ghost', 'baikal']);

        T::eq(['baikal'], array_keys($out), 'only the rows the map already held are written');
        T::eq(false, $out['baikal']['available'], 'the id that does exist is still reconciled');
    }

    /**
     * the run record and the reconciliation are one write. Only the
     * containers the run actually UPDATED are cleared — a failed attempt keeps
     * advertising the update it could not apply.
     */
    public static function testRecordRunReconcilesOnlyTheUpdatedContainers(): void {
        $state = self::tree('record');
        file_put_contents($state . '/state.json', json_encode([
            'schema' => 1,
            'plugins' => [],
            'containers' => [
                'baikal' => self::container('baikal'),
                'prowlarr' => self::container('prowlarr',
                    ['image' => 'lscr.io/linuxserver/prowlarr:latest']),
            ],
        ], JSON_PRETTY_PRINT));
        $u = self::updater($state);

        $rec = $u->recordRun('update-all',
            ['plugin' => [], 'container' => ['baikal', 'prowlarr']],
            ['baikal'], [], ['prowlarr' => ['exit' => 1, 'reason' => 'pull failed']]);

        $after = threeu_json_read($state . '/state.json');
        T::eq($rec, $after['lastUpdate'] ?? null, 'the run record is written');
        T::eq(false, $after['containers']['baikal']['available'],
            'the updated container leaves the update list in the same write');
        T::eq(null, $after['containers']['baikal']['firstSeenTs'],
            'its age stamp is recalculated (cleared) immediately');
        T::eq(true, $after['containers']['prowlarr']['available'],
            'the failed attempt still advertises its update — nothing was installed');
        T::eq(456, $after['containers']['prowlarr']['firstSeenTs'],
            'and keeps the stamp of the update it never applied');
    }

    /** An Updater whose image inspect answers a version label. */
    private static function updaterLabel(string $state, string $label): Updater {
        return new Updater(['stateFile' => $state . '/state.json'],
            function (string $cmd) use ($label): array {
                return [str_contains($cmd, 'docker image inspect') ? $label : '', 0];
            },
            function (string $line): void { });
    }

    /**
     * FIX A: the Current cell stops naming the version the run replaced. The
     * image on the server now carries the new label, and one local inspect is
     * enough to read it — no network, no dockerupdate, no inventory walk.
     */
    public static function testTheVersionColumnCatchesUpFromTheImageLabel(): void {
        $state = self::tree('label');
        $u = self::updaterLabel($state, '1.22.0');
        $rows = ['dawarich' => self::container('dawarich',
            ['image' => 'freikin/dawarich:latest', 'installedVersion' => '1.21.0',
             'upstreamVersion' => '1.22.0', 'localDigest' => 'sha256:aaaa',
             'remoteDigest' => 'sha256:bbbb', 'releaseTs' => 123])];

        $out = $u->reconcileContainerRows($rows, ['dawarich']);

        T::eq('1.22.0', $out['dawarich']['installedVersion'],
            'the Current cell reads the image the pull left behind');
        T::eq('sha256:bbbb', $out['dawarich']['localDigest'],
            'and the digest pair is closed the same way');
        T::eq(123, $out['dawarich']['releaseTs'], 'with the age gauge still counting');
        T::eq(false, $out['dawarich']['available'], 'and nothing advertised');
    }

    /** A label that is not a version (`latest`) never becomes the Current cell. */
    public static function testANonVersionLabelIsIgnored(): void {
        $state = self::tree('label-bad');
        $u = self::updaterLabel($state, 'latest');
        $rows = ['ghost' => self::container('ghost',
            ['installedVersion' => '0.12.1', 'localDigest' => 'sha256:1111',
             'remoteDigest' => 'sha256:2222'])];

        $out = $u->reconcileContainerRows($rows, ['ghost']);

        T::eq('0.12.1', $out['ghost']['installedVersion'],
            'a word label is not a version, so the stored one stands');
        T::eq('sha256:2222', $out['ghost']['localDigest'],
            'the digest pair is still closed from the plane');
    }

    /**
     * An image that publishes no version label (firecrawl) is named from the
     * STORED tag map: the Current cell shows the release tag behind the digest
     * the pull installed, not the digest token it replaced. Cache only, so the
     * update path still makes no network call.
     */
    public static function testALabelLessImageIsNamedFromTheStoredMap(): void {
        $state = self::tree('label-less');
        $cache = new Changelog(['stateDir' => $state, 'cacheFile' => $state . '/cache.json']);
        $cache->cachePut('regmap:ghcr.io/acme/app', ['fetchedAt' => threeu_now_iso(),
            'ttlHours' => 168, 'map' => ['2.11.736' => 'sha256:2222']]);
        $fetched = 0;
        $reg = new Registry($cache, function () use (&$fetched) { $fetched++; return false; });
        $u = new Updater(['stateFile' => $state . '/state.json'],
            function (string $cmd): array {
                /* the image carries no version label at all */
                return [str_contains($cmd, 'docker image inspect') ? '<no value>' : '', 0];
            },
            function (string $line): void { },
            $reg);
        $rows = ['firecrawl' => self::container('firecrawl',
            ['image' => 'ghcr.io/acme/app:latest', 'installedVersion' => 'latest:3f95b7',
             'localDigest' => 'sha256:1111', 'remoteDigest' => 'sha256:2222'])];

        $out = $u->reconcileContainerRows($rows, ['firecrawl']);

        T::eq('2.11.736', $out['firecrawl']['installedVersion'],
            'the map names the tag behind the digest the server now runs');
        T::eq(0, $fetched, 'and the update path made no registry request');

        /* no stored map: the row keeps what it had, and still nothing is fetched */
        $state2 = self::tree('label-less-cold');
        $cold = new Registry(new Changelog(['stateDir' => $state2, 'cacheFile' => $state2 . '/cache.json']),
            function () use (&$fetched) { $fetched++; return false; });
        $u2 = new Updater(['stateFile' => $state2 . '/state.json'],
            function (string $cmd): array {
                return [str_contains($cmd, 'docker image inspect') ? '' : '', 0];
            },
            function (string $line): void { },
            $cold);
        $rows2 = ['firecrawl' => self::container('firecrawl',
            ['image' => 'ghcr.io/acme/app:latest', 'installedVersion' => 'latest:3f95b7',
             'localDigest' => 'sha256:1111', 'remoteDigest' => 'sha256:2222'])];
        $out2 = $u2->reconcileContainerRows($rows2, ['firecrawl']);
        T::eq('latest:3f95b7', $out2['firecrawl']['installedVersion'],
            'a cold cache leaves the stored value alone');
        T::eq(0, $fetched, 'and still makes no request');
    }
}
