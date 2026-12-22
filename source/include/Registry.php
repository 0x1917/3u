<?php
/**
 * 3U — The registry upstream plane: a container row's upstream version and
 * build date come from the image config behind the row's own tag; GitHub never
 * feeds a version cell, and availability stays the digest comparison.
 *
 * Version order: 1. the row's tag when version-shaped; 2. the release tag that
 * shares the row's digest (reverse lookup); 3. the config's version label;
 * 4. the newest release tag with the same build date; else null.
 *
 * Anonymous pull tokens. Configs are cached digest-keyed (immutable), tag maps
 * once per repo (`regmap:`). A registry that does not answer leaves the row on
 * its digest, with no error.
 */
final class Registry {
    private const ACCEPT = 'Accept: application/vnd.oci.image.index.v1+json, '
        . 'application/vnd.docker.distribution.manifest.list.v2+json, '
        . 'application/vnd.oci.image.manifest.v1+json, '
        . 'application/vnd.docker.distribution.manifest.v2+json';
    private const CFG_TTL_DIGEST_H = 168;  // a digest's config is immutable
    private const ERR_TTL_H = 1;
    private const REV_SCAN_CAP = 100;      // per-tag manifest reads, non-Hub
    private const REV_PAGE_N = 100;        // tags asked for per tag-list page
    private const RETRY_PAUSE_US = 2000000; // one 429 retry, after 2 s
    private const SCAN_RETRY_CAP = 3;      // 429 retries per tag-map scan
    private const REGMAP_TTL_H = 168;      // one tag-to-digest map per repo
    private const REGMAP_MAX_BYTES = 131072; // 128 KiB: about 1400 release tags
    private const TAG_PAGE_CAP = 5;         // tag pages walked on any registry (500 tags)
    /** Stop registry reads at this many requests left: the budget is shared per address
     *  with Unraid's own update check, which must not be the one to hit the wall. */
    private const BUDGET_FLOOR = 20;

    private ?int $budgetRemaining = null;
    /** Set by the floor or a 429: no more registry traffic this run. */
    private bool $budgetStopped = false;
    private bool $budgetLogged = false;
    /** A missing cache entry is the answer: the update path never waits on a registry. */
    private bool $cacheOnly = false;

    public function cacheOnly(bool $on = true): void {
        $this->cacheOnly = $on;
    }

    private Changelog $cache;
    /** @var ?callable fn(string $url, string[] $headers, string $method): array{body:string,code:int,headers:array}|false */
    private $fetcher;
    /** @var array<string,?string> pull tokens, in-run only */
    private array $tokens = [];
    /** The Docker Hub token from settings; empty = anonymous pulls. */
    private string $dockerhubToken = '';
    /** The Docker Hub username the token belongs to; Docker Hub auth needs both. */
    private string $dockerhubUsername = '';
    /** Docker Hub answered 401 to the credential: the rest of this run pulls anonymously. */
    private bool $dockerhubRejected = false;
    /** The Docker Hub credential authenticated at least once this run. */
    private bool $dockerhubCredentialOk = false;
    /** @var ?string what a failed scan may cache: an error kind, '' (partial: store nothing), null (complete) */
    private ?string $reverseMiss = null;
    /** @var ?int 429 retries left in the scan in flight; null outside a scan */
    private ?int $retryBudget = null;
    /** @var array<string,mixed> answers that can move (a tag's digest or config): this run only */
    private array $runMemo = [];
    /** One forced refresh per repo per run, so an absent digest cannot rescan for every row. */
    private array $forceRefreshed = [];
    /** The last tagMap() came from cache: only a cached map is worth a forced refresh. */
    private bool $tagMapWasFresh = false;
    /** host/repo rate-limited this run; Check marks those rows' versions as possibly stale. */
    private array $rateLimited = [];
    /** @var ?callable DNS seam: fn(string $host): string[]; null = hostAddresses() */
    private $resolveHost;

    public function __construct(Changelog $cache, ?callable $fetcher = null,
                                ?callable $resolveHost = null, string $dockerhubToken = '',
                                string $dockerhubUsername = '') {
        $this->cache = $cache;
        $this->fetcher = $fetcher;
        $this->resolveHost = $resolveHost;
        $this->dockerhubToken = $dockerhubToken;
        $this->dockerhubUsername = $dockerhubUsername;
    }

    /** @return string[] every A and AAAA address, or the literal; [] on failure (a refusal) */
    public static function hostAddresses(string $host): array {
        if (filter_var($host, FILTER_VALIDATE_IP)) return [$host];
        $out = [];
        foreach ((array)@gethostbynamel($host) as $ip) { $out[] = (string)$ip; }
        foreach ((array)@dns_get_record($host, DNS_AAAA) as $r) {
            if (!empty($r['ipv6'])) { $out[] = (string)$r['ipv6']; }
        }
        return array_values(array_unique($out));
    }

