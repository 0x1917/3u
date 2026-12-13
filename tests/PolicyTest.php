<?php
/** PolicyTest: the Policy::evaluate truth table. */
final class PolicyTest {
    private static function settings(array $over = []): array {
        $s = [
            'version' => 1,
            'plugins' => ['ignored' => []],
            'containers' => ['ignored' => []],
            'schedule' => ['preset' => 'daily', 'cron' => '37 3 * * *'],
            'autoUpdate' => ['plugins' => true, 'containers' => true],
            'notify' => ['onUpdatesFound' => true, 'onAutoUpdated' => true, 'onFailure' => true,
                         'bitmask' => 5],
            'releaseAge' => ['pluginMinDays' => 0, 'imageMinDays' => 0],
        ];
        foreach ($over as $k => $v) $s[$k] = array_merge(is_array($s[$k] ?? null) ? $s[$k] : [], $v);
        return $s;
    }

    /** An independent expectation model, written from the rules in docs/configuration.md. */
    private static function model(array $item, array $settings, int $now): array {
        // Each item type answers to its own minimum release age.
        $minDays = $settings['releaseAge'][$item['type'] === 'plugin' ? 'pluginMinDays' : 'imageMinDays'];
        $held = null; $ageDays = null;
        // The age rule measures the date the UI shows: the publish date when
        // there is one, else how long 3U has advertised the update.
        $date = $item['releaseTs'] ?? $item['firstSeenTs'] ?? null;
        if ($date !== null) {
            $ageDays = (int)floor(($now - $date) / 86400);
            if ($minDays > 0 && $ageDays < $minDays) $held = 'age';
        }
        /* The hold is an AUTO-UPDATE gate only: a young release is still an
           update on offer, so it stays flagged and out of the auto plan. */
        $flagged = $item['available'];
        $auto = $flagged && $held === null && $item['actionable']
            && $settings['autoUpdate'][$item['type'] === 'plugin' ? 'plugins' : 'containers'];
        return [$held, $ageDays, $flagged, $auto];
    }

    public static function testFullMatrix(): void {
        $now = gmmktime(12, 0, 0, 10, 12, 2026);
        $variants = [null, 'patch', 'minor', 'major'];
        $ages = [null, 2 * 86400, 7 * 86400, 14 * 86400, -1 * 86400]; // null, 2d, 7d exact, 14d, future
        $n = 0;
        foreach ([true, false] as $available) {
        foreach ($variants as $bump) {
        foreach ([0, 7] as $minDays) {
        foreach ($ages as $ageSecs) {
            $settings = self::settings([
                'releaseAge' => ['pluginMinDays' => $minDays, 'imageMinDays' => $minDays],
            ]);
            foreach ([['plugin', 'x.plg', true], ['container', 'xc', true],
                      ['container', 'xc', false]] as [$type, $id, $actionable]) {
                $item = ['type' => $type, 'id' => $id, 'available' => $available,
                         'scheme' => $bump !== null ? 'semver' : 'calver',
                         'bump' => $bump, 'releaseTs' => $ageSecs === null ? null : $now - $ageSecs,
                         'actionable' => $actionable];
                $got = Policy::evaluate($item, $settings, $now);
                [$held, $ageDays, $flagged, $auto] = self::model($item, $settings, $now);
                $ctx = json_encode([$available, $bump, $minDays,
                                    $ageSecs === null ? 'null' : (string)($ageSecs / 86400),
                                    $type, $actionable]);
                T::eq($held, $got['heldReason'], "heldReason $ctx");
                T::eq($ageDays, $got['ageDays'], "ageDays $ctx");
                T::eq($flagged, $got['flagged'], "flagged $ctx");
                T::eq($auto, $got['autoEligible'], "autoEligible $ctx (kill absent)");
                $n++;
            }
        }}}}
        T::eq(240, $n, "matrix exercised ({$n} cases)");
    }

