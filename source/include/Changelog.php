<?php
/**
 * 3U — Release notes and the fetch cache (cache.json, which the registry plane
 * shares). Plugins: the <CHANGES> of the staged .plg. Containers: the GitHub or
 * Codeberg releases of the repo containerRepo() resolves (see forge()); a
 * dockerMan template is never a source. TTLs: releases 24 h, not-found/empty
 * 6 h, errors 1 h. A template body is never cached or logged.
 */
final class Changelog {
    private array $paths;
    /** @var ?callable fn(string $url): array{body:string,code:int}|false */
    private $fetcher;
    /** GitHub API token; empty = anonymous. */
    private string $token;
    /** @var ?callable test seam forwarded to threeu_fetch */
    private $transport;
    private ?array $cache = null;
    /** Keys this instance changed: a write merges only these, so a concurrent process's entries survive. */
    private array $touched = [];
    private bool $deferred = false;
    /** Hosts that rate limited this instance: every later request to one would fail the same way, so none is sent. */
    private array $haltedHosts = [];
    /** The last fetch was not sent, because its host had rate limited this instance. */
    private bool $halted = false;
    /** 'ratelimited', 'forbidden' or null: the dialog tells the reader. */
    private ?string $failure = null;
    /** The forge behind $failure ('GitHub', 'Codeberg'), so the dialog names it. */
    private ?string $failureForge = null;
    /** One forbidden line per repo, not one per probe. */
    private array $forbiddenLogged = [];
    /** GitHub answered 401 to the token: the rest of this run reads without it. */
    private bool $tokenRejected = false;

    public function __construct(array $pathOverrides = [], ?callable $fetcher = null,
                                string $token = '', ?callable $transport = null) {
        $this->paths = threeu_paths($pathOverrides);
        $this->fetcher = $fetcher;
        $this->token = $token;
        $this->transport = $transport;
    }

    /** Ten releases of a busy repo can pass 2 MB (go-gitea/gitea: 2.4 MB). */
    const MAX_BYTES = 4194304;

    /** Ten releases first, fewer for a repo whose answer will not fit. */
    const PER_PAGE_LADDER = [10, 5, 3];

    /** Room for a large server before a fully scanned tag map is evicted. */
    const MAX_ENTRIES = 1000;

    /** One read; after a host's rate limit, none to that host (the callers degrade as on a dead network). */
    private function fetch(string $url) {
        $host = strtolower((string)parse_url($url, PHP_URL_HOST));
        $this->halted = isset($this->haltedHosts[$host]);
        if ($this->halted) return false;
        $res = $this->read($url);
        /* a 401 to a request that carried the token means GitHub refused the token
           (mistyped, expired or revoked), not the repo: say so once and go on without it */
        if (is_array($res) && (int)($res['code'] ?? 0) === 401 && $this->token !== ''
                && threeu_is_github_api($url)) {
            $this->dropToken();
            $res = $this->read($url);
        }
        if (is_array($res) && self::isRateLimited($res)) {
            $this->haltedHosts[$host] = true;
            $this->failure = 'ratelimited';
            $this->failureForge = $host === 'codeberg.org' ? 'Codeberg' : 'GitHub';
        }
        return $res;
    }

    private function read(string $url) {
        return $this->fetcher !== null
            ? ($this->fetcher)($url)
            : threeu_fetch($url, 10, self::MAX_BYTES, $this->token, $this->transport);
    }

    /**
     * Stop sending the token for the rest of this instance, with one warning that
     * names the cause and where to fix it (never the token). The check calls it
     * when its own /rate_limit probe gets a 401.
     */
    public function dropToken(): void {
        if ($this->token === '' || $this->tokenRejected) return;
        $this->token = '';
        $this->tokenRejected = true;
        threeu_log('warn', 'GitHub rejected the saved GitHub token (HTTP 401: mistyped, expired or revoked); '
            . 'reading release notes without it (60 requests an hour). Save a new token in '
            . GithubToken::WHERE . '.');
    }

    public function tokenRejected(): bool { return $this->tokenRejected; }

    /**
     * GitHub answers 403 for both a rate limit and a refused permission: the
     * headers tell them apart (x-ratelimit-remaining 0, retry-after, or the message).
     */
    public static function isRateLimited(array $res): bool {
        $code = (int)($res['code'] ?? 0);
        if ($code === 429) return true;
        if ($code !== 403) return false;
        $h = is_array($res['headers'] ?? null) ? $res['headers'] : [];
        if ((string)($h['x-ratelimit-remaining'] ?? '') === '0') return true;
        if ((string)($h['retry-after'] ?? '') !== '') return true;
        return stripos((string)($res['body'] ?? ''), 'rate limit') !== false;
    }

    private static function errorMessage(array $res): string {
        $doc = json_decode((string)($res['body'] ?? ''), true);
        $msg = is_array($doc) && is_string($doc['msg'] ?? $doc['message'] ?? null)
            ? (string)($doc['msg'] ?? $doc['message']) : '';
        $msg = trim((string)preg_replace('/\s+/', ' ', $msg));
        if ($msg === '') return 'no message';
        return strlen($msg) > 120 ? substr($msg, 0, 117) . '...' : $msg;
    }

