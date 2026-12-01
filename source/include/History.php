<?php
/**
 * 3U — The update history: one entry per item each update run touched,
 * newest first, in history.json on flash. It is a record, not derived state,
 * so it lives beside settings.json and survives a crash; a run writes it once.
 */
final class History {
    /** Entries kept; the oldest fall off. */
    public const MAX_ENTRIES = 500;

    private string $file;

    public function __construct(string $file) {
        $this->file = $file;
    }

    /** @return array<int,array> newest first */
    public function entries(): array {
        $list = threeu_json_read($this->file);
        return is_array($list) ? array_values(array_filter($list, 'is_array')) : [];
    }

    /**
     * Add this run's entries in front of the stored ones and cap the list.
     * Writes nothing for an empty run, and only into a directory that exists.
     * @param array<int,array> $entries
     */
    public function append(array $entries): bool {
        if ($entries === []) return true;
        if (!is_dir(dirname($this->file))) return false;
        $all = array_slice(array_merge(array_values($entries), $this->entries()), 0, self::MAX_ENTRIES);
        return threeu_json_write($this->file, $all);
    }

    /**
     * One run's entries: an updated or failed line per attempted item, with the
     * version it came from and the one it reached (or was going to). PURE.
     * @param array<string,string[]> $attemptedByType type => ids
     * @param array<string,array> $before type => id => state row, before the run
     * @param array<string,array> $after  type => id => state row, reconciled after it
     * @param string[] $updated
     * @param array<string,array{exit:int,reason:string}> $failures
     */
    public static function entriesFor(string $ts, string $mode, array $attemptedByType, array $before,
                                      array $after, array $updated, array $failures): array {
        $out = [];
        foreach ($attemptedByType as $type => $ids) {
            foreach ($ids as $id) {
                $id = (string)$id;
                $ok = in_array($id, $updated, true);
                $failed = isset($failures[$id]);
                if (!$ok && !$failed) continue; // already up to date: nothing happened
                $was = $before[$type][$id] ?? [];
                $now = $after[$type][$id] ?? [];
                $out[] = [
                    'ts' => $ts,
                    'trigger' => $mode === 'auto' ? 'auto' : 'manual',
                    'type' => $type,
                    'id' => $id,
                    'name' => (string)($was['name'] ?? $id),
                    'from' => self::str($was['installedVersion'] ?? null),
                    'to' => $ok
                        ? self::str($now['installedVersion'] ?? null) ?? self::str($was['upstreamVersion'] ?? null)
                        : self::str($was['upstreamVersion'] ?? null),
                    'result' => $ok ? 'updated' : 'failed',
                    'reason' => $failed ? (string)($failures[$id]['reason'] ?? '') : null,
                ];
            }
        }
        return $out;
    }

    private static function str($v): ?string {
        return is_string($v) && $v !== '' ? $v : null;
    }
}