    public static function testPinnedCells(): void {
        $now = gmmktime(12, 0, 0, 10, 12, 2026);
        $mk = fn ($releaseTs) => ['type' => 'plugin', 'id' => 'x.plg', 'available' => true,
                                  'scheme' => 'calver', 'releaseTs' => $releaseTs,
                                  'actionable' => true];
        // 2-day-old calver, plugin minDays 7 → held by age
        $r = Policy::evaluate($mk($now - 2 * 86400), self::settings(['releaseAge' => ['pluginMinDays' => 7]]), $now);
        T::eq('age', $r['heldReason'], '2d old + minDays 7 → held age');
        T::eq(true, $r['flagged'], 'a held update is still on offer');
        T::eq(false, $r['autoEligible'], 'a held update never enters the auto plan');
        T::eq(2, $r['ageDays'], 'ageDays 2');
        // exactly 7 days → NOT held (ageDays < minDays is false)
        $r = Policy::evaluate($mk($now - 7 * 86400),
            self::settings(['releaseAge' => ['pluginMinDays' => 7]]), $now);
        T::eq(null, $r['heldReason'], '7d exactly → not held');
        T::eq(true, $r['flagged'], '7d exactly → flagged');
        // future-dated (−1d) → held (safe default)
        $r = Policy::evaluate($mk($now + 86400),
            self::settings(['releaseAge' => ['pluginMinDays' => 7]]), $now);
        T::eq('age', $r['heldReason'], 'future-dated version → held');
        T::eq(-1, $r['ageDays'], 'future ageDays −1');
        // an item with no date and no first-seen stamp has nothing to measure
        $sv = ['type' => 'plugin', 'id' => 'x.plg', 'available' => true, 'scheme' => 'semver', 'releaseTs' => null, 'actionable' => true];
        $r = Policy::evaluate($sv, self::settings(['releaseAge' => ['pluginMinDays' => 7]]), $now);
        T::eq(null, $r['heldReason'], 'no date and no first-seen stamp → never held');
        T::eq(null, $r['ageDays'], 'no date and no first-seen stamp → no age');
        T::eq(true, $r['flagged'], 'an undated update with nothing to measure is not withheld');
        /* An UNDATED release is aged from the day 3U first advertised it —
           the same span the age column already shows. A row displaying "2d"
           must not pass a 7-day gate as if it were undated (the librespeed
           report: its registry host went unserved, the column fell back to
           the first-seen age, and the gate disagreed with the column). */
        $lib = ['type' => 'container', 'id' => 'librespeed', 'available' => true,
                'scheme' => 'digest', 'releaseTs' => null,
                'firstSeenTs' => $now - 2 * 86400, 'actionable' => true];
        $r = Policy::evaluate($lib, self::settings(['releaseAge' => ['imageMinDays' => 7]]), $now);
        T::eq('age', $r['heldReason'], 'an undated but advertised update is held on its first-seen age');
        T::eq(2, $r['ageDays'], 'and reports the same 2 days the column shows');
        T::eq(true, $r['flagged'], 'an undated but advertised hold is still an offer');
        T::eq(false, $r['autoEligible'], 'and the auto plan waits for it');
        $old = ['type' => 'container', 'id' => 'old', 'available' => true, 'scheme' => 'digest', 'releaseTs' => null, 'firstSeenTs' => $now - 9 * 86400,
                'actionable' => true];
        T::eq(null, Policy::evaluate($old, self::settings(['releaseAge' => ['imageMinDays' => 7]]), $now)['heldReason'],
            'once the first-seen age passes the minimum, the row is released');
        // minDays 0 disables age gating entirely
        $r = Policy::evaluate($mk($now - 2 * 86400), self::settings(), $now);
        T::eq(null, $r['heldReason'], 'minDays 0 → nothing held');
        // an item with neither date is never held, whatever its type
        $dg = ['type' => 'container', 'id' => 'xc', 'available' => true, 'scheme' => 'digest', 'releaseTs' => null, 'actionable' => true];
        $r = Policy::evaluate($dg, self::settings(['releaseAge' => ['pluginMinDays' => 7, 'imageMinDays' => 7]]), $now);
        T::eq(null, $r['heldReason'], 'undated, never advertised container is not held');
        T::eq(null, $r['ageDays'], 'undated container ageDays null (—)');
        T::eq(true, $r['flagged'], 'undated container flagged');
        // a publish date drives the age for any item (the container's own age holds it)
        $pin = ['type' => 'container', 'id' => 'xc', 'available' => false, 'scheme' => 'pinned', 'releaseTs' => $now - 3 * 86400, 'actionable' => false];
        $r = Policy::evaluate($pin, self::settings(['releaseAge' => ['imageMinDays' => 7]]), $now);
        T::eq('age', $r['heldReason'], 'young release held by age');
        T::eq(3, $r['ageDays'], 'ageDays from the publish date');
        // the version scheme never gates the flag
        $p = ['type' => 'plugin', 'id' => 'x.plg', 'available' => true, 'scheme' => 'semver', 'releaseTs' => $now - 30 * 86400, 'actionable' => true];
        T::eq(true, Policy::evaluate($p, self::settings(), $now)['flagged'],
            'a semver update is flagged like any other update');
        T::ok(!array_key_exists('levelPass', Policy::evaluate($p, self::settings(), $now)),
            'the policy reports no level gate at all');
    }

