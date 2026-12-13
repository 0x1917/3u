<?php
/**
 * 3U — Policy matrix. PURE: no I/O.
 *
 * The one decision table for GUI rows, notifications and auto-update. The
 * derived flags are computed live, so a settings change applies at once.
 */
final class Policy {
    /**
     * @param array $item type, id, available, releaseTs (null = unknown), actionable,
     *                    installedVersion, upstreamVersion
     * heldReason: 'age' (younger than the minimum release age) or 'major' (a semver
     * major bump while autoUpdate.skipMajor is on). Either holds only the automatic
     * phase: the update is still flagged, notified, and manually applicable.
     * @return array{flagged:bool,ignored:bool,heldReason:?string,
     *               ageDays:?int,actionable:bool,autoEligible:bool}
     */
    public static function evaluate(array $item, array $settings, int $nowTs): array {
        $type = ($item['type'] ?? '') === 'container' ? 'container' : 'plugin';
        $id = (string)($item['id'] ?? '');
        $available = (bool)($item['available'] ?? false);
        $actionable = (bool)($item['actionable'] ?? true);

        $scope = $settings[$type === 'plugin' ? 'plugins' : 'containers'] ?? [];
        $ignored = self::ignored($id, $scope);

        [$heldReason, $ageDays] = self::releaseAge($item, $settings, $nowTs);
        // "Exclude major versions": a semver major bump waits for a manual update
        if ($heldReason === null && !empty($settings['autoUpdate']['skipMajor'])
                && self::majorBump($item['installedVersion'] ?? null, $item['upstreamVersion'] ?? null))
            $heldReason = 'major';

        // the age hold gates the automatic phase only: a held release is still offered
        $flagged = $available && !$ignored;

        $autoCfg = $settings['autoUpdate'] ?? [];
        $autoEligible = $flagged && $actionable && $heldReason === null
            && !empty($autoCfg[$type === 'plugin' ? 'plugins' : 'containers']);

        return [
            'flagged' => $flagged,
            'ignored' => $ignored,
            'heldReason' => $heldReason,
            'ageDays' => $ageDays,
            'actionable' => $actionable,
            'autoEligible' => $autoEligible,
        ];
    }

    /** Both versions are dotted semver and the upstream major is higher (1.9.4 -> 2.0.0,
     *  v3.1 -> v4.0). A bare number (a build counter such as 4521) never counts. */
    public static function majorBump(?string $installed, ?string $upstream): bool {
        if ($installed === null || $upstream === null) return false;
        if (!str_contains($installed, '.') || !str_contains($upstream, '.')) return false;
        $a = Version::parse($installed);
        $b = Version::parse($upstream);
        if ($a['scheme'] !== Version::SEMVER || $b['scheme'] !== Version::SEMVER) return false;
        return (int)$b['major'] > (int)$a['major'];
    }

    /** The ignore list is the only opt-out: an ignored item is never flagged. */
    public static function ignored(string $id, array $scope): bool {
        return in_array($id, (array)($scope['ignored'] ?? []), true);
    }

    /**
     * The release age and whether it holds the automatic update. The age is from
     * the publish date, else from firstSeenTs (the span the age column shows), so
     * the column and the decision measure the same thing.
     * @return array{0:?string,1:?int} heldReason, ageDays
     */
    private static function releaseAge(array $item, array $settings, int $nowTs): array {
        $isContainer = ($item['type'] ?? '') === 'container';
        $minDays = (int)($settings['releaseAge'][$isContainer ? 'imageMinDays' : 'pluginMinDays'] ?? 0);
        $releaseTs = $item['releaseTs'] ?? null;
        if ($releaseTs === null) $releaseTs = $item['firstSeenTs'] ?? null;

        if ($releaseTs === null) return [null, null];
        $ageDays = (int)floor(($nowTs - $releaseTs) / 86400);
        if ($minDays > 0 && $ageDays < $minDays) return ['age', $ageDays];
        return [null, $ageDays];
    }

}
