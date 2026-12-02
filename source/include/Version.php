<?php
/**
 * 3U — Version semantics. PURE: no I/O.
 *
 * Schemes: CalVer, then loose semver, then unknown. A Y.m.d with a 20xx year
 * and an invalid date is unknown, never semver. Only same-scheme pairs are
 * ordered: compare() falls back to strcmp for a mixed pair, and nothing may
 * derive an update or an age from that. See docs/architecture.md, "Version
 * schemes and the upstream release".
 */
final class Version {
    public const CALVER = 'calver';
    public const SEMVER = 'semver';
    public const UNKNOWN = 'unknown';

    private const SEMVER_RE = '/^v?(\d+)(?:\.(\d+))?(?:\.(\d+))?(?:-([0-9A-Za-z.-]+))?(?:\+[0-9A-Za-z.-]+)?$/';

    /* Looks like a version (`0.60.471.0`, `pg16`, `RELEASE.2026-08-06T00-00-00Z`):
       looser than parse(), for display only; every verdict still goes through parse(). */
    private const SHAPED_RE = '/^(?:v?\d+(?:\.\d+)*(?:-[0-9A-Za-z.-]+)?(?:\+[0-9A-Za-z.-]+)?|[A-Za-z][A-Za-z0-9]*[-_.]?v?\d+(?:\.\d+)*[A-Za-z0-9_.-]*)$/';

    public static function shaped(string $v): bool {
        return preg_match(self::SHAPED_RE, trim($v)) === 1;
    }

    /** A label set naming one of these as its title describes the base image, not the app. */
    private const BASE_IMAGES = ['ubuntu', 'debian', 'alpine', 'centos', 'fedora',
                                 'rocky', 'almalinux', 'archlinux', 'opensuse', 'suse',
                                 'oraclelinux', 'amazonlinux', 'photon', 'busybox',
                                 'distroless', 'scratch'];

    /**
     * The image's own version from its labels, or null when they belong to the
     * base image (the title, else ref.name, names another distro). $repo is the
     * image's own name, so the distro image itself keeps its answer.
     */
    public static function ownVersion(?string $version, ?string $title, ?string $repo = null,
                                      ?string $refName = null): ?string {
        $name = trim((string)$title) !== '' ? (string)$title : (string)$refName;
        $t = strtolower(trim($name));
        if ($t !== '') {
            $tokens = preg_split('/[^a-z0-9]+/', $t, -1, PREG_SPLIT_NO_EMPTY) ?: [];
            $self = strtolower(trim((string)$repo));
            foreach ($tokens as $tok) {
                if (in_array($tok, self::BASE_IMAGES, true) && $tok !== $self) return null;
            }
        }
        return self::labelVersion($version);
    }

    /** Channel and pre-release words: a tag with one is not a stable release. */
    private const PRE_WORDS = ['alpha', 'beta', 'rc', 'pre', 'preview', 'dev',
                               'develop', 'developing', 'nightly', 'snapshot',
                               'canary', 'edge', 'testing', 'unstable', 'experimental'];