    /**
     * The minimum release age is per item type. One type's value
     * never decides the other's hold, and the type itself never invents one
     * (an undated item stays unheld whatever its type's value is).
     */
    public static function testReleaseAgeIsIndependentPerType(): void {
        $now = gmmktime(12, 0, 0, 10, 12, 2026);
        $item = fn (string $type, int $ageSecs) => ['type' => $type,
            'id' => $type === 'plugin' ? 'x.plg' : 'xc', 'available' => true,
            'scheme' => $type === 'plugin' ? 'calver' : 'digest',
            'releaseTs' => $now - $ageSecs, 'actionable' => true];

        // plugin age holds plugins only: the container is old enough (0 disables)
        $s = self::settings(['releaseAge' => ['pluginMinDays' => 7, 'imageMinDays' => 0]]);
        T::eq('age', Policy::evaluate($item('plugin', 2 * 86400), $s, $now)['heldReason'],
            'a young plugin is held by the plugin age');
        T::eq(null, Policy::evaluate($item('container', 2 * 86400), $s, $now)['heldReason'],
            'the same-age container passes: its own age is 0');

        // and the other way round
        $s = self::settings(['releaseAge' => ['pluginMinDays' => 0, 'imageMinDays' => 7]]);
        T::eq(null, Policy::evaluate($item('plugin', 2 * 86400), $s, $now)['heldReason'],
            'the young plugin passes: the container age does not reach it');
        T::eq('age', Policy::evaluate($item('container', 2 * 86400), $s, $now)['heldReason'],
            'the young container is held by the container age');

        // both set: each type answers to its own value
        $s = self::settings(['releaseAge' => ['pluginMinDays' => 7, 'imageMinDays' => 21]]);
        T::eq('age', Policy::evaluate($item('plugin', 3 * 86400), $s, $now)['heldReason'],
            'a 3d plugin is young for a 7d plugin age');
        T::eq(null, Policy::evaluate($item('plugin', 10 * 86400), $s, $now)['heldReason'],
            'a 10d plugin is old enough for a 7d plugin age');
        T::eq(null, Policy::evaluate($item('container', 30 * 86400), $s, $now)['heldReason'],
            'a 30d container is old enough for a 21d container age');
        T::eq('age', Policy::evaluate($item('container', 3 * 86400), $s, $now)['heldReason'],
            'a 3d container is held by the 21d container age');
    }

    public static function testContainerUnmanaged(): void {
        $now = time();
        $item = ['type' => 'container', 'id' => 'stacky', 'available' => true, 'scheme' => 'digest', 'releaseTs' => null, 'actionable' => false];
        $r = Policy::evaluate($item, self::settings(), $now);
        T::eq(false, $r['actionable'], 'unmanaged actionable=false');
        T::eq(false, $r['autoEligible'], 'unmanaged autoEligible=false');
        T::eq(true, $r['flagged'], 'unmanaged may still be flagged');
    }

    public static function testAutoUpdateGates(): void {
        $now = time();
        $item = ['type' => 'plugin', 'id' => 'x.plg', 'available' => true, 'scheme' => 'calver', 'releaseTs' => $now - 30 * 86400, 'actionable' => true];
        T::eq(true, Policy::evaluate($item, self::settings(), $now)['autoEligible'], 'auto-update on → auto-eligible');
        // per-type gates
        T::eq(false, Policy::evaluate($item, self::settings(['autoUpdate' => ['plugins' => false]]), $now)['autoEligible'], 'plugin gate off');
        $ct = ['type' => 'container', 'id' => 'xc', 'available' => true, 'scheme' => 'digest', 'releaseTs' => null, 'actionable' => true];
        T::eq(true, Policy::evaluate($ct, self::settings(), $now)['autoEligible'], 'container gate on → auto-eligible');
        T::eq(false, Policy::evaluate($ct, self::settings(['autoUpdate' => ['containers' => false]]), $now)['autoEligible'], 'container gate off');
        T::eq(false, Policy::evaluate($ct, self::settings(['autoUpdate' => ['plugins' => false, 'containers' => false]]), $now)['autoEligible'], 'both gates off');
    }