    /**
     * Log and cache one failed read by its real cause. A rate limit says where the
     * token goes (60 requests an hour without one); a refused permission is
     * 'forbidden', never blamed on traffic.
     */
    private function noteFailure(string $key, string $repo, string $action, array $res,
                                 bool $cache = true): void {
        $code = (int)($res['code'] ?? 0);
        $f = self::forge($repo);
        $this->failureForge = $f['name'];
        if (self::isRateLimited($res)) {
            $this->haltedHosts[$f['host']] = true;
            $this->failure = 'ratelimited';
            // the token raises GitHub's budget only; Codeberg's window resets on its own
            threeu_log('warn', "{$f['log']}: rate limited while {$action} (HTTP {$code})"
                . ($f['name'] !== 'GitHub' ? '; the window resets on its own'
                    : ($this->token === ''
                    ? ', and no GitHub token is set: an anonymous client gets 60 requests'
                      . ' an hour, a token raises that to 5,000 (3U Settings > GitHub token)'
                    : "; this token's hourly budget is used up and the window resets on its own")));
            if ($cache) $this->cachePutError($key, 'ratelimited', 1);
            return;
        }
        $this->failure = 'forbidden';
        if (!isset($this->forbiddenLogged[$repo])) {
            $this->forbiddenLogged[$repo] = true;
            threeu_log('warn', "{$f['log']}: {$repo} answered HTTP {$code} (forbidden: "
                . self::errorMessage($res) . '); no release notes can be read from it'
                . ($this->token === '' || $f['name'] !== 'GitHub' ? '' : ', check the GitHub token\'s permissions'));
        }
        if ($cache) $this->cachePutError($key, 'forbidden', 1);
    }

    public function failure(): ?string { return $this->failure; }

    public function failureForge(): ?string { return $this->failureForge; }

    public function halted(): bool { return $this->haltedHosts !== []; }

    /** Drop every cached failure, successes kept: a changed token makes them all stale. */
    public function dropErrors(): int {
        $c = $this->loadCache();
        $dropped = 0;
        foreach ($c as $k => $e) {
            if (is_array($e) && ($e['error'] ?? null) !== null) {
                unset($c[$k]); $this->touched[$k] = true; $dropped++;
            }
        }
        if ($dropped > 0) { $this->cache = $c; $this->saveCache(); }
        return $dropped;
    }

    // Cache

    private function loadCache(): array {
        if ($this->cache === null) $this->cache = threeu_json_read($this->paths['cacheFile']) ?? [];
        return $this->cache;
    }

    /** Batch a long run's writes into one flush(). */
    public function deferWrites(): void { $this->deferred = true; }

    public function flush(): void {
        $this->deferred = false;
        if ($this->touched) $this->saveCache();
    }

    private function saveCache(): void {
        if ($this->deferred) return;
        if (!is_dir($this->paths['stateDir'])) @mkdir($this->paths['stateDir'], 0755, true);
        // read-merge-write under a lock: a check and an API request can both be writing
        $lock = @fopen($this->paths['cacheFile'] . '.lock', 'c');
        if ($lock) flock($lock, LOCK_EX);
        $disk = threeu_json_read($this->paths['cacheFile']) ?? [];
        foreach (array_keys($this->touched) as $k) {
            if (array_key_exists($k, (array)$this->cache)) $disk[$k] = $this->cache[$k];
            else unset($disk[$k]);
        }
        $this->cache = self::pruned($disk);
        threeu_json_write($this->paths['cacheFile'], $this->cache);
        $this->touched = [];
        if ($lock) { flock($lock, LOCK_UN); fclose($lock); }
    }

    /** The newest MAX_ENTRIES entries by fetchedAt. */
    private static function pruned(array $c): array {
        if (count($c) <= self::MAX_ENTRIES) return $c;
        uasort($c, fn ($a, $b) => (strtotime((string)($a['fetchedAt'] ?? '')) ?: 0)
                               <=> (strtotime((string)($b['fetchedAt'] ?? '')) ?: 0));
        return array_slice($c, -self::MAX_ENTRIES, self::MAX_ENTRIES, true);
    }

    /** A fresh entry, success or error, or null. */
    public function cacheFresh(string $key): ?array {
        $c = $this->loadCache();
        if (!isset($c[$key]) || !is_array($c[$key])) return null;
        $e = $c[$key];
        $fetched = strtotime((string)($e['fetchedAt'] ?? '')) ?: 0;
        $ttl = 3600 * (int)($e['ttlHours'] ?? 0);
        if ($ttl <= 0 || time() - $fetched > $ttl) return null;
        return $e;
    }

    /** One entry fresh or stale, for a refresh that merges into what it had. */
    public function cacheEntry(string $key): ?array {
        $c = $this->loadCache();
        return isset($c[$key]) && is_array($c[$key]) ? $c[$key] : null;
    }

    /** A fresh success entry, or null. */
    public function cacheGet(string $key): ?array {
        $e = $this->cacheFresh($key);
        if ($e === null || ($e['error'] ?? null) !== null) return null;
        return $e;
    }

    public function cacheHas(string $key): bool {
        return $this->cacheGet($key) !== null;
    }

    public function cachePut(string $key, array $entry): void {
        $c = $this->loadCache();
        $c[$key] = $entry;
        $this->cache = $c;
        $this->touched[$key] = true;
        $this->saveCache();
    }