    /**
     * What a tag names, so spellings of one build compare equal
     * (`version-4.0.20.3014` and `4.0.20.3014-ls2` share `4.0.20.3014`).
     * @return array{channel:?string, core:?string, prerelease:bool}
     */
    public static function tagIdentity(string $tag): array {
        $t = strtolower(trim($tag));
        $t = preg_replace('#^refs/tags/#', '', $t);
        $t = preg_replace('/^(?:version|release|ver|rel)[-_.]?/', '', $t);
        $channel = null;
        $prerelease = false;
        $tokens = preg_split('/[^a-z0-9]+/', $t, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        foreach ($tokens as $i => $tok) {
            // `rc1`, `beta2`: drop the counter before matching the word
            $word = preg_replace('/\d+$/', '', $tok);
            if (in_array($word, self::PRE_WORDS, true)) {
                $prerelease = true;
                if ($i === 0 || $channel === null) $channel = $word;
            }
        }
        $core = null;
        if (preg_match('/\d+(?:\.\d+)+/', $t, $m) === 1) $core = $m[0];
        elseif (preg_match('/\d+/', $t, $m) === 1) $core = $m[0];
        return ['channel' => $channel, 'core' => $core, 'prerelease' => $prerelease];
    }

    /**
     * The build counters after a tag's core (`0.13.0-r4-nginx` -> ['4'],
     * `6.4.4.10685-ls325` -> ['325'], `2.0.0+build.5` -> ['5']). Only a segment
     * shaped like a counter counts: a variant's own digits (`amd64`,
     * `alpine3.19`) name no build.
     */
    public static function suffixNumbers(string $tag): array {
        $core = self::tagIdentity($tag)['core'];
        if ($core === null) return [];
        $t = strtolower(trim($tag));
        $at = strpos($t, $core);
        if ($at === false) return [];
        $out = [];
        foreach (preg_split('/[-+_~]/', substr($t, $at + strlen($core)), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $seg) {
            if (preg_match('/^(?:r|rev|ls|b|build|p|patch|u)?\.?(\d+)$/', $seg, $m) === 1) $out[] = $m[1];
        }
        return $out;
    }

    public static function stableTag(string $tag): bool {
        $id = self::tagIdentity($tag);
        return $id['core'] !== null && !$id['prerelease'];
    }

    /**
     * How much a string names a version, to choose between tags on one digest:
     * 3 semver, 2 calver, 1 shaped with a dot, 0 shaped without (a build stamp
     * like `sha-6f5d2f6` must lose to `0.9.73`).
     */
    public static function rank(string $v): int {
        $s = trim($v);
        if (!self::shaped($s)) return 0;
        $scheme = self::parse($s)['scheme'];
        if ($scheme === self::SEMVER) return 3;
        if ($scheme === self::CALVER) return 2;
        return preg_match('/\d+\.\d+/', $s) === 1 ? 1 : 0;
    }

    /** A release, not a line pointer: `6` and `18` float like `latest`, a release has a dot. */
    public static function releaseTag(string $v): bool {
        $s = trim($v);
        if (!self::rank($s)) return false;
        if (preg_match('/^v?(\d+)(?![.\d])/', $s, $m) === 1 && strlen($m[1]) <= 2) return false;
        return true;
    }

    /** The number of numeric fields a tag names (`6.4.4.10685-ls325` -> 4). */
    public static function specificity(string $v): int {
        $core = (string)(self::tagIdentity($v)['core'] ?? '');
        if ($core === '') return 0;
        return count(explode('.', $core));
    }

    /** Exactly X.Y.Z with no suffix (`6.3.0`, `v6.3.0`). */
    public static function canonical(string $v): bool {
        $p = self::parse(trim($v));
        return $p['scheme'] === self::SEMVER && $p['pre'] === null
            && self::specificity($v) === 3;
    }

    /** The X.Y.Z prefix of a longer identity (`6.4.4.10685-ls325` -> `6.4.4`), or null. */
    public static function prefix3(string $v): ?string {
        $core = (string)(self::tagIdentity($v)['core'] ?? '');
        if ($core === '') return null;
        $f = explode('.', $core);
        if (count($f) <= 3) return null;
        return implode('.', array_slice($f, 0, 3));
    }

    /** Same release at the precision both share (`6.4.4` and `6.4.4.10685-ls325`). */
    public static function sameRelease(string $a, string $b): bool {
        $ca = self::tagIdentity($a)['core'];
        $cb = self::tagIdentity($b)['core'];
        if ($ca === null || $cb === null) return trim($a) === trim($b);
        $fa = explode('.', $ca); $fb = explode('.', $cb);
        $n = min(count($fa), count($fb));
        if ($n === 0) return false;
        for ($i = 0; $i < $n; $i++) if ((int)$fa[$i] !== (int)$fb[$i]) return false;
        return true;
    }

    /**
     * The version a label declares, or null. A full image ref keeps its tag part
     * (`vllm/vllm-openai:v0.33.0`); anything not version-shaped is no answer.
     */
    public static function labelVersion(?string $label): ?string {
        $s = trim((string)$label);
        if ($s === '') return null;
        if (str_contains($s, '/') && str_contains($s, ':')) {
            $s = substr($s, strrpos($s, ':') + 1);
        }
        // a long hex run is a commit id, not a version
        if (preg_match('/^v?[0-9a-f]{12,}$/i', $s) === 1) return null;
        return self::shaped($s) ? $s : null;
    }

    /**
     * @return array{scheme:string,display:string,major:?int,minor:?int,patch:?int,
     *               pre:?string,y:?int,m:?int,d:?int}
     */
    public static function parse(string $v): array {
        $v = trim($v);
        $base = ['scheme' => self::UNKNOWN, 'display' => $v,
                 'major' => null, 'minor' => null, 'patch' => null, 'pre' => null,
                 'y' => null, 'm' => null, 'd' => null];
        if ($v === '') return $base;

        $norm = self::calverNormalize($v);
        if ($norm !== null) {
            [$y, $m, $d] = $norm;
            $base['scheme'] = self::CALVER;
            $base['y'] = $y; $base['m'] = $m; $base['d'] = $d;
            return $base;
        }
        // CalVer-shaped but an invalid date: unknown
        if (self::looksCalver($v)) return $base;

        if (preg_match(self::SEMVER_RE, $v, $mm)) {
            $base['scheme'] = self::SEMVER;
            $base['major'] = (int)$mm[1];
            $base['minor'] = isset($mm[2]) ? (int)$mm[2] : 0;
            $base['patch'] = isset($mm[3]) ? (int)$mm[3] : 0;
            $base['pre']   = $mm[4] ?? null;
        }
        return $base;
    }

    /** CA-compatible: at most 3 parts, non-[0-9.] stripped, a valid 20xx Y.m.d. Returns [y,m,d]|null. */
    private static function calverNormalize(string $v): ?array {
        $parts = explode('.', $v);
        if (count($parts) > 3) $parts = array_slice($parts, 0, 3);
        $joined = implode('.', $parts);
        $clean  = preg_replace('/[^0-9.]/', '', $joined);
        $fields = explode('.', (string)$clean);
        if (count($fields) !== 3) return null;
        foreach ($fields as $f) if ($f === '' || !self::digits($f)) return null;
        [$y, $m, $d] = array_map('intval', $fields);
        if ($y < 2000 || $y > 2099) return null;
        if (!checkdate($m, $d, $y)) return null;
        return [$y, $m, $d];
    }

    /** Non-empty all-digits (the dev PHP has no ctype). */
    private static function digits(string $s): bool {
        return $s !== '' && preg_match('/^\d+$/', $s) === 1;
    }

    /** Y.m.d shape with a 4-digit 20xx year. */
    private static function looksCalver(string $v): bool {
        $parts = explode('.', preg_replace('/[^0-9.]/', '', $v) ?? $v);
        if (count($parts) !== 3) return false;
        [$y, $m, $d] = $parts;
        if (!self::digits($y) || strlen($y) !== 4) return false;
        if (!self::digits($m) || !self::digits($d)) return false;
        $y = (int)$y;
        return $y >= 2000 && $y <= 2099;
    }

    /** UTC midnight of a CalVer date. */
    public static function calverTs(array $parsed): ?int {
        if ($parsed['scheme'] !== self::CALVER) return null;
        return gmmktime(0, 0, 0, $parsed['m'], $parsed['d'], $parsed['y']);
    }

    /** -1, 0 or 1: semver precedence, CalVer by date, else strcmp (no verdict across schemes). */
    public static function compare(string $a, string $b): int {
        if ($a === $b) return 0;
        $pa = self::parse($a); $pb = self::parse($b);
        if ($pa['scheme'] === self::SEMVER && $pb['scheme'] === self::SEMVER)
            return self::cmpSemver($pa, $pb);
        if ($pa['scheme'] === self::CALVER && $pb['scheme'] === self::CALVER) {
            foreach (['y', 'm', 'd'] as $f) {
                if ($pa[$f] !== $pb[$f]) return $pa[$f] < $pb[$f] ? -1 : 1;
            }
            // same date: a build counter (`2026.09.21.2`) or a letter bump (`2026.09.21a`) is
            // a new release, zero padding is not; the counter counts as a number (.10 > .9)
            $ca = self::counter($a); $cb = self::counter($b);
            if ($ca !== $cb) return $ca < $cb ? -1 : 1;
            $sa = self::alphaSuffix($a); $sb = self::alphaSuffix($b);
            return $sa === $sb ? 0 : self::sign(strcmp($sa, $sb));
        }
        return self::sign(strcmp($a, $b));
    }

    /** The fourth numeric field of a CalVer version (`2026.09.21.2` -> 2), else 0. */
    private static function counter(string $v): int {
        return preg_match('/^\D*\d{4}\.\d{1,2}\.\d{1,2}\.(\d+)/', $v, $m) ? (int)$m[1] : 0;
    }

    private static function alphaSuffix(string $v): string {
        return (string)preg_replace('/[0-9.]/', '', $v);
    }

    private static function cmpSemver(array $a, array $b): int {
        foreach (['major', 'minor', 'patch'] as $f) {
            if ($a[$f] !== $b[$f]) return $a[$f] < $b[$f] ? -1 : 1;
        }
        $ap = $a['pre']; $bp = $b['pre'];
        if ($ap === null && $bp === null) return 0;
        if ($ap === null) return 1;              // release > pre-release
        if ($bp === null) return -1;
        $ai = explode('.', $ap); $bi = explode('.', $bp);
        $n = min(count($ai), count($bi));
        for ($i = 0; $i < $n; $i++) {
            $x = $ai[$i]; $y = $bi[$i];
            $xn = self::digits($x); $yn = self::digits($y);
            if ($xn && $yn) { if ((int)$x !== (int)$y) return (int)$x < (int)$y ? -1 : 1; }
            elseif ($xn) return -1;              // numeric < alphanumeric
            elseif ($yn) return 1;
            else { $c = strcmp($x, $y); if ($c !== 0) return self::sign($c); }
        }
        return count($ai) === count($bi) ? 0 : (count($ai) > count($bi) ? 1 : -1);
    }

    private static function sign(int $n): int { return $n < 0 ? -1 : ($n > 0 ? 1 : 0); }

    /** Rolling words; longer first, so `develop` matches before `dev`. */
    private const ROLLING_WORDS = 'latest|stable|unstable|main|master|edge|develop|dev'
        . '|nightly|beta|alpha|release|current|rolling|lts|canary|testing|next|cuda|core';

    /**
     * A release line, not a release: a bare major or major.minor (`17`, `v17`,
     * `17.0`) that moves to each new release in it. A suffix (`8-alpine`) or a
     * third field (`17.0.2`) names one build.
     */
    public static function lineTag(?string $tag): bool {
        return preg_match('/^v?\d+(?:\.\d+)?$/i', trim((string)$tag)) === 1;
    }

    /**
     * Version text makes a tag pinned (`0.60.471.0`, `v1.0.0-dev`, `8-alpine`),
     * except a release line (`17`), which moves like `latest`; otherwise a
     * rolling word makes it mutable (`latest`, `stable-tensorrt`). An empty tag
     * is Unraid's implicit `latest`.
     */
    public static function mutableTag(?string $tag): bool {
        $t = strtolower(trim((string)$tag));
        if ($t === '') return true;
        if (self::lineTag($t)) return true;
        if (self::parse($t)['scheme'] !== self::UNKNOWN) return false;
        if (preg_match('/\d+(?:\.\d+)+|\d{4}-\d{2}-\d{2}/', $t)) return false;
        return preg_match('/(?:^|[^a-z0-9])(' . self::ROLLING_WORDS . ')(?:[^a-z0-9]|$)/', $t) === 1;
    }
}
