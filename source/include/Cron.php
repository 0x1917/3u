<?php
/**
 * 3U — Scheduler. Pure expression validation plus the writer of
 * /boot/config/plugins/3u/3u.cron, through parse_cron_cfg when the OS has it,
 * else a direct write and update_cron.
 */
final class Cron {
    // presets fire on the hour, a schedule readable at a glance
    public const PRESETS = [
        'hourly'  => '0 * * * *',
        'daily'   => '0 3 * * *',
        'weekly'  => '0 3 * * 0',
        'monthly' => '0 3 1 * *',
    ];

    private string $cronFile;
    private string $runnerPath;
    /** @var ?callable exec recorder/injector: fn(string $cmd): void */
    private $executor;

    public function __construct(string $cronFile, ?string $runnerPath = null, ?callable $executor = null) {
        $this->cronFile = $cronFile;
        $this->runnerPath = $runnerPath ?? threeu_paths()['runner'];
        $this->executor = $executor;
    }

    /** Active cron expression for the saved schedule (preset map or custom), or
     *  null when the schedule is off or the expression is invalid. */
    public static function lineFor(array $settings): ?string {
        $preset = $settings['schedule']['preset'] ?? '';
        if (!is_string($preset)) return null;
        if ($preset === 'off') return null;   // schedule disabled: no cron line
        if (array_key_exists($preset, self::PRESETS)) return self::PRESETS[$preset];
        if ($preset === 'custom') {
            $expr = (string)($settings['schedule']['cron'] ?? '');
            return self::validateExpr($expr) ? $expr : null;
        }
        return null;
    }

    /** Whether the saved schedule is "off": 3U installs no cron line at all. */
    public static function isDisabled(array $settings): bool {
        return ($settings['schedule']['preset'] ?? '') === 'off';
    }

    /** Full job line: expression + runner path. The trailing `nchan` token
     *  lets an unattended run narrate to an open console pane. */
    public function jobLine(string $expr): string {
        return $expr . ' ' . $this->runnerPath . ' check --auto nchan >/dev/null 2>&1';
    }

    /** Returns null when the job is already installed, true when written, false on failure. */
    public function install(string $jobLine): ?bool {
        $current = is_file($this->cronFile) ? trim((string)@file_get_contents($this->cronFile)) : '';
        if ($current === $jobLine) return null;

        if (function_exists('parse_cron_cfg')) {
            parse_cron_cfg('3u', '3u', $jobLine . "\n");
            return true;
        }
        if (!threeu_atomic_write($this->cronFile, $jobLine . "\n")) return false;
        $this->exec(threeu_paths()['updateCron']);
        return true;
    }

    /** Remove the cron job. Returns null when already absent, true when removed, false on failure. */
    public function remove(): ?bool {
        if (!is_file($this->cronFile)) return null;
        if (function_exists('parse_cron_cfg')) {
            parse_cron_cfg('3u', '3u', '');
            return true;
        }
        if (!@unlink($this->cronFile)) return false;
        $this->exec(threeu_paths()['updateCron']);
        return true;
    }

    private function exec(string $cmd): void {
        if ($this->executor !== null) ($this->executor)($cmd);
        else @exec($cmd . ' 2>/dev/null');
    }

    /** A 5-field cron expression; lists, ranges, steps and month/day names allowed. */
    public static function validateExpr(string $expr): bool {
        $fields = preg_split('/\s+/', trim($expr));
        if (count($fields) !== 5) return false;
        $ranges = [[0, 59], [0, 23], [1, 31], [1, 12], [0, 7]];
        $names = [null, null, null,
            ['jan', 'feb', 'mar', 'apr', 'may', 'jun', 'jul', 'aug', 'sep', 'oct', 'nov', 'dec'],
            ['sun', 'mon', 'tue', 'wed', 'thu', 'fri', 'sat']];
        foreach ($fields as $i => $f) {
            if (!self::validField($f, $ranges[$i][0], $ranges[$i][1], $names[$i])) return false;
        }
        return true;
    }

    private static function validField(string $f, int $min, int $max, ?array $names): bool {
        if ($f === '') return false;
        foreach (explode(',', $f) as $part) {
            if ($part === '') return false;
            $step = 1;
            if (str_contains($part, '/')) {
                [$part, $stepStr] = explode('/', $part, 2);
                if ($stepStr === '' || !Cron::digits($stepStr) || (int)$stepStr < 1) return false;
                $step = (int)$stepStr;
                if ($step > $max) return false;
            }
            // a bare step (`/5`) has no base to step over: fieldValue('') refuses it
            if ($part === '*') continue;
            if (str_contains($part, '-')) {
                [$a, $b] = explode('-', $part, 2);
                $va = self::fieldValue($a, $min, $max, $names);
                $vb = self::fieldValue($b, $min, $max, $names);
                if ($va === null || $vb === null || $va > $vb) return false;
            } else {
                if (self::fieldValue($part, $min, $max, $names) === null) return false;
            }
        }
        return true;
    }

    /** Non-empty all-digits. */
    private static function digits(string $s): bool {
        return $s !== '' && preg_match('/^\d+$/', $s) === 1;
    }

    /** A cron token's value, or null when out of range or an unknown name. */
    private static function fieldValue(string $t, int $min, int $max, ?array $names): ?int {
        if ($t === '') return null;
        if (self::digits($t)) {
            $v = (int)$t;
            return ($v >= $min && $v <= $max) ? $v : null;
        }
        if ($names !== null) {
            $i = array_search(strtolower($t), $names, true);
            if ($i !== false) {
                $v = $i + ($min === 1 ? 1 : 0); // months are 1-based names, dow 0-based
                return ($v >= $min && $v <= $max) ? $v : null;
            }
        }
        return null;
    }
}