    /** A short-TTL error entry, never a success. */
    public function cachePutError(string $key, string $error, int $ttlHours = 1): void {
        $this->cachePut($key, ['fetchedAt' => threeu_now_iso(), 'ttlHours' => $ttlHours,
                               'error' => $error]);
    }

    /** Drop one entry so the next read refetches; a missing key is a no-op. */
    public function cacheDelete(string $key): void {
        $c = $this->loadCache();
        if (!isset($c[$key])) return;
        unset($c[$key]);
        $this->cache = $c;
        $this->touched[$key] = true;
        $this->saveCache();
    }

    // Sources

    /** A document fetched during THIS request: the dialog prints "fetched just
     *  now" instead of a clock time, for a plugin or a container alike. */
    private static function fetchedJustNow(string $fetchedAt): bool {
        return (time() - (strtotime($fetchedAt) ?: 0)) < 120;
    }

    /** <CHANGES> of the staged .plg, refetched to /tmp/plugins when /tmp was cleaned. Cached 24 h. */
    public function forPlugin(string $plgId, ?string $pluginURL): ?array {
        $key = "plg:{$plgId}";
        $hit = $this->cacheGet($key);
        if ($hit !== null) {
            return ['source' => 'plg-changes', 'url' => $hit['url'] ?? null,
                    'fresh' => self::fetchedJustNow((string)$hit['fetchedAt']),
                    'fetchedAt' => $hit['fetchedAt'], 'text' => $hit['text'] ?? null];
        }
        $staged = rtrim($this->paths['tmpPlugins'], '/') . '/' . $plgId;
        $attrs = Inventory::plgAttrs($staged);
        if ($attrs === null) {
            if (!$pluginURL) return null;
            $res = $this->fetch($pluginURL);
            if ($res === false || (int)($res['code'] ?? 400) >= 400) return null;
            // parse before the write: the OS installs from this file, so an error page must never land there
            $attrs = Inventory::plgAttrsFromString($res['body']);
            if ($attrs === null) return null;
            if (!is_dir(dirname($staged))) @mkdir(dirname($staged), 0755, true);
            @file_put_contents($staged, $res['body']);
        }
        if ($attrs['changes'] === null || $attrs['changes'] === '') return null;
        $entry = ['fetchedAt' => threeu_now_iso(), 'ttlHours' => 24,
                  'source' => 'plg-changes', 'url' => $pluginURL, 'text' => $attrs['changes']];
        $this->cachePut($key, $entry);
        return ['source' => 'plg-changes', 'url' => $pluginURL,
                'fresh' => self::fetchedJustNow($entry['fetchedAt']),
                'fetchedAt' => $entry['fetchedAt'], 'text' => $attrs['changes']];
    }

    /** The ref and its v twin: the `.0`-padded variants are matched locally by coreSame(). */
    public static function probeSpellings(string $tag): array {
        $tag = trim($tag);
        if ($tag === '') return [];
        $all = self::tagSpellings($tag);
        return array_slice($all, 0, 2);
    }

    /**
     * When the forge published the release for $version, or null: the cached release
     * list first (one request a day per repo), then the exact tag.
     */
    public function releasePublishedTs(string $repo, string $version): ?int {
        if (!self::isRepo($repo) || trim($version) === '') return null;
        $spellings = self::probeSpellings($version);
        $list = $this->ghList($repo);
        if ($list === null && $this->cacheFresh("ghlist:{$repo}") !== null) return null;
        foreach ($list ?? [] as $r) {
            if (is_array($r) && in_array((string)($r['tag'] ?? ''), $spellings, true)) {
                return strtotime((string)($r['publishedAt'] ?? '')) ?: null;
            }
        }
        $rel = $this->ghRelease($repo, $version, $spellings);
        return $rel !== null ? (strtotime((string)($rel['publishedAt'] ?? '')) ?: null) : null;
    }

    /** When the release list behind a matched row was fetched, so the dialog dates it honestly. */
    private $lastListAt = '';

    /**
     * The release under $tag (ghtag:<repo>:<tag>, 24 h), trying each spelling.
     * It is the release the check recorded, never a newer one.
     * @return array{tag:string,publishedAt:string,body:string,url:string}|null
     */
    public function ghRelease(string $repo, string $tag, ?array $spellings = null): ?array {
        if (!self::isRepo($repo)) return null;
        $tag = trim($tag);
        if ($tag === '') return null;
        $f = self::forge($repo);
        foreach (($spellings ?? self::tagSpellings($tag)) as $t) {
            $key = "ghtag:{$repo}:{$t}";
            $raw = $this->cacheFresh($key);
            if ($raw !== null) {
                if (($raw['error'] ?? null) !== null) return null;
                return ['tag' => $raw['tag'] ?? $t, 'publishedAt' => $raw['publishedAt'] ?? null,
                        'body' => $raw['text'] ?? '', 'url' => $raw['url'] ?? null,
                        'fetchedAt' => (string)($raw['fetchedAt'] ?? '')];
            }
            $url = $f['api'] . '/releases/tags/' . rawurlencode($t);
            $res = $this->fetch($url);
            if ($res === false) {
                // a rate limit already said so: not an unreachable host
                if ($this->halted) return null;
                threeu_log('warn', "{$f['log']}: cannot reach {$f['host']} while reading {$repo} "
                    . "tag {$t}: no answer (transport error, timeout, or an answer over the "
                    . self::MAX_BYTES . ' byte cap)');
                return null;
            }
            $code = (int)$res['code'];
            if ($code === 403 || $code === 429) {
                $this->noteFailure($key, $repo, "reading {$repo} tag {$t}", $res);
                return null;
            }
            if ($code === 404) continue;
            if ($code >= 400) {
                threeu_log('warn', "{$f['log']}: {$repo} tag {$t} answered HTTP {$code}; "
                    . 'no release notes from this spelling');
                return null;
            }
            $rel = self::parseGhRelease($res['body']);
            if ($rel === null) return null;
            $releaseUrl = $rel['url'] !== '' ? $rel['url'] : $url;
            $this->cachePut($key, ['fetchedAt' => threeu_now_iso(), 'ttlHours' => 24,
                'source' => $f['source'], 'url' => $releaseUrl, 'text' => $rel['body'],
                'tag' => $rel['tag'], 'publishedAt' => $rel['publishedAt']]);
            return $rel + ['url' => $releaseUrl, 'fetchedAt' => threeu_now_iso()];
        }
        return null;
    }

