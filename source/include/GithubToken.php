<?php
/**
 * 3U — What GitHub says about the saved GitHub token: whether it works, when it
 * expires, which classic scopes it carries, and the one-time reminders. GitHub
 * answers all of it in the headers of /rate_limit, which spends no rate limit.
 * The token value is never written here: the status file (github-token.json,
 * RAM, kept across a clean reboot by event/stopping) names a token by a short
 * SHA-256 fingerprint only.
 */
final class GithubToken {
    public const PROBE_URL = 'https://api.github.com/rate_limit';
    public const DEFAULT_REMIND_PERCENT = 10;
    /** A reminder never comes later than a day before the end. */
    public const MIN_REMIND_SECONDS = 86400;
    /** An expiry this close to GitHub's own clock is not believed: GitHub has sent
     *  the request time in place of a fine-grained token's expiry. */
    private const SUSPECT_SECONDS = 300;
    /** Where to change the token, for the log, the notices and the help text. */
    public const WHERE = 'Settings > User Utilities > 3U > API Tokens';
    public const SCOPE_FIX = '3U needs none of these; a classic token with no scopes ticked is enough.';
    /** Why a token with no permissions should still expire. */
    public const NEVER_ADVICE = 'Consider a token with an expiry, even with no permissions: it is stored in plain text '
        . "on the flash device and flash backups (Unraid Connect's too) copy it; whoever holds it uses GitHub's API "
        . 'as you, on your 5,000-an-hour limit. An expiry makes a forgotten copy stop working by itself.';

    /** Classic scopes with a reach worth a warning, in the words of GitHub's scopes page. */
    private const SCOPE_NOTES = [
        'repo' => 'read and write access to all your repositories, private ones included',
        'public_repo' => 'write access to your public repositories',
        'delete_repo' => 'can delete repositories you administer',
        'workflow' => 'can change GitHub Actions workflow files',
    ];

    private string $file;
    /** @var ?callable fn(string $url, array $headers, int $timeout, int $maxBytes) test seam */
    private $transport;

    public function __construct(array $paths, ?callable $transport = null) {
        $this->file = $paths['tokenStatusFile'] ?? ($paths['stateDir'] . '/github-token.json');
        $this->transport = $transport;
    }

    // Pure bits

    /** The first 12 hex digits of the token's SHA-256: tells tokens apart, cannot be used as one. PURE. */
    public static function fingerprint(string $token): string {
        return substr(hash('sha256', $token), 0, 12);
    }

    /**
     * The GitHub-Authentication-Token-Expiration header as a Unix time. Classic
     * tokens send `2027-03-10 18:09:44 UTC`, fine-grained ones an offset
     * (`+0100`). Null when absent or not in either shape. PURE.
     */
    public static function parseExpiry(?string $header): ?int {
        $h = trim((string)$header);
        if (preg_match('/^(\d{4}-\d{2}-\d{2}) (\d{2}:\d{2}:\d{2}) (UTC|[+-]\d{4})$/', $h, $m) !== 1) return null;
        $tz = $m[3] === 'UTC' ? '+0000' : $m[3];
        $d = DateTimeImmutable::createFromFormat('Y-m-d H:i:s O', "{$m[1]} {$m[2]} {$tz}");
        $err = DateTimeImmutable::getLastErrors();
        if ($d === false || (is_array($err) && ($err['warning_count'] > 0 || $err['error_count'] > 0))) return null;
        return $d->getTimestamp();
    }

    /**
     * X-OAuth-Scopes as a list; null when GitHub sent no such header (a
     * fine-grained token has permissions, not scopes), [] when it is empty (a
     * classic token with nothing ticked). PURE.
     */
    public static function parseScopes(?string $header): ?array {
        if ($header === null) return null;
        $out = [];
        foreach (explode(',', $header) as $s) {
            $s = strtolower(trim($s));
            if ($s !== '' && preg_match('/^[a-z0-9_:]+$/', $s) === 1) $out[] = $s;
        }
        return array_values(array_unique($out));
    }

    /** One line per scope 3U does not need, with what it allows. PURE. */
    public static function scopeWarnings(?array $scopes): array {
        $out = [];
        foreach ($scopes ?? [] as $s) {
            if (isset(self::SCOPE_NOTES[$s])) {
                $note = self::SCOPE_NOTES[$s];
            } elseif (str_starts_with($s, 'admin:')) {
                $note = 'full control of ' . substr($s, 6) . ' (read, write and delete)';
            } else {
                $note = 'more access than reading public release notes needs';
            }
            $out[] = "{$s}: {$note}";
        }
        return $out;
    }