    /** Publicly routable: the CDN host comes from a Location header, so no allowlist can hold,
     *  but the second hop must never reach this server or its network. */
    public static function isPublicAddress(string $ip): bool {
        if (!filter_var($ip, FILTER_VALIDATE_IP)) return false;
        return filter_var($ip, FILTER_VALIDATE_IP,
            FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
    }

    /**
     * The CURLOPT_RESOLVE pins for a blob redirect, or null to refuse it: https,
     * no userinfo, every address public. The pins stop a second DNS answer
     * steering the connection.
     * @return ?string[]
     */
    private function redirectPins(string $loc): ?array {
        $p = parse_url($loc);
        if (!is_array($p)) return null;
        if (strcasecmp((string)($p['scheme'] ?? ''), 'https') !== 0) return null;
        if (isset($p['user']) || isset($p['pass'])) return null;
        $host = (string)($p['host'] ?? '');
        if ($host === '') return null;
        $ips = $this->resolveHost !== null
            ? (array)($this->resolveHost)($host)
            : self::hostAddresses($host);
        if ($ips === []) return null;
        foreach ($ips as $ip) {
            if (!self::isPublicAddress((string)$ip)) return null;
        }
        if (filter_var(trim($host, '[]'), FILTER_VALIDATE_IP)) return [];  // a literal needs no pin
        /* pin IPv4 only: a pinned AAAA makes curl fail without falling back to IPv4,
           and the AAAA addresses were vetted above anyway */
        $v4 = array_values(array_filter($ips, fn ($ip) => !str_contains((string)$ip, ':')));
        $port = (int)($p['port'] ?? 443);
        return array_map(fn ($ip) => $host . ':' . $port . ':' . $ip, $v4);
    }

    /** After the budget stop, a lookup has no answer: flag the repo's rows as
     *  rate limited and cache nothing, so the next run asks again. */
    private function stopped(string $host, string $repo): bool {
        if (!$this->budgetStopped) return false;
        $this->rateLimited["$host/$repo"] = true;
        return true;
    }

    private function fetch(string $url, array $headers = [], string $method = 'GET', array $resolve = []) {
        // past the floor: callers read false as "no answer" and keep the digest
        if ($this->budgetStopped) return false;
        $res = $this->fetcher !== null ? ($this->fetcher)($url, $headers, $method, $resolve)
            : threeu_fetch_full($url, $headers, 10, 1048576, $method, $resolve);
        $this->noteBudget($url, $res);
        return $res;
    }

    /**
     * The registry's budget headers: `ratelimit-remaining` (registry-1, ghcr),
     * `x-ratelimit-remaining` (hub.docker.com), or `ratelimit: "policy";r=N;t=S`
     * (Codeberg, the IETF draft form). At or below BUDGET_FLOOR, or on a 429,
     * this run's registry reads stop, logged once.
     */
    private function noteBudget(string $url, $res): void {
        if (!is_array($res)) return;
        $h = is_array($res['headers'] ?? null) ? $res['headers'] : [];
        $host = (string)(parse_url($url, PHP_URL_HOST) ?: 'the registry');
        $raw = $h['x-ratelimit-remaining'] ?? $h['ratelimit-remaining'] ?? null;
        // Docker Hub sends `76;w=21600` (count;window): the count is the budget
        if ($raw !== null) $raw = trim(explode(';', (string)$raw, 2)[0]);
        elseif (preg_match('/(?:^|;)\s*r=(\d+)/', (string)($h['ratelimit'] ?? ''), $m)) $raw = $m[1];
        if (is_numeric($raw)) {
            $left = (int)$raw;
            if ($this->budgetRemaining === null || $left < $this->budgetRemaining) {
                $this->budgetRemaining = $left;
            }
            if ($left <= self::BUDGET_FLOOR && !$this->budgetStopped) {
                $this->budgetStopped = true;
                $this->budgetLogged = true;
                threeu_log('warn', sprintf(
                    'registry: %s reports %d requests left, so 3U stops reading registry data for this run'
                    . ' (the rest of the check leaves it on the digest or the stored label)', $host, $left));
            }
        }
        if ((int)($res['code'] ?? 0) === 429 && !$this->budgetLogged) {
            $this->budgetLogged = true;
            // logged once; a throttled answer carries `ratelimit-remaining: 0`, which stops the run
            threeu_log('warn', "registry: rate limited (HTTP 429) by {$host};"
                . ' the affected rows keep their digest or their stored label');
        }
    }

    /** One retry after a 429 (403 is a decision, not a throttle); a scan's retries share one budget. */
    private function fetchRetry(string $url, array $headers = [], string $method = 'GET',
                                array $resolve = []) {
        $res = $this->fetch($url, $headers, $method, $resolve);
        if ($res === false || (int)($res['code'] ?? 0) !== 429) return $res;
        if ($this->retryBudget !== null) {
            if ($this->retryBudget <= 0) return $res;
            $this->retryBudget--;
        }
        usleep(self::RETRY_PAUSE_US);
        return $this->fetch($url, $headers, $method, $resolve);
    }

    private static function errorKind(int $code): ?string {
        if ($code === 429) return 'ratelimited';
        if ($code === 403) return 'forbidden';
        return $code >= 400 ? 'refused' : null;
    }

    public static function registryBase(string $host): ?string {
        return match ($host) {
            'docker.io' => 'https://registry-1.docker.io',
            // lscr.io fronts ghcr.io: same token realm, manifests and configs
            'ghcr.io', 'lscr.io' => 'https://ghcr.io',
            'codeberg.org' => 'https://codeberg.org',
            default     => null,
        };
    }

    public static function tokenUrl(string $host, string $repo): ?string {
        return match ($host) {
            'docker.io' => 'https://auth.docker.io/token?service=registry.docker.io&scope=repository:'
                           . $repo . ':pull',
            'ghcr.io', 'lscr.io' => 'https://ghcr.io/token?scope=repository:' . $repo . ':pull',
            // Codeberg's realm hands out anonymous pull tokens for public packages
            'codeberg.org' => 'https://codeberg.org/v2/token?service=container_registry&scope=repository:'
                           . $repo . ':pull',
            default     => null,
        };
    }

    /**
     * The version the registry image declares and its build date, plus what the
     * changelog matches a release by: the commit it was built from (`revision`)
     * and its own version label (`label`).
     * @param ?string $remoteDigest the row's remote digest, the anchor every lookup prefers
     * @param ?array $localConfig the installed image's config fields when it IS the remote
     *               build: read from Docker for free instead of a registry manifest GET
     * @return array{version:?string,created:?string,revision:?string,label:?string}
     */
    public function upstreamFor(string $image, ?string $remoteDigest, bool $precise = false,
                                ?array $localConfig = null): array {
        $r = $this->repoOf($image);
        if ($r === null) return ['version' => null, 'created' => null, 'revision' => null, 'label' => null];
        [$repo, $tag, $host, $base] = $r;

        /* 1. a version-shaped tag (shape, not parse(): `0.60.471.0` counts); a release
           line (`17`) names no release, so the tag sharing the digest names it */
        $version = Version::shaped($tag) && !Version::lineTag($tag) ? $tag : null;

        $cfg = $localConfig ?? $this->configFor($host, $base, $repo, $remoteDigest ?? $tag);
        $created = $cfg['created'] ?? null;
        /* the label is cheap once the config is read, and it decides whether the
           reverse lookup may pay the newest-K scan: only a read config with no label
           may, and a failed config read (429) never triggers one */
        $labelVersion = $cfg !== null
            ? Version::ownVersion($cfg['version'] ?? null, $cfg['title'] ?? null,
                substr($repo, (int)strrpos($repo, '/') + 1), $cfg['refName'] ?? null)
            : null;
        // 2. the tag sharing this digest: it leads the label, which can be a base-image stamp
        if ($version === null && $remoteDigest !== null && $remoteDigest !== '') {
            $version = $this->reverseVersionTag($host, $base, $repo, $remoteDigest, $precise,
                $cfg !== null && $labelVersion === null);
        }
        // 3. the config's version label (a full image ref keeps its tag part)
        if ($version === null) {
            $version = $labelVersion;
        }
        /* 4. the same build under a release tag: one push to `latest` and `v5.2.3`
           gives two index digests, so match the build date of the newest release tag */
        if ($version === null && $created !== null) {
            $version = $this->sameBuildTag($host, $base, $repo, $created);
        }
        return ['version' => $version, 'created' => $created,
                'revision' => $cfg['revision'] ?? null, 'label' => $labelVersion];
    }

    /** Current's fallback: the release tag sharing the LOCAL digest. */
    public function versionForDigest(string $image, string $digest, bool $precise = false): ?string {
        if ($digest === '') return null;
        $r = $this->repoOf($image);
        if ($r === null) return null;
        [$repo, $tag, $host, $base] = $r;
        return $this->reverseVersionTag($host, $base, $repo, $digest, $precise, false);
    }

    /** Current's same-build fallback (as step 4 of upstreamFor, for the installed image). */
    public function versionForBuild(string $image, ?string $created): ?string {
        if ($created === null || $created === '') return null;
        $r = $this->repoOf($image);
        if ($r === null) return null;
        [$repo, $tag, $host, $base] = $r;
        return $this->sameBuildTag($host, $base, $repo, $created);
    }

    /** The digest the tag points at now (one manifest HEAD, free on Docker Hub), for compose
     *  rows the OS plane skips. Read fresh every run; only an error is cached. */
    public function manifestDigest(string $image): ?string {
        $r = $this->repoOf($image);
        if ($r === null) return null;
        [$repo, $tag, $host, $base] = $r;
        $ckey = "regdigest:{$host}/{$repo}:{$tag}";
        if (array_key_exists($ckey, $this->runMemo)) return $this->runMemo[$ckey];
        $hit = $this->cache->cacheFresh($ckey);
        if ($hit !== null && ($hit['error'] ?? null) !== null) return null;
        if ($this->stopped($host, $repo)) return null;
        $tok = $this->token($host, $repo);
        if ($tok === null) { $this->cache->cachePutError($ckey, 'token', self::ERR_TTL_H); return null; }
        $res = $this->fetchRetry("{$base}/v2/{$repo}/manifests/" . rawurlencode($tag),
            ['Authorization: Bearer ' . $tok, self::ACCEPT], 'HEAD');
        if ($res === false) return null;
        $code = (int)$res['code'];
        if ($code >= 400) {
            $this->cache->cachePutError($ckey, self::errorKind($code) ?? 'refused', self::ERR_TTL_H);
            return null;
        }
        $dg = $res['headers']['docker-content-digest'] ?? null;
        if (!is_string($dg) || $dg === '') return null;
        return $this->runMemo[$ckey] = $dg;
    }

    /** [repo, tag, host, apiBase], or null when the host is not served. */
    private function repoOf(string $image): ?array {
        [$ref, $tag, $host] = Inventory::normalizeImage($image);
        $cut = strrpos($ref, ':');
        if ($cut === false) return null;
        $repo = substr($ref, 0, $cut);
        // the API path wants the repo without the host
        $prefix = $host . '/';
        if (str_starts_with($repo, $prefix)) {
            $repo = substr($repo, strlen($prefix));
        } elseif ($host !== 'docker.io') {
            $slash = strpos($repo, '/');
            if ($slash === false) return null;
            $repo = substr($repo, $slash + 1);
        }
        $base = self::registryBase($host);
        if ($base === null) return null;
        return [$repo, $tag, $host, $base];
    }

    /**
     * The image config's version label and build date; an index resolves to its
     * linux/amd64 child. A digest-keyed answer lives 7 d; a tag-keyed one can move, so it
     * lasts this run only.
     * @return ?array{version:?string,created:?string,title:?string,refName:?string,revision:?string}
     */
    public function configFor(string $host, string $base, string $repo, string $ref): ?array {
        $isDigest = str_starts_with($ref, 'sha256:');
        $ckey = "regcfg:{$host}/{$repo}:{$ref}";
        if (!$isDigest && array_key_exists($ckey, $this->runMemo)) return $this->runMemo[$ckey];
        $hit = $this->cache->cacheFresh($ckey);
        if ($hit !== null) {
            // a cached error blocks a refetch for its TTL: a quiet row beats a retry storm
            if (($hit['error'] ?? null) !== null) {
                if ($hit['error'] === 'ratelimited') $this->rateLimited["$host/$repo"] = true;
                return null;
            }
            return ['version' => $hit['version'] ?? null, 'created' => $hit['created'] ?? null,
                    'title' => $hit['title'] ?? null, 'refName' => $hit['refName'] ?? null,
                    'revision' => $hit['revision'] ?? null];
        }

        if ($this->stopped($host, $repo)) return null;
        $tok = $this->token($host, $repo);
        if ($tok === null) { $this->cache->cachePutError($ckey, 'token', self::ERR_TTL_H); return null; }
        $auth = ['Authorization: Bearer ' . $tok, self::ACCEPT];

        $doc = $this->json("{$base}/v2/{$repo}/manifests/{$ref}", $auth, $ckey);
        if ($doc === null) { $this->markRateLimited($ckey, $host, $repo); return null; }
        if (isset($doc['manifests']) && is_array($doc['manifests'])) {
            $child = null;
            foreach ($doc['manifests'] as $m) {
                $p = $m['platform'] ?? [];
                if (($p['os'] ?? '') === 'linux' && ($p['architecture'] ?? '') === 'amd64') { $child = $m; break; }
            }
            if ($child === null) {
                foreach ($doc['manifests'] as $m) {
                    if (($m['platform']['os'] ?? 'linux') !== 'unknown') { $child = $m; break; }
                }
            }
            if ($child === null || empty($child['digest'])) return null;
            $doc = $this->json("{$base}/v2/{$repo}/manifests/{$child['digest']}", $auth, $ckey);
            if ($doc === null) { $this->markRateLimited($ckey, $host, $repo); return null; }
        }
        $cfgDigest = $doc['config']['digest'] ?? null;
        if ($cfgDigest === null) return null;
        $cdoc = $this->blob("{$base}/v2/{$repo}/blobs/{$cfgDigest}", $tok, $ckey);
        if ($cdoc === null) { $this->markRateLimited($ckey, $host, $repo); return null; }

        $out = [
            'version' => $cdoc['config']['Labels']['org.opencontainers.image.version'] ?? null,
            'created' => $cdoc['created'] ?? null,
            'title' => $cdoc['config']['Labels']['org.opencontainers.image.title'] ?? null,
            'refName' => $cdoc['config']['Labels']['org.opencontainers.image.ref.name'] ?? null,
            // the commit the image was built from: the changelog's exact link to a release
            'revision' => $cdoc['config']['Labels']['org.opencontainers.image.revision'] ?? null,
        ];
        if (!$isDigest) return $this->runMemo[$ckey] = $out;
        $this->cache->cachePut($ckey, ['fetchedAt' => threeu_now_iso(),
            'ttlHours' => self::CFG_TTL_DIGEST_H] + $out);
        return $out;
    }

    /** Mark the repo when the failed fetch cached a `ratelimited` error. */
    private function markRateLimited(string $ckey, string $host, string $repo): void {
        $e = $this->cache->cacheEntry($ckey);
        if ($e !== null && ($e['error'] ?? null) === 'ratelimited') {
            $this->rateLimited["$host/$repo"] = true;
        }
    }

    public function repoRateLimited(string $image): bool {
        $r = $this->repoOf($image);
        if ($r === null) return false;
        [$repo, , $host] = $r;
        return isset($this->rateLimited["$host/$repo"]);
    }

    /** The release tag sharing $digest; $precise asks for the build tag over the line. */
    private function reverseVersionTag(string $host, string $base, string $repo, string $digest,
                                       bool $precise = false, bool $allowWindow = true): ?string {
        $map = $this->tagMap($host, $base, $repo, $allowWindow, false, $digest);
        if ($map === null) return null;
        $tag = self::tagForDigest($map, $digest, $precise);
        // a rolling tag moved since the cached scan: refresh once per repo per run
        if ($tag === null && $this->tagMapWasFresh) {
            $fk = $host . '/' . $repo;
            if (!isset($this->forceRefreshed[$fk])) {
                $this->forceRefreshed[$fk] = true;
                $fresh = $this->tagMap($host, $base, $repo, $allowWindow, true, $digest);
                if ($fresh !== null) {
                    $map = $fresh;
                    $tag = self::tagForDigest($fresh, $digest, $precise);
                }
            }
        }
        // by default report the line (`6.4.4`) when the registry publishes it; $precise keeps the build
        if (!$precise && $tag !== null && !Version::canonical($tag)) {
            $p3 = Version::prefix3($tag);
            if ($p3 !== null && isset($map[$p3])) $tag = $p3;
        }
        return $tag;
    }

    /** The newest release tag whose config has the same `created`, or null; one config read. */
    private function sameBuildTag(string $host, string $base, string $repo, string $created): ?string {
        $map = $this->tagMap($host, $base, $repo, false);
        if (!is_array($map) || !$map) return null;
        $best = null;
        foreach ($map as $tag => $_) {
            $name = (string)$tag;
            if (!Version::releaseTag($name)) continue;
            if ($best === null || self::prefer($name, $best, false)) $best = $name;
        }
        if ($best === null) return null;
        // by the map's digest: shares the digest-keyed entry (7 d) instead of refetching by tag
        $ref = (string)$map[$best];
        $cfg = $this->configFor($host, $base, $repo, str_starts_with($ref, 'sha256:') ? $ref : $best);
        if ($cfg === null || (string)($cfg['created'] ?? '') !== $created) return null;
        return $best;
    }

    private static function tagForDigest(array $map, string $digest, bool $precise): ?string {
        $best = null;
        foreach ($map as $tag => $d) {
            if ((string)$d !== $digest) continue;
            $name = (string)$tag;
            if (!Version::releaseTag($name)) continue;
            if ($best === null || self::prefer($name, $best, $precise)) $best = $name;
        }
        return $best;
    }

    /**
     * The tag-to-digest map (`regmap:<host>/<repo>`, 168 h). Only a complete
     * refresh replaces the store; a partial read answers this lookup and writes
     * nothing, and a failed refresh keeps the stored map.
     * @return ?array<string,string>
     */
    private function tagMap(string $host, string $base, string $repo, bool $allowWindow = true,
                           bool $force = false, ?string $wantedDigest = null): ?array {
        $ckey = self::regmapKey($host, $repo);
        $hit = $force ? null : $this->cache->cacheFresh($ckey);
        $this->tagMapWasFresh = $hit !== null;
        if ($hit !== null) {
            if (($hit['error'] ?? null) !== null) return null;
            // as written (object) or read back (array): the same map
            $m = $hit['map'] ?? null;
            return is_array($m) || is_object($m) ? (array)$m : null;
        }
        if ($this->cacheOnly) return null;
        if ($this->stopped($host, $repo)) return null;
        // a stale entry still feeds the merge
        $old = $this->cache->cacheEntry($ckey);
        $oldMap = null;
        $oldRaw = $old['map'] ?? null;
        if ($old !== null && ($old['error'] ?? null) === null
                && (is_array($oldRaw) || is_object($oldRaw)))
            $oldMap = (array)$oldRaw;

        $this->reverseMiss = null;
        $this->retryBudget = self::SCAN_RETRY_CAP;
        $map = $host === 'docker.io'
            ? $this->refreshHubMap($repo, $oldMap, $wantedDigest)
            : $this->refreshRegistryMap($host, $base, $repo, $oldMap, $allowWindow);
        $this->retryBudget = null;
        if ($map === null) {
            if ($this->reverseMiss !== null && $this->reverseMiss !== '') {
                // never replace a stored map with an error; only a repo that never answered gets one
                if ($this->reverseMiss === 'ratelimited') $this->rateLimited["$host/$repo"] = true;
                if ($oldMap !== null) return $oldMap;
                $this->cache->cachePutError($ckey, $this->reverseMiss, self::ERR_TTL_H);
            }
            return null;
        }
        if ($this->reverseMiss === '') return $map;
        // stored as an object: a numeric tag key set would encode as a JSON list
        $entry = ['fetchedAt' => threeu_now_iso(),
                  'ttlHours' => self::REGMAP_TTL_H,
                  'map' => (object)$map];
        $encoded = json_encode($entry);
        // a ceiling, not a policy: measured walks were 51 to 94 KB
        if (!is_string($encoded) || strlen($encoded) > self::REGMAP_MAX_BYTES) return null;
        $this->cache->cachePut($ckey, $entry);
        return $map;
    }

    private static function regmapKey(string $host, string $repo): string {
        return "regmap:{$host}/{$repo}";
    }

    /**
     * Hub's tag pages (each tag carries its digest). The walk stops on the page
     * holding the wanted digest (a LinuxServer repo has 195 pages; the cap is TAG_PAGE_CAP)
     * and merges that prefix into the stored map. A failure or the cap after some
     * pages answers this lookup and stores nothing.
     * @param ?string $wantedDigest the digest being named, or null
     * @return ?array<string,string>
     */
    private function refreshHubMap(string $repo, ?array $oldMap, ?string $wantedDigest = null): ?array {
        $seen = [];
        $pagesRead = 0;
        $url = "https://hub.docker.com/v2/repositories/{$repo}/tags?page_size=100";
        for ($page = 0; $page < self::TAG_PAGE_CAP && $url !== null; $page++) {
            $res = $this->fetchRetry($url);
            // a later failure keeps what earlier pages found, unstored (Hub limits deep pages)
            if ($res === false) {
                if ($pagesRead === 0) { $this->reverseMiss = 'unreachable'; return null; }
                $this->reverseMiss = '';
                return self::mergedMap($oldMap, $seen);
            }
            $code = (int)$res['code'];
            if ($code >= 400) {
                if ($pagesRead > 0) {
                    $this->reverseMiss = '';
                    return self::mergedMap($oldMap, $seen);
                }
                $this->reverseMiss = self::errorKind($code);
                return null;
            }
            $d = json_decode($res['body'], true);
            if (!is_array($d)) {
                // an unparseable page says nothing about the tags beyond it
                $this->reverseMiss = '';
                return $pagesRead === 0 ? null : self::mergedMap($oldMap, $seen);
            }
            $pagesRead++;
            $found = false;
            foreach (($d['results'] ?? []) as $t) {
                $name = (string)($t['name'] ?? '');
                $tagDigest = $t['digest'] ?? null;
                if (!Version::releaseTag($name)) continue;
                if (!is_string($tagDigest) || $tagDigest === '') continue;
                $seen[$name] = $tagDigest;
                if ($wantedDigest !== null && $tagDigest === $wantedDigest) { $found = true; }
            }
            if ($found) {
                $this->reverseMiss = null;
                return self::mergedMap($oldMap, $seen);
            }
            $next = $d['next'] ?? null;
            $url = is_string($next) && $next !== '' ? $next : null;
        }
        // no `next`: the walk saw the whole list and replaces the store
        if ($url === null) return $seen;
        // the page cap left pages unread: a prefix, never stored
        $this->reverseMiss = '';
        return self::mergedMap($oldMap, $seen);
    }

    /** @return array<string,string> the stored map with this read laid over it */
    private static function mergedMap(?array $oldMap, array $seen): array {
        // array_replace: array_merge would renumber a numeric tag (`261029`)
        return array_replace($oldMap ?? [], $seen);
    }

    /**
     * Other registries: the tag list has names only, so each release-shaped
     * candidate takes one manifest HEAD. The pages are walked to the end (a
     * `Link: rel="next"` means more), capped at TAG_PAGE_CAP; past REV_SCAN_CAP
     * candidates only the newest are read. With a label answer
     * in hand ($allowWindow false) neither the window nor the full walk is paid.
     * @return ?array<string,string>
     */
    private function refreshRegistryMap(string $host, string $base, string $repo,
                                        ?array $oldMap, bool $allowWindow): ?array {
        $tok = $this->token($host, $repo);
        if ($tok === null) { $this->reverseMiss = 'unreachable'; return null; }
        $auth = ['Authorization: Bearer ' . $tok, self::ACCEPT];

        $names = [];
        $url = "{$base}/v2/{$repo}/tags/list?n=" . self::REV_PAGE_N;
        $complete = false;
        for ($page = 0; $page < self::TAG_PAGE_CAP; $page++) {
            $res = $this->fetchRetry($url, $auth);
            if ($res === false) {
                // a failure after some pages keeps what was seen, unstored
                if ($page === 0) { $this->reverseMiss = 'unreachable'; return null; }
                $this->reverseMiss = '';
                return $oldMap;
            }
            $code = (int)$res['code'];
            if ($code >= 400) {
                if ($page > 0) { $this->reverseMiss = ''; return $oldMap; }
                $this->reverseMiss = self::errorKind($code);
                return null;
            }
            $d = json_decode($res['body'], true);
            if (!is_array($d) || !isset($d['tags']) || !is_array($d['tags'])) {
                $this->reverseMiss = '';
                return $page === 0 ? null : $oldMap;
            }
            foreach ($d['tags'] as $t) {
                $name = (string)$t;
                if (Version::releaseTag($name)) $names[$name] = true;
            }
            // the label answers: once past the cap the outcome is fixed, stop paging
            if (!$allowWindow && count($names) > self::REV_SCAN_CAP) {
                $this->reverseMiss = '';
                return $oldMap;
            }
            if (!self::hasNextPage((string)($res['headers']['link'] ?? ''))) {
                $complete = true;
                break;
            }
            $next = self::nextPageUrl((string)($res['headers']['link'] ?? ''), $base);
            if ($next === null) { $this->reverseMiss = ''; return $oldMap; }
            $url = $next;
        }
        if (!$complete) {
            // the page cap left pages unread: no complete map, no sound window
            $this->reverseMiss = '';
            return $oldMap;
        }

        $candidates = array_keys($names);
        $bounded = count($candidates) > self::REV_SCAN_CAP;
        if ($bounded) {
            // past the cap, newest first: a rolling tag points at a recent build
            usort($candidates, fn ($a, $b) => self::versionDesc($a, $b));
            $candidates = array_slice($candidates, 0, self::REV_SCAN_CAP);
        }

        // the full list says which tags exist: drop stored tags it no longer has
        $map = [];
        if (!$bounded) {
            foreach (($oldMap ?? []) as $tag => $dg) {
                if (isset($names[(string)$tag])) $map[(string)$tag] = $dg;
            }
        }
        $answered = 0;
        $errored = 0;
        foreach ($candidates as $name) {
            $name = (string)$name;
            $res = $this->fetchRetry("{$base}/v2/{$repo}/manifests/" . rawurlencode($name), $auth, 'HEAD');
            if ($res === false) { $errored++; continue; }
            if ((int)$res['code'] >= 400) { $errored++; continue; }
            $dg = $res['headers']['docker-content-digest'] ?? null;
            // a 200 without the header is no evidence about the tag
            if (!is_string($dg) || $dg === '') { $errored++; continue; }
            $answered++;
            $map[$name] = $dg;
        }
        // every candidate errored: storing an empty map would pin a throttle for the TTL
        if ($answered === 0 && $errored > 0) {
            $this->reverseMiss = '';
            return null;
        }
        return $map;
    }

    /** Newest release first: a version over a stamp, then the higher version. */
    private static function versionDesc(string $a, string $b): int {
        $ra = Version::rank($a); $rb = Version::rank($b);
        if ($ra !== $rb) return $rb <=> $ra;
        return Version::compare($b, $a);
    }

    private static function hasNextPage(string $link): bool {
        foreach (explode(',', $link) as $part) {
            if (preg_match('/;\s*rel\s*=\s*"?([^";]+)"?/i', $part, $m) !== 1) continue;
            foreach (preg_split('/\s+/', trim($m[1])) ?: [] as $rel)
                if (strcasecmp($rel, 'next') === 0) return true;
        }
        return false;
    }

    /** The rel="next" URL, absolute against the registry base, or null. */
    private static function nextPageUrl(string $link, string $base): ?string {
        foreach (explode(',', $link) as $part) {
            if (preg_match('/<([^>]+)>\s*;\s*rel\s*=\s*"?([^";]+)"?/i', $part, $m) !== 1) continue;
            foreach (preg_split('/\s+/', trim($m[2])) ?: [] as $rel) {
                if (strcasecmp($rel, 'next') !== 0) continue;
                $u = trim($m[1]);
                if ($u === '') return null;
                if ($u[0] === '/') $u = $base . $u;
                // the next page carries the bearer token: it stays on the registry
                return str_starts_with($u, $base . '/') ? $u : null;
            }
        }
        return null;
    }

    /** Which of two tags on one digest to display: the clearest version, then the higher. */
    private static function prefer(string $a, string $b, bool $precise = false): bool {
        /* by default the canonical spelling wins (`6.3.0` over `6.3.0-ls25`); $precise
           wants the build, so both cells of an update never read the same number */
        if (!$precise) {
            $ca = Version::canonical($a); $cb = Version::canonical($b);
            if ($ca !== $cb) return $ca;
        }
        $sa = Version::specificity($a); $sb = Version::specificity($b);
        if ($sa !== $sb) return $sa > $sb;
        $ra = Version::rank($a);
        $rb = Version::rank($b);
        if ($ra !== $rb) return $ra > $rb;
        // two spellings of one identity: the shortest is the name, but $precise
        // wants the build, which a numbered suffix names (`-r4`, `-ls325`): the
        // shortest such tag wins, so `0.13.0-r4` over `0.13.0-r4-nginx` and `0.13.0`
        $ia = Version::tagIdentity($a)['core']; $ib = Version::tagIdentity($b)['core'];
        if ($ia !== null && $ia === $ib) {
            if ($precise) {
                // a pre-release word is not a build: `1.2.3-rc1` never names `1.2.3`'s image
                $sa = Version::stableTag($a); $sb = Version::stableTag($b);
                if ($sa !== $sb) return $sa;
                $na = Version::suffixNumbers($a) !== []; $nb = Version::suffixNumbers($b) !== [];
                if ($na !== $nb) return $na;
            }
            if (strlen(trim($a)) !== strlen(trim($b))) return strlen(trim($a)) < strlen(trim($b));
        }
        return Version::compare($a, $b) > 0;
    }

    /** The pull token for host/repo, cached for the run only. */
    private function token(string $host, string $repo): ?string {
        $key = $host . '/' . $repo;
        if (array_key_exists($key, $this->tokens)) return $this->tokens[$key];
        $url = self::tokenUrl($host, $repo);
        $tok = null;
        if ($url !== null) {
            // the Docker Hub credential rides the Docker Hub token realm only
            $headers = threeu_dockerhub_headers($url, $this->dockerhubUsername, $this->dockerhubToken);
            $res = $this->fetch($url, $headers);
            /* a 401 to a request that carried the credential means Docker Hub refused
               it, not the repo: say so once and ask again anonymously */
            if ($res !== false && (int)($res['code'] ?? 0) === 401 && $headers !== []) {
                $this->dropDockerhubCredential();
                $res = $this->fetch($url, []);
            }
            if ($res !== false && (int)$res['code'] < 400) {
                if ($headers !== [] && !$this->dockerhubRejected) $this->dockerhubCredentialOk = true;
                $d = json_decode((string)($res['body'] ?? ''), true);
                $t = is_array($d) ? ($d['token'] ?? $d['access_token'] ?? null) : null;
                if (is_string($t) && $t !== '') $tok = $t;
            }
        }
        return $this->tokens[$key] = $tok;
    }

    /**
     * Stop sending the Docker Hub credential for the rest of this run, with one
     * warning that names the cause and where to fix it (never the credential).
     */
    public function dropDockerhubCredential(): void {
        if ($this->dockerhubToken === '' || $this->dockerhubRejected) return;
        $this->dockerhubToken = '';
        $this->dockerhubRejected = true;
        threeu_log('warn', 'Docker Hub rejected the saved API token (HTTP 401: mistyped, expired, revoked, or wrong username). '
            . 'Reading images anonymously.');
    }

    public function dockerhubRejected(): bool { return $this->dockerhubRejected; }

    /** The saved credential authenticated during this run. */
    public function dockerhubCredentialOk(): bool { return $this->dockerhubCredentialOk; }

    private function json(string $url, array $headers, string $ckey): ?array {
        $res = $this->fetchRetry($url, $headers);
        if ($res === false) return null;
        $code = (int)$res['code'];
        if ($code >= 400) {
            $this->cache->cachePutError($ckey, self::errorKind($code) ?? 'refused', self::ERR_TTL_H);
            return null;
        }
        $d = json_decode($res['body'], true);
        return is_array($d) ? $d : null;
    }

    /** A blob read: registries redirect to object storage, and the signed second
     *  hop goes out without the registry token. */
    private function blob(string $url, string $tok, string $ckey): ?array {
        $res = $this->fetchRetry($url, ['Authorization: Bearer ' . $tok]);
        if ($res === false) return null;
        $code = (int)$res['code'];
        if (in_array($code, [301, 302, 303, 307, 308], true)) {
            $loc = $res['headers']['location'] ?? null;
            if (!is_string($loc) || $loc === '') return null;
            // the second hop comes from the first answer: vet it
            $pins = $this->redirectPins($loc);
            if ($pins === null) return null;
            $res = $this->fetchRetry($loc, [], 'GET', $pins);
            if ($res === false) return null;
            $code = (int)$res['code'];
        }
        if ($code >= 400) {
            $this->cache->cachePutError($ckey, self::errorKind($code) ?? 'refused', self::ERR_TTL_H);
            return null;
        }
        $d = json_decode($res['body'], true);
        return is_array($d) ? $d : null;
    }
}
