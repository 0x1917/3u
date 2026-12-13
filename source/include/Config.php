<?php
/**
 * 3U — Settings: JSON on flash, merged over the shipped defaults, validated
 * and written atomically. A check run never writes it.
 */
final class Config {
    public const SCHEMA_VERSION = 1;

    private string $defaultsFile;
    private string $userFile;
    private ?array $userCache = null;
    private bool $userLoaded = false;

    /** Set when the flash settings are corrupt, so the caller can say defaults are in use. */
    public string $loadError = '';
    /** e.g. an unknown top-level key, kept as is. */
    public array $warnings = [];

    public function __construct(string $defaultsFile, string $userFile) {
        $this->defaultsFile = $defaultsFile;
        $this->userFile = $userFile;
    }

    public function defaults(): array {
        $d = threeu_json_read($this->defaultsFile);
        return is_array($d) ? $d : [];
    }

    private function user(): ?array {
        if ($this->userLoaded) return $this->userCache;
        $this->userLoaded = true;
        if (!is_file($this->userFile)) { $this->userCache = null; return null; }
        $raw = @file_get_contents($this->userFile);
        if ($raw === false) { $this->loadError = 'settings-unreadable'; return null; }
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            $this->loadError = 'settings-defaults-used';
            $this->userCache = null;
            return null;
        }
        $this->userCache = $data;
        return $data;
    }

    /** Defaults deep-merged under the user settings. */
    public function load(): array {
        $merged = self::merge($this->defaults(), $this->user() ?? []);
        $known = self::knownKeys();
        $this->warnings = [];
        foreach ($merged as $k => $_) {
            if (!in_array($k, $known, true)) {
                $this->warnings[] = "unknown key '$k' preserved";
            }
        }
        return $merged;
    }

    /** Recursive merge: user wins on scalars, lists are replaced, objects merged.
     *  An empty array over an object stays an object (JSON `{}` decodes to []). */
    public static function merge(array $defaults, array $user): array {
        foreach ($user as $k => $v) {
            if (array_key_exists($k, $defaults)
                && is_array($defaults[$k]) && is_array($v)
                && self::isAssoc($defaults[$k]) && ($v === [] || self::isAssoc($v))) {
                $defaults[$k] = self::merge($defaults[$k], $v);
            } else {
                $defaults[$k] = $v;
            }
        }
        return $defaults;
    }

    private static function isAssoc(array $a): bool {
        return !array_is_list($a);
    }

    private static function knownKeys(): array {
        return ['version', 'plugins', 'containers', 'schedule', 'autoUpdate',
                'notify', 'releaseAge', 'github', 'dockerhub'];
    }

    /** @return array{errors:array<string,string>,warnings:string[]} errors keyed by dotted field path */
    public static function validate(array $s): array {
        $e = []; $w = [];

        if (($s['version'] ?? null) !== self::SCHEMA_VERSION)
            $e['version'] = 'must be ' . self::SCHEMA_VERSION;

        foreach (['plugins', 'containers'] as $scope) {
            $cfg = $s[$scope] ?? [];
            if (!is_array($cfg)) { $e[$scope] = 'must be an object'; continue; }
            $list = $cfg['ignored'] ?? [];
            if (!is_array($list)) {
                $e["$scope.ignored"] = 'must be a list';
                continue;
            }
            foreach ($list as $id) {
                if (!is_string($id) || !Updater::validId($id)) {
                    $e["$scope.ignored"] = 'entries must match ^[A-Za-z0-9][A-Za-z0-9._-]*$';
                    break;
                }
            }
        }

        $preset = $s['schedule']['preset'] ?? null;
        if (!in_array($preset, ['hourly', 'daily', 'weekly', 'monthly', 'custom', 'off'], true))
            $e['schedule.preset'] = 'must be hourly, daily, weekly, monthly, custom or off';
        $cronRaw = $s['schedule']['cron'] ?? '';
        $cron = is_string($cronRaw) ? $cronRaw : '';
        if (!Cron::validateExpr($cron)) $e['schedule.cron'] = 'invalid expression';

        foreach (['plugins', 'containers', 'skipMajor'] as $f) {
            if (isset($s['autoUpdate'][$f]) && !is_bool($s['autoUpdate'][$f]))
                $e["autoUpdate.$f"] = 'must be boolean';
        }
        foreach (['enabled'] as $f) {
            if (isset($s['notify'][$f]) && !is_bool($s['notify'][$f]))
                $e["notify.$f"] = 'must be boolean';
        }
        $bitmask = $s['notify']['bitmask'] ?? null;
        if (!is_int($bitmask) || $bitmask < 0 || $bitmask > 7)
            $e['notify.bitmask'] = 'must be an integer 0-7';

        foreach (['pluginMinDays', 'imageMinDays'] as $key) {
            $minDays = $s['releaseAge'][$key] ?? null;
            if (!is_int($minDays) || $minDays < 0 || $minDays > 365)
                $e["releaseAge.$key"] = 'must be 0-365';
        }

        // credential sections: '' means none; only single-line strings. Docker Hub
        // authenticates as Basic username:token, so it takes a username too. The
        // GitHub section also holds the token's expiry reminder (percent of its
        // lifetime left, 1-50), an integer.
        $extraKeys = ['github' => ['remindPercent'], 'dockerhub' => []];
        foreach (['github', 'dockerhub'] as $tk) {
            $sec = $s[$tk] ?? [];
            if (!is_array($sec)) {
                $e[$tk] = 'must be an object';
                continue;
            }
            $fields = $tk === 'dockerhub' ? ['token', 'username'] : ['token'];
            foreach ($fields as $f) {
                if (!array_key_exists($f, $sec)) continue;
                $v = $sec[$f];
                if (!is_string($v)) $e["$tk.$f"] = 'must be a string';
                elseif (preg_match('/[\r\n\0]/', $v)) $e["$tk.$f"] = 'must be a single line';
            }
            foreach (array_keys($sec) as $sk) {
                if (!in_array($sk, $fields, true) && !in_array($sk, $extraKeys[$tk], true)) $e["$tk.$sk"] = 'unknown key';
            }
            if ($tk === 'github' && array_key_exists('remindPercent', $sec)) {
                $rp = $sec['remindPercent'];
                if (!is_int($rp) || $rp < 1 || $rp > 50) $e['github.remindPercent'] = 'must be 1-50';
            }
        }

        foreach (array_keys($s) as $k) {
            if (!in_array($k, self::knownKeys(), true)) $w[] = "unknown key '$k' preserved";
        }
        return ['errors' => $e, 'warnings' => $w];
    }

    /**
     * $settings with $id added to or removed from one scope's ignore list.
     * Pure and idempotent: the caller validates and saves.
     * @param string $type plugin|container
     */
    public static function withIgnored(array $settings, string $type, string $id, bool $ignored): array {
        $scope = $type === 'container' ? 'containers' : 'plugins';
        $current = array_values(array_filter((array)($settings[$scope]['ignored'] ?? []), 'is_string'));
        // no change: a repeated click keeps the stored order
        if ($ignored === in_array($id, $current, true)) return $settings;
        $list = array_values(array_filter($current, fn ($x) => $x !== $id));
        if ($ignored) $list[] = $id;
        $settings[$scope]['ignored'] = $list;
        return $settings;
    }

    /** Validate and atomically save. @return array{ok:bool,errors:array,warnings:array} */
    public function save(array $settings): array {
        /* Merge over the STORED settings first, so a partial payload cannot wipe a
           stored value (github.token) by omitting its section. */
        $settings = self::merge($this->load(), $settings);
        $v = self::validate($settings);
        if ($v['errors']) return ['ok' => false, 'errors' => $v['errors'], 'warnings' => $v['warnings']];
        $this->userCache = $settings;
        $this->userLoaded = true;
        $ok = threeu_json_write($this->userFile, $settings);
        if (!$ok) return ['ok' => false, 'errors' => ['_' => 'flash write failed'], 'warnings' => $v['warnings']];
        return ['ok' => true, 'errors' => [], 'warnings' => $v['warnings']];
    }
}