    /**
     * The latest release (gh:<repo>, 24 h).
     * @return array{tag:string,publishedAt:string,body:string,url:string}|null
     */
    public function ghLatest(string $repo): ?array {
        $key = "gh:{$repo}";
        $raw = $this->cacheFresh($key);
        if ($raw !== null) {
            if (($raw['error'] ?? null) !== null) return null;
            return ['tag' => $raw['tag'] ?? null, 'publishedAt' => $raw['publishedAt'] ?? null,
                    'body' => $raw['text'] ?? '', 'url' => $raw['url'] ?? null,
                    'fetchedAt' => (string)($raw['fetchedAt'] ?? '')];
        }
        if (!self::isRepo($repo)) return null;
        $f = self::forge($repo);
        $url = $f['api'] . '/releases/latest';
        $res = $this->fetch($url);
        if ($res === false) {
            if ($this->halted) return null;
            threeu_log('warn', "{$f['log']}: cannot reach {$f['host']} while reading {$repo} "
                . 'latest release: no answer (transport error, timeout, or an answer over the '
                . self::MAX_BYTES . ' byte cap)');
            return null;
        }
        if ((int)$res['code'] === 403 || (int)$res['code'] === 429) {
            $this->noteFailure($key, $repo, "reading {$repo} latest release", $res);
            return null;
        }
        if ((int)$res['code'] >= 400) {
            threeu_log('warn', "{$f['log']}: {$repo} latest release answered HTTP "
                . (int)$res['code']);
            return null;
        }
        $rel = self::parseGhRelease($res['body']);
        if ($rel === null) return null;
        // the dialog links the release page (html_url), not the API endpoint
        $releaseUrl = $rel['url'] !== '' ? $rel['url'] : $url;
        $this->cachePut($key, ['fetchedAt' => threeu_now_iso(), 'ttlHours' => 24,
            'source' => $f['source'], 'url' => $releaseUrl, 'text' => $rel['body'],
            'tag' => $rel['tag'], 'publishedAt' => $rel['publishedAt']]);
        return $rel + ['url' => $releaseUrl, 'fetchedAt' => threeu_now_iso()];
    }


    /**
     * Spellings of a ref: the ref and its v twin, each with the missing `.0`
     * fields (`8.39` -> `v8.39.0`). Nothing else is guessed.
     * @return string[]
     */
    public static function tagSpellings(string $tag): array {
        $tag = trim($tag);
        if ($tag === '') return [];
        // only a leading v before a digit toggles: `version-4.0` has no v prefix
        $twin = $tag;
        if (preg_match('/^v\d/', $tag) === 1) {
            $twin = substr($tag, 1);
        } elseif (!str_starts_with($tag, 'v')) {
            $twin = 'v' . $tag;
        }
        $bases = array_values(array_unique([$tag, $twin]));
        $out = $bases;
        foreach ($bases as $b) {
            foreach (self::patchSuffixes($b) as $suffix) $out[] = $b . $suffix;
        }
        return array_values(array_unique($out));
    }

    /** Suffixes for missing fields: X.Y -> ['.0'], X -> ['.0.0', '.0'], else none. */
    private static function patchSuffixes(string $v): array {
        if (preg_match('/^v?\d+\.\d+$/', $v) === 1) return ['.0'];
        if (preg_match('/^v?\d+$/', $v) === 1) return ['.0.0', '.0'];
        return [];
    }