    /**
     * Ignore list (`ignored`): an ignored item is never flagged, so
     * it leaves the update list, the update-all set, the notifications and the
     * automatic phase — while the row keeps every version fact. Every item is
     * tracked by default; the ignore list is the only opt-out.
     */
    public static function testIgnoreSuppressesUpdateSurfaces(): void {
        $now = gmmktime(12, 0, 0, 10, 12, 2026);
        $ign = self::settings([
            'plugins' => ['ignored' => ['x.plg']],
            'containers' => ['ignored' => ['xc']],
        ]);
        $cases = [
            'plugin' => ['type' => 'plugin', 'id' => 'x.plg', 'available' => true,
                         'scheme' => 'calver', 'releaseTs' => $now - 30 * 86400,
                         'actionable' => true],
            'container' => ['type' => 'container', 'id' => 'xc', 'available' => true,
                            'scheme' => 'digest', 'releaseTs' => null,
                            'actionable' => true],
        ];
        foreach ($cases as $type => $item) {
            $r = Policy::evaluate($item, $ign, $now);
            T::eq(true, $r['ignored'], "$type: the ignore list is reported");
            T::eq(false, $r['flagged'], "$type: ignored ⇒ never flagged");
            T::eq(false, $r['autoEligible'], "$type: ignored ⇒ never auto-updated (gates on)");
            T::eq(null, $r['heldReason'], "$type: ignore is not a hold");
            T::eq(true, $r['actionable'], "$type: the row keeps its updatability fact");
            $plain = Policy::evaluate($item, self::settings(), $now);
            T::eq(false, $plain['ignored'], "$type: not ignored by default");
            T::eq(true, $plain['flagged'], "$type: the same item without the ignore list is flagged");
            T::eq(true, $plain['autoEligible'], "$type: and auto-eligible");
        }
        // the id lists are exact: a sibling id is unaffected
        $sibling = ['type' => 'plugin', 'id' => 'y.plg', 'available' => true, 'scheme' => 'calver', 'releaseTs' => $now - 30 * 86400, 'actionable' => true];
        T::eq(false, Policy::evaluate($sibling, $ign, $now)['ignored'], 'a sibling id is not ignored');
    }


    /** "Exclude major versions" holds a semver major bump out of the automatic phase only. */
    public static function testSkipMajorHoldsAMajorBump(): void {
        $now = 1_800_000_000;
        $item = fn (string $from, string $to, string $type = 'container') => ['type' => $type, 'id' => 'x',
            'available' => true, 'actionable' => true, 'installedVersion' => $from, 'upstreamVersion' => $to,
            'releaseTs' => $now - 30 * 86400];
        $on = self::settings(['autoUpdate' => ['skipMajor' => true]]);

        $r = Policy::evaluate($item('1.9.4', '2.0.0'), $on, $now);
        T::eq('major', $r['heldReason'], 'a major bump is held');
        T::eq(false, $r['autoEligible'], 'so the automatic phase skips it');
        T::eq(true, $r['flagged'], 'but it is still offered, notified, and manually applicable');
        T::eq('major', Policy::evaluate($item('v3.1.0', 'v4.0.0', 'plugin'), $on, $now)['heldReason'], 'a v prefix is still semver, plugins too');

        T::eq(null, Policy::evaluate($item('1.9.4', '1.10.0'), $on, $now)['heldReason'], 'a minor bump is not held');
        T::eq(null, Policy::evaluate($item('1.9.4', '1.9.5'), $on, $now)['heldReason'], 'nor a patch');
        T::eq(true, Policy::evaluate($item('1.9.4', '2.0.0'), self::settings(), $now)['autoEligible'], 'the toggle off: majors update as before');
        T::eq(null, Policy::evaluate($item('2026.10.01', '2027.01.01', 'plugin'), $on, $now)['heldReason'], 'CalVer has no major version');
        T::eq(null, Policy::evaluate($item('4521', '4522'), $on, $now)['heldReason'], 'a bare build number is not semver');
        T::eq(null, Policy::evaluate($item('latest:abc123', '2.0.0'), $on, $now)['heldReason'], 'an unnamed installed build cannot be compared');

        $young = $item('1.9.4', '2.0.0'); $young['releaseTs'] = $now - 86400;
        T::eq('age', Policy::evaluate($young, self::settings(['autoUpdate' => ['skipMajor' => true],
            'releaseAge' => ['imageMinDays' => 7]]), $now)['heldReason'], 'the age hold is reported first');
    }
}