    /**
     * What one /rate_limit answer says about the token. $res is threeu_fetch's
     * result (false: no answer). PURE.
     * @return array{result:string,code:int,limit:?int,expiry:string,expires:?int,scopes:?array,checkedAt:int}
     */
    public static function fromProbe($res, int $now): array {
        $out = ['result' => 'unreachable', 'code' => 0, 'limit' => null, 'expiry' => 'unknown',
                'expires' => null, 'scopes' => null, 'checkedAt' => $now];
        if (!is_array($res)) return $out;
        $code = (int)($res['code'] ?? 0);
        $out['code'] = $code;
        // 401 is GitHub's answer to an expired, revoked or mistyped token
        if ($code === 401) { $out['result'] = 'rejected'; return $out; }
        if ($code !== 200) { $out['result'] = 'error'; return $out; }
        $out['result'] = 'ok';
        $h = is_array($res['headers'] ?? null) ? $res['headers'] : [];
        $data = json_decode((string)($res['body'] ?? ''), true);
        $limit = is_array($data) ? ($data['resources']['core']['limit'] ?? null) : null;
        $out['limit'] = is_int($limit) ? $limit : null;
        $out['scopes'] = self::parseScopes(isset($h['x-oauth-scopes']) ? (string)$h['x-oauth-scopes'] : null);
        if (!array_key_exists('github-authentication-token-expiration', $h)) {
            // GitHub sends the header only for a token that expires
            $out['expiry'] = 'never';
            return $out;
        }
        $exp = self::parseExpiry((string)$h['github-authentication-token-expiration']);
        $date = isset($h['date']) ? strtotime((string)$h['date']) : false;
        $clock = $date !== false ? $date : $now;
        if ($exp !== null && $exp - $clock > self::SUSPECT_SECONDS) {
            $out['expiry'] = 'date';
            $out['expires'] = $exp;
        }
        return $out;
    }

    /** The reminder percent from settings, clamped to 1-50. PURE. */
    public static function remindPercent(array $settings): int {
        $p = $settings['github']['remindPercent'] ?? self::DEFAULT_REMIND_PERCENT;
        return is_int($p) ? max(1, min(50, $p)) : self::DEFAULT_REMIND_PERCENT;
    }

    /**
     * When to remind: $percent of the lifetime (expiry minus save time) before
     * the end, and never later than a day before it. A fixed number of days would
     * come too late for a year-long token and too early for a week-long one. PURE.
     */
    public static function remindAt(int $savedAt, int $expires, int $percent): int {
        $life = max(0, $expires - $savedAt);
        $lead = max(self::MIN_REMIND_SECONDS, (int)round($life * $percent / 100));
        return $expires - $lead;
    }

    /** Whole days from $now to $ts, rounded down; 0 on the last day. PURE. */
    public static function daysLeft(int $ts, int $now): int {
        return intdiv(max(0, $ts - $now), 86400);
    }

    private static function expiryText(array $st, int $now): string {
        if (($st['expiry'] ?? '') === 'never') return 'never expires';
        if (($st['expiry'] ?? '') !== 'date' || !is_int($st['expires'] ?? null)) return 'expiry unknown';
        $d = self::daysLeft($st['expires'], $now);
        return 'expires ' . gmdate('Y-m-d', $st['expires'])
            . ' (' . ($d === 0 ? 'today' : 'in ' . $d . ' day' . ($d === 1 ? '' : 's')) . ')';
    }