    /**
     * The tags on commit $sha (full or abbreviated) among the repo's newest 100
     * (ghtags:<repo>, 24 h). A miss refetches the list once it is an hour old:
     * a new build is a new tag, and an untagged commit must not cost every click.
     * @return string[]
     */
    public function tagsForCommit(string $repo, string $sha): array {
        $sha = strtolower(trim($sha));
        if (!self::isRepo($repo) || preg_match('/^[0-9a-f]{7,40}$/', $sha) !== 1) return [];
        $key = "ghtags:{$repo}";
        $find = function ($tags) use ($sha): array {
            $out = [];
            foreach ((array)$tags as $name => $commit) {
                if (str_starts_with((string)$commit, $sha)) $out[] = (string)$name;
            }
            return $out;
        };
        $hit = $this->cacheFresh($key);
        if ($hit !== null) {
            if (($hit['error'] ?? null) !== null) return [];
            $names = $find($hit['tags'] ?? []);
            $age = time() - (strtotime((string)($hit['fetchedAt'] ?? '')) ?: 0);
            if ($names !== [] || $age < 3600) return $names;
        }
        $f = self::forge($repo);
        $res = $this->fetch($f['api'] . '/tags?' . $f['page'] . '=100');
        if ($res === false) return [];
        $code = (int)($res['code'] ?? 0);
        if ($code === 403 || $code === 429) {
            $this->noteFailure($key, $repo, "listing {$repo} tags", $res);
            return [];
        }
        if ($code >= 400) return [];
        $tags = [];
        $doc = json_decode((string)($res['body'] ?? ''), true);
        foreach (is_array($doc) ? $doc : [] as $t) {
            $name = is_array($t) ? (string)($t['name'] ?? '') : '';
            $commit = is_array($t) ? strtolower((string)($t['commit']['sha'] ?? '')) : '';
            if ($name !== '' && $commit !== '' && !isset($tags[$name])) $tags[$name] = $commit;
        }
        // an object, so a numeric tag name never turns the map into a JSON list
        $this->cachePut($key, ['fetchedAt' => threeu_now_iso(), 'ttlHours' => 24, 'tags' => (object)$tags]);
        return $find($tags);
    }

    /** The release tagged exactly $tag, never a draft. */
    private static function exactInList(array $list, string $tag): ?array {
        foreach ($list as $r) {
            if (is_array($r) && (string)($r['tag'] ?? '') === $tag && empty($r['draft'])) return $r;
        }
        return null;
    }

    private static function fromList(array $list, string $tag): ?array {
        $spellings = self::tagSpellings($tag);
        // an exact spelling first: never ambiguous
        if ($spellings !== []) {
            foreach ($list as $r) {
                if (!is_array($r)) continue;
                $t = (string)($r['tag'] ?? '');
                if (in_array($t, $spellings, true) && self::stableRelease($r)) return $r;
            }
        }
        /* then identity: same channel and core, stable (`version-6.4.4.10685` finds
           `6.4.4.10685-ls325`); a wanted build must be the release's build, so
           `0.13.0-r3-nginx` finds `0.13.0-r3`, never `0.13.0-r4` or plain `0.13.0` */
        $want = Version::tagIdentity($tag);
        if ($want['core'] === null || $want['prerelease']) return null;
        $wantBuild = Version::suffixNumbers($tag);
        foreach ($list as $r) {
            if (!is_array($r) || !self::stableRelease($r)) continue;
            $id = Version::tagIdentity((string)($r['tag'] ?? ''));
            if (!self::coreSame($id['core'], $want['core'])) continue;
            if ($id['channel'] !== $want['channel']) continue;
            $build = Version::suffixNumbers((string)($r['tag'] ?? ''));
            if ($wantBuild !== [] && $build !== $wantBuild) continue;
            return $r;
        }
        return null;
    }

    /** Equal, or the longer is the shorter plus `.0` fields (`8.39` = `8.39.0`). */
    private static function coreSame(?string $a, ?string $b): bool {
        if ($a === null || $b === null) return false;
        if ($a === $b) return true;
        $short = strlen($a) < strlen($b) ? $a : $b;
        $long = ($short === $a) ? $b : $a;
        if (!str_starts_with($long, $short . '.')) return false;
        return trim(substr($long, strlen($short)), '.0') === '';
    }

    /** Not a draft or pre-release, and no channel word in the tag. */
    private static function stableRelease(array $r): bool {
        if (!empty($r['prerelease']) || !empty($r['draft'])) return false;
        return Version::stableTag((string)($r['tag'] ?? ''));
    }

    /** What GitHub shows for an empty release body: the tag and the tagged commit's subject. */
    private function emptyBodyText(string $repo, string $tag): ?string {
        if ($tag === '' || !self::isRepo($repo)) return null;
        $key = "ghcommit:{$repo}:{$tag}";
        $raw = $this->cacheFresh($key);
        if ($raw !== null) {
            if (($raw['error'] ?? null) !== null) return null;
            if (isset($raw['text'])) return (string)$raw['text'];
        }
        $f = self::forge($repo);
        $url = $f['api'] . '/' . $f['commit'] . rawurlencode($tag);
        $res = $this->fetch($url);
        if ($res === false) return null;
        if ((int)$res['code'] === 403 || (int)$res['code'] === 429) {
            $this->noteFailure($key, $repo, "reading {$repo} commit {$tag}", $res);
            return null;
        }
        if ((int)$res['code'] >= 400) return null;
        $data = json_decode((string)($res['body'] ?? ''), true);
        $msg = is_array($data) ? (string)($data['commit']['message'] ?? '') : '';
        $subject = trim((string)(explode("\n", $msg)[0] ?? ''));
        if ($subject === '') return null;
        $text = $tag . "\n\n" . $subject;
        $this->cachePut($key, ['fetchedAt' => threeu_now_iso(), 'ttlHours' => 24, 'text' => $text]);
        return $text;
    }

    /** The newest stable release with a body; the newest stable one when none has text. */
    private static function newestWithNotes(?array $list): ?array {
        if ($list === null) return null;
        foreach ($list as $r) {
            if (!is_array($r) || !self::stableRelease($r)) continue;
            if (trim((string)($r['body'] ?? '')) !== '') return $r;
        }
        return self::newestStable($list);
    }

