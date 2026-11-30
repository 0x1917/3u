<?php
/**
 * 3U — The versions of installed image builds: `<host>/<repo>@<digest>` -> the version
 * that named it. A digest is one build, so a name recorded once stays true
 * after the publisher's tags move to newer builds, and a known name (or a
 * recent "nothing names it") spares the registry lookup on every check.
 *
 * In the RAM state dir like the other derived files; a clean shutdown saves it
 * to flash and boot restores it (event/stopping, 3u.plg), because a name from
 * an update cannot be recovered once its tags have moved. Written only when an
 * entry changes, and only into a directory that exists.
 */
final class ImageVersions {
    /** How long "nothing names this build" holds before the registry is asked again. */
    public const NONE_TTL = 7 * 86400;
    /** A name from the update that installed the build outranks a later lookup. */
    private const RANK = ['update' => 3, 'registry' => 2, 'revision' => 1];

    private string $file;
    private array $map;
    private bool $dirty = false;

    public function __construct(string $file) {
        $this->file = $file;
        $this->map = threeu_json_read($file) ?? [];
    }

    private static function key(string $image, string $digest): ?string {
        if ($image === '' || $digest === '') return null;
        [$host, $repo] = threeu_image_ref($image);
        return $repo === '' ? null : "{$host}/{$repo}@{$digest}";
    }

    /**
     * What is known about one installed build: a name, a fresh "nothing names
     * it" (hit with a null name), or nothing (no hit: ask the registry).
     * @return array{hit:bool,name:?string}
     */
    public function lookup(string $image, string $digest, int $now): array {
        $e = $this->map[self::key($image, $digest) ?? ''] ?? null;
        if (!is_array($e)) return ['hit' => false, 'name' => null];
        $name = isset($e['name']) && is_string($e['name']) && $e['name'] !== '' ? $e['name'] : null;
        if ($name !== null) return ['hit' => true, 'name' => $name];
        return ['hit' => $now - (int)($e['ts'] ?? 0) < self::NONE_TTL, 'name' => null];
    }

    /** Record a name (or null: nothing names it); a weaker source never replaces a stronger name. */
    public function remember(string $image, string $digest, ?string $name, string $how, int $now): void {
        $k = self::key($image, $digest);
        if ($k === null) return;
        $old = $this->map[$k] ?? null;
        if (is_array($old) && ($old['name'] ?? null) !== null) {
            if ($name === null) return;
            if ((self::RANK[$how] ?? 0) < (self::RANK[$old['how'] ?? ''] ?? 0)) return;
            if ($old['name'] === $name) return;
        }
        $this->map[$k] = ['name' => $name, 'how' => $how, 'ts' => $now];
        $this->dirty = true;
    }

    /** Keep only the builds still installed. @param array<int,array{0:string,1:string}> $installed [image, digest] pairs */
    public function keepOnly(array $installed): void {
        $keep = [];
        foreach ($installed as [$image, $digest]) {
            $k = self::key((string)$image, (string)$digest);
            if ($k !== null) $keep[$k] = true;
        }
        foreach (array_keys($this->map) as $k) {
            if (!isset($keep[$k])) { unset($this->map[$k]); $this->dirty = true; }
        }
    }

    public function save(): bool {
        if (!$this->dirty) return true;
        // never create the directory: off a real server (tests, CI) there is none to write
        if (!is_dir(dirname($this->file))) return false;
        $this->dirty = false;
        ksort($this->map);
        return threeu_state_write($this->file, $this->map);
    }
}