    /**
     * What the page, the save answer and the self test show. state: ok, warn
     * (works, but expiring, never expiring or extra scopes), error (rejected or
     * expired), unknown (not checked yet or GitHub unreachable). PURE.
     * alert: the one line the 3U page banner shows when the token needs action, else null.
     * @return array{state:string,line:string,advice:string,alert:?string,scopeWarnings:string[],scopeFix:string,remind:bool,expires:?string,daysLeft:?int,remindDays:?int}
     */
    public static function view(?array $st, int $now, int $percent): array {
        $out = ['state' => 'unknown', 'line' => 'Not checked yet: the next check or a save asks GitHub.',
                'advice' => '', 'alert' => null, 'scopeWarnings' => [], 'scopeFix' => '', 'remind' => false,
                'expires' => null, 'daysLeft' => null, 'remindDays' => null];
        if ($st === null) return $out;
        $result = (string)($st['result'] ?? '');
        if ($result === 'rejected') {
            $out['state'] = 'error';
            $out['line'] = 'GitHub rejected this token (HTTP 401): it is mistyped, has expired or was revoked. '
                . 'Release notes are read without it until a new one is saved.';
            $out['alert'] = 'GitHub rejected the saved GitHub token (HTTP 401): it is mistyped, has expired or was revoked. '
                . 'Release notes are read without it.';
            return $out;
        }
        if ($result === 'unreachable' || $result === 'error') {
            $out['line'] = $result === 'error'
                ? 'GitHub answered HTTP ' . (int)($st['code'] ?? 0) . ' when asked about this token; the next check asks again.'
                : 'GitHub could not be reached to check this token; the next check asks again.';
            return $out;
        }
        if ($result !== 'ok') return $out;
        $limit = is_int($st['limit'] ?? null) ? number_format($st['limit']) . ' requests an hour' : 'authenticated';
        $out['state'] = 'ok';
        $out['line'] = 'Token works: ' . $limit . '; ' . self::expiryText($st, $now) . '.';
        if (($st['expiry'] ?? '') === 'never') {
            $out['state'] = 'warn';
            $out['advice'] = self::NEVER_ADVICE;
        } elseif (($st['expiry'] ?? '') === 'date' && is_int($st['expires'] ?? null)) {
            $out['expires'] = gmdate('Y-m-d', $st['expires']);
            $out['daysLeft'] = self::daysLeft($st['expires'], $now);
            $saved = is_int($st['savedAt'] ?? null) ? $st['savedAt'] : (int)($st['checkedAt'] ?? $now);
            $at = self::remindAt($saved, $st['expires'], $percent);
            $out['remindDays'] = (int)ceil(($st['expires'] - $at) / 86400);
            if ($now >= $st['expires']) {
                $out['state'] = 'error';
                $out['line'] = 'This token expired on ' . $out['expires'] . '. Release notes are read without it until a new one is saved.';
                $out['alert'] = 'The saved GitHub token expired on ' . $out['expires'] . '. Release notes are read without it.';
            } elseif ($now >= $at) {
                $out['state'] = 'warn';
                $out['remind'] = true;
                $out['alert'] = 'The saved GitHub token ' . self::expiryText($st, $now) . '.';
            }
        }
        $out['scopeWarnings'] = self::scopeWarnings($st['scopes'] ?? null);
        if ($out['scopeWarnings']) {
            $out['scopeFix'] = self::SCOPE_FIX;
            if ($out['state'] === 'ok') $out['state'] = 'warn';
        }
        return $out;
    }

    // The status file

    public function load(): ?array {
        $d = threeu_json_read($this->file);
        return is_array($d) ? $d : null;
    }

    public function clear(): void {
        if (is_file($this->file)) @unlink($this->file);
    }

    /** Read-modify-write under a lock: a Settings save and a check may record at the same time. */
    private function update(callable $fn): ?array {
        $dir = dirname($this->file);
        if (!is_dir($dir)) @mkdir($dir, 0755, true);
        $lh = @fopen($this->file . '.lock', 'c');
        if ($lh !== false) flock($lh, LOCK_EX);
        try {
            $st = $fn($this->load());
            if (is_array($st)) threeu_state_write($this->file, $st);
            return $st;
        } finally {
            if ($lh !== false) { flock($lh, LOCK_UN); fclose($lh); }
        }
    }

    /** GET /rate_limit with this token (threeu_fetch sends it to api.github.com only). */
    public function probe(string $token, int $timeout = 5) {
        return threeu_fetch(self::PROBE_URL, $timeout, 1048576, $token, $this->transport);
    }