    private static function newestStable(?array $list): ?array {
        if ($list === null) return null;
        foreach ($list as $r) {
            if (is_array($r) && self::stableRelease($r)) return $r;
        }
        return null;
    }



    /**
     * The row's GitHub or Codeberg repo: the OCI source label, else the template's <Project>.
     * The version and the changelog both resolve through here, so they agree.
     */
    public static function containerRepo(array $row): ?string {
        foreach ([$row['imageSourceRepo'] ?? null, $row['projectUrl'] ?? null] as $candidate) {
            $slug = self::repoSlug(is_string($candidate) ? $candidate : null);
            if ($slug !== null) return $slug;
        }
        return null;
    }

    /** @return string[] the label's repo, then the template's */
    private static function resolvedRepos(array $row): array {
        return array_values(array_unique(array_filter(
            [self::containerRepo($row), self::containerRepoProject($row)],
            fn ($r) => is_string($r) && $r !== '')));
    }

    /**
     * Why the cache proves there is nothing to show: 'notfound' (the repo 404s) or
     * 'noreleases' (no stable release), else null. get-status and get-changelog
     * carry the same string, so a row reads the same either way.
     */
    public function nothingCause(array $row): ?string {
        $repos = self::resolvedRepos($row);
        if ($repos === []) return null;
        $notfound = false;
        $empty = false;
        $unproven = false;
        foreach ($repos as $repo) {
            $entry = $this->cacheFresh("ghlist:{$repo}");
            if ($entry === null) { $unproven = true; continue; }
            $error = (string)($entry['error'] ?? '');
            if ($error === 'notfound') { $notfound = true; continue; }
            if ($error === 'empty') { $empty = true; continue; }
            $releases = is_array($entry['releases'] ?? null) ? $entry['releases'] : [];
            $stable = null;
            foreach ($releases as $r) {
                if (is_array($r) && self::stableRelease($r)) { $stable = $r; break; }
            }
            if ($stable === null) { $empty = true; continue; }
            // a stable release is cached: there may be text
            return null;
        }
        if ($unproven) return null;
        // a dead repo is the more actionable answer
        return $notfound ? 'notfound' : ($empty ? 'noreleases' : null);
    }

    /** The cache proves there is nothing to show, or the row has no repo. */
    public function knownNothing(array $row): bool {
        if (self::resolvedRepos($row) === []) return true;
        return $this->nothingCause($row) !== null;
    }

    /** The repo link: the source label unless the cache knows it 404s, then <Project>. Cache only. */
    public function shownRepoUrl(array $row): ?string {
        $label = isset($row['imageSourceRepo']) && is_string($row['imageSourceRepo'])
            ? $row['imageSourceRepo'] : null;
        $project = isset($row['projectUrl']) && is_string($row['projectUrl'])
            ? $row['projectUrl'] : null;
        $slug = self::repoSlug($label);
        if ($label !== null && ($slug === null || !$this->repoKnownDead($slug))) return $label;
        return $project ?? $label;
    }

    private function repoKnownDead(string $slug): bool {
        foreach (["ghlist:{$slug}", "gh:{$slug}"] as $key) {
            $entry = $this->cacheFresh($key);
            if ($entry !== null && (string)($entry['error'] ?? '') === 'notfound') return true;
        }
        return false;
    }

    /** The template's repo when it differs from containerRepo(): the fallback for a dead label. */
    public static function containerRepoProject(array $row): ?string {
        $slug = self::repoSlug(is_string($row['projectUrl'] ?? null) ? $row['projectUrl'] : null);
        $primary = self::containerRepo($row);
        return ($slug !== null && $slug !== $primary) ? $slug : null;
    }

    /**
     * The repo key a URL or slug names, or null: `owner/repo` on GitHub,
     * `codeberg.org/owner/repo` on Codeberg. The key picks the forge (forge()).
     */
    public static function repoSlug(?string $source): ?string {
        if (!$source) return null;
        $source = trim($source);
        if (preg_match('#^(?:https?://)?(?:www\.)?codeberg\.org[/:]([A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+?)(?:\.git)?/?$#i', $source, $m)) {
            return 'codeberg.org/' . $m[1];
        }
        if (!preg_match('#(?:^|github\.com[/:])([A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+?)(?:\.git)?/?$#', $source, $m)) return null;
        return self::isRepo($m[1]) ? $m[1] : null;
    }

    private static function isRepo(string $repo): bool {
        return (bool)preg_match('#^(?:codeberg\.org/)?[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$#', $repo);
    }

    /**
     * Where a repo key's releases live. Codeberg runs Forgejo, whose API answers
     * GitHub's release, tag, and commit shapes; it names the page size `limit`
     * (it ignores `per_page`) and reads a commit by ref under `git/commits/`.
     * @return array{name:string,log:string,host:string,api:string,web:string,page:string,commit:string,source:string}
     */
    public static function forge(string $repo): array {
        if (str_starts_with($repo, 'codeberg.org/')) {
            $path = substr($repo, strlen('codeberg.org/'));
            return ['name' => 'Codeberg', 'log' => 'codeberg', 'host' => 'codeberg.org',
                    'api' => 'https://codeberg.org/api/v1/repos/' . $path,
                    'web' => 'https://codeberg.org/' . $path,
                    'page' => 'limit', 'commit' => 'git/commits/', 'source' => 'codeberg-releases'];
        }
        return ['name' => 'GitHub', 'log' => 'github', 'host' => 'api.github.com',
                'api' => 'https://api.github.com/repos/' . $repo,
                'web' => 'https://github.com/' . $repo,
                'page' => 'per_page', 'commit' => 'commits/', 'source' => 'github-releases'];
    }

    /** PURE: one release JSON body. */
    public static function parseGhRelease(string $json): ?array {
        $d = json_decode($json, true);
        return is_array($d) ? self::releaseFrom($d) : null;
    }

    /** PURE: the fields the dialog uses. */
    private static function releaseFrom(array $d): ?array {
        if (empty($d['tag_name'])) return null;
        return [
            'tag' => (string)$d['tag_name'],
            'publishedAt' => (string)($d['published_at'] ?? ''),
            'body' => (string)($d['body'] ?? ''),
            'url' => (string)($d['html_url'] ?? ''),
            'prerelease' => !empty($d['prerelease']),
            'draft' => !empty($d['draft']),
        ];
    }

    /**
     * PURE: a /releases body, newest first; entries without a tag are skipped.
     * @return array<int,array{tag:string,publishedAt:string,body:string,url:string}>|null
     */
    public static function parseGhReleases(string $json): ?array {
        $d = json_decode($json, true);
        if (!is_array($d)) return null;
        $out = [];
        foreach ($d as $item) {
            $r = self::releaseFrom(is_array($item) ? $item : []);
            if ($r !== null) $out[] = $r;
        }
        return $out ?: null;
    }

    /**
     * PURE: the stable releases before the shown one, as {tag, publishedAt, text}.
     * @return array<int,array{tag:string,publishedAt:string,text:string}>
     */
    public static function previousReleases(array $list, ?string $tag, ?string $publishedAt): array {
        $cut = strtotime((string)$publishedAt) ?: 0;
        $out = [];
        foreach ($list as $r) {
            if (!is_array($r)) continue;
            if ($tag !== null && $tag !== '' && (string)($r['tag'] ?? '') === $tag) continue;
            if (!self::stableRelease($r)) continue;
            $t = strtotime((string)($r['publishedAt'] ?? '')) ?: 0;
            if ($cut > 0 && $t > $cut) continue;
            $out[] = ['tag' => (string)($r['tag'] ?? ''), 'publishedAt' => (string)($r['publishedAt'] ?? ''),
                      'text' => (string)($r['body'] ?? $r['text'] ?? '')];
        }
        return $out;
    }

    /**
     * The release list (ghlist:<repo>, 24 h) for the dialog's previous releases.
     * $force skips freshness (a check refreshes every list); a forced read that
     * fails keeps an existing success.
     * @return array<int,array{tag:string,publishedAt:string,body:string,url:string}>|null
     */
    public function ghList(string $repo, bool $force = false): ?array {
        $key = "ghlist:{$repo}";
        $raw = $force ? null : $this->cacheFresh($key);
        if ($raw !== null) {
            if (($raw['error'] ?? null) !== null) return null;
            // a list hit dates the notes by when the list was fetched
            $this->lastListAt = (string)($raw['fetchedAt'] ?? '');
            $list = $raw['releases'] ?? null;
            return is_array($list) ? $list : null;
        }
        if (!self::isRepo($repo)) return null;
        $f = self::forge($repo);
        $prior = $force ? $this->cacheEntry($key) : null;
        $keep = $prior !== null && ($prior['error'] ?? null) === null;

        // releases embed their assets and REST cannot project fields: shrink the page instead
        $res = false;
        $asked = [];
        foreach (self::PER_PAGE_LADDER as $perPage) {
            $asked[] = $perPage;
            $res = $this->fetch($f['api'] . '/releases?' . $f['page'] . '=' . $perPage);
            if ($res === false && $this->halted) break;
            if ($res !== false) {
                if ($perPage !== self::PER_PAGE_LADDER[0]) {
                    threeu_log('info', "{$f['log']}: {$repo} needs a smaller page; the "
                        . self::PER_PAGE_LADDER[0] . "-release answer is too large, used {$f['page']}={$perPage}");
                }
                break;
            }
        }
        if ($res === false) {
            if ($this->halted) return null;
            threeu_log('warn', "{$f['log']}: cannot reach {$f['host']} while listing {$repo}: "
                . 'no answer at any page size (' . implode('/', $asked) . '): transport error, timeout, '
                . 'or an answer over the ' . self::MAX_BYTES . ' byte cap');
            /* a repo that fails every size is not retried per click; a test seam never
               writes this entry, so a refusal on purpose cannot poison the live cache */
            if ($this->fetcher === null && $this->transport === null && !$keep) {
                $this->cachePutError($key, 'unreachable', 1);
            }
            return null;
        }
        $code = (int)($res['code'] ?? 400);
        if ($code === 403 || $code === 429) {
            $this->noteFailure($key, $repo, "listing {$repo}", $res, !$keep);
            return null;
        }
        if ($code === 404) {
            threeu_log('warn', "{$f['log']}: {$repo} answers 404 (private or deleted repository); "
                . 'the changelog falls back to the template project');
            // a label can name a private or deleted repo: pay the 404 once, not per click
            $this->cachePutError($key, 'notfound', 6);
            return null;
        }
        if ($code >= 400) {
            threeu_log('warn', "{$f['log']}: {$repo} release list answered HTTP {$code}");
            return null;
        }
        $list = self::parseGhReleases((string)$res['body']);
        if ($list === null) {
            // no releases at all: known without a fetch for a while
            $this->cachePutError($key, 'empty', 6);
            return null;
        }
        $this->lastListAt = threeu_now_iso();
        $this->cachePut($key, ['fetchedAt' => $this->lastListAt, 'ttlHours' => 24, 'releases' => $list]);
        return $list;
    }