    /**
     * Store one probe result for $token, asked at $now. A token not seen before
     * starts a new lifetime ($now) and new reminders; the same token keeps its
     * save time and what was already sent. No answer, or an answer that is no
     * verdict on the token (a 5xx), keeps the last known answer, so a GitHub
     * outage does not erase the expiry the reminder counts from, and neither
     * does an answer whose expiry cannot be trusted. A status another token got
     * after $tokenReadAt (when the caller read its token; default $now) is newer
     * than this answer and stays: a check or save still on the old token does not
     * undo a new token's status. For the same token, an answer recorded after
     * this probe began stays too. Returns the stored status, or null when this
     * answer was dropped.
     */
    public function record(string $token, array $probe, int $now, ?int $tokenReadAt = null): ?array {
        $fp = self::fingerprint($token);
        return $this->update(function (?array $st) use ($fp, $probe, $now, $tokenReadAt) {
            if ($st !== null && ($st['fingerprint'] ?? '') !== $fp) {
                if ((int)($st['checkedAt'] ?? 0) > ($tokenReadAt ?? $now)) return null;
                $st = null;
            }
            if ($st !== null && (int)($st['checkedAt'] ?? 0) > $now) return null;
            $st ??= ['fingerprint' => $fp, 'savedAt' => $now, 'remindedFor' => null, 'rejectNotified' => null];
            if (in_array($probe['result'], ['unreachable', 'error'], true) && isset($st['result'])) {
                $st['lastAttempt'] = $now;
                return $st;
            }
            // a works-answer whose expiry is unknown (fromProbe's request-time value) keeps a known date
            if ($probe['result'] === 'ok' && ($probe['expiry'] ?? '') === 'unknown'
                && ($st['expiry'] ?? '') === 'date' && is_int($st['expires'] ?? null)) {
                $probe = ['expiry' => 'date', 'expires' => $st['expires']] + $probe;
            }
            return array_merge($st, $probe);
        });
    }

    /**
     * A 401 seen on another request (a release-notes read): the same verdict as a
     * probe's. A read that started with an older token, while a new one was saved,
     * leaves the new token's status alone; the check and the merge share one lock.
     */
    public function recordRejected(string $token, int $now): ?array {
        $fp = self::fingerprint($token);
        $probe = ['result' => 'rejected', 'code' => 401, 'limit' => null,
                  'expiry' => 'unknown', 'expires' => null, 'scopes' => null, 'checkedAt' => $now];
        return $this->update(function (?array $st) use ($fp, $probe, $now) {
            if ($st !== null && ($st['fingerprint'] ?? '') !== $fp) return null;
            $st ??= ['fingerprint' => $fp, 'savedAt' => $now, 'remindedFor' => null, 'rejectNotified' => null];
            return array_merge($st, $probe);
        });
    }

    /** The stored status when it belongs to $token, else null (not checked yet). */
    public function loadFor(string $token): ?array {
        $st = $this->load();
        return $st !== null && ($st['fingerprint'] ?? '') === self::fingerprint($token) ? $st : null;
    }

    /** The Settings page showed this token's rejection: the check sends no notice for it. */
    public function markRejectionShown(string $token): void {
        $fp = self::fingerprint($token);
        $this->update(fn (?array $s) => is_array($s) && ($s['fingerprint'] ?? '') === $fp
            && ($s['result'] ?? '') === 'rejected' ? ['rejectNotified' => $fp] + $s : $s);
    }

    /**
     * The one-time notices: a rejected token once per token, an expiry reminder
     * once per token and expiry date. Only a delivered notice is remembered, so a
     * failed send is tried again on the next check. Returns what was sent.
     */
    public function notifyDue(string $token, Notify $notify, array $settings, int $now): ?string {
        $st = $this->load();
        $fp = self::fingerprint($token);
        if ($st === null || ($st['fingerprint'] ?? '') !== $fp) return null;
        if (empty($settings['notify']['enabled'] ?? false)) return null;
        $v = self::view($st, $now, self::remindPercent($settings));
        if (($st['result'] ?? '') === 'rejected') {
            if (($st['rejectNotified'] ?? null) === $fp) return null;
            if ($notify->tokenRejected() !== 0) return null;
            $this->update(fn (?array $s) => is_array($s) ? ['rejectNotified' => $fp] + $s : $s);
            return 'rejected';
        }
        if (!$v['remind'] || !is_int($st['expires'] ?? null)) return null;
        $key = $fp . '|' . $st['expires'];
        if (($st['remindedFor'] ?? null) === $key) return null;
        if ($notify->tokenExpiring((string)$v['expires'], (int)$v['daysLeft']) !== 0) return null;
        $this->update(fn (?array $s) => is_array($s) ? ['remindedFor' => $key] + $s : $s);
        return 'expiring';
    }
}