    /**
     * The identity a row's lookup uses: a version-shaped value as is; any other
     * value is a tag (`management`); a digest token (`latest:423752`) names its tag
     * before the colon.
     */
    public static function wantedTag(string $recorded): string {
        $v = trim($recorded);
        if ($v === '') return '';
        if (Version::shaped($v)) return $v;
        $colon = strpos($v, ':');
        return $colon === false ? $v : trim(substr($v, 0, $colon));
    }

    /**
     * The GitHub or Codeberg release notes of the row's repo, or null; never fails the row.
     * @param array $row container row with imageSourceRepo/projectUrl
     */
    public function forContainer(array $row): ?array {
        $repo = self::containerRepo($row);
        if ($repo !== null) {
            // the release the check recorded, never a newer one
            $want = self::wantedTag((string)($row['upstreamVersion'] ?? ''));
            // the list is fetched anyway for the previous releases: match it locally first
            $list = $this->ghList($repo);
            if ($list === null) {
                // the label's repo gave nothing: retry once with the template's
                $alt = self::containerRepoProject($row);
                if ($alt !== null) {
                    $repo = $alt;
                    $list = $this->ghList($repo);
                }
            }
            // a matched release is the changelog even with no notes; only a miss falls back, and says so
            $match = null;
            /* the build names its own release: the commit it was built from (the
               revision label) is a tag's commit, and its version label is a tag */
            $rev = (string)($row['upstreamRevision'] ?? '');
            if ($rev !== '' && $list !== null) {
                $names = $this->tagsForCommit($repo, $rev);
                foreach ($names as $n) {
                    if (($match = self::exactInList($list, $n)) !== null) break;
                }
                if ($match === null && $names !== []) $match = $this->ghRelease($repo, $names[0], [$names[0]]);
            }
            $label = (string)($row['upstreamLabel'] ?? '');
            if ($match === null && $label !== '' && $list !== null) $match = self::exactInList($list, $label);
            if ($match === null && $want !== '') {
                if ($list !== null) $match = self::fromList($list, $want);
                if ($match === null) {
                    // a version is probed in two spellings (the list covers the rest), a plain tag literally
                    $probe = !Version::shaped($want) ? [$want]
                        : ($list === null ? null : self::probeSpellings($want));
                    $match = $this->ghRelease($repo, $want, $probe);
                }
            }
            $rel = $match;
            if ($rel === null) {
                // a miss takes the newest stable release in hand, then /releases/latest
                if ($want !== '' && $list !== null) $rel = self::newestStable($list);
                if ($rel === null) $rel = $this->ghLatest($repo);
            }
            if ($rel !== null) {
                /* a stand-in with no body shows what GitHub shows (tag and commit subject),
                   else an older release with notes; a matched release is never swapped */
                $body = (string)($rel['body'] ?? '');
                if ($match === null && trim($body) === '') {
                    $synth = $this->emptyBodyText($repo, (string)($rel['tag'] ?? ''));
                    if ($synth !== null) {
                        $body = $synth;
                    } elseif ($list !== null) {
                        $alt = self::newestWithNotes($list);
                        if ($alt !== null) { $rel = $alt; $body = (string)($alt['body'] ?? ''); }
                    }
                }
                // when these notes were fetched, never when the dialog opened
                $fetchedAt = (string)($rel['fetchedAt'] ?? '');
                if ($fetchedAt === '') { $fetchedAt = $this->lastListAt; }
                if ($fetchedAt === '') { $fetchedAt = threeu_now_iso(); }
                $justFetched = self::fetchedJustNow($fetchedAt);
                $f = self::forge($repo);
                $doc = ['source' => $f['source'],
                        'fresh' => $justFetched,
                        'url' => ($rel['url'] ?? '') !== ''
                            ? $rel['url']
                            : $f['web'] . '/releases/tag/'
                              . rawurlencode((string)($rel['tag'] ?? 'latest')),
                        'fetchedAt' => $fetchedAt, 'text' => $body,
                        'tag' => $rel['tag'] ?? null,
                        'publishedAt' => $rel['publishedAt'] ?? null];
                if ($match === null) {
                    $doc['fallback'] = 'newest-release';
                    if ($want !== '') $doc['wanted'] = $want;
                }
                // no notes for the release asked for is the answer: never another version's
                if (trim((string)$body) === '') { $doc['reason'] = 'nonotes'; }
                // best effort: a rate-limited list just omits the history
                $prevList = $list !== null ? $list : $this->ghList($repo);
                if ($prevList !== null) {
                    $prev = self::previousReleases($prevList, $rel['tag'] ?? null, $rel['publishedAt'] ?? null);
                    if ($prev !== []) $doc['previous'] = $prev;
                }
                return $doc;
            }
        }
        return null;
    }

}
