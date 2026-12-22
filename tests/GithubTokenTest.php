<?php
/**
 * GithubTokenTest — the optional GitHub API token (rate-limit relief):
 *  - the settings schema and validation (default empty string, string only,
 *    no other subkey) and the merge with defaults (saved settings without a github
 *    key load against the shipped defaults);
 *  - the fetch layer: `Authorization: Bearer` on api.github.com requests when
 *    a token is set, nothing when it is empty, and never on another host;
 *  - the Check / Changelog plumbing that carries the settings token down to
 *    the fetch layer.
 * The token literal below is an obvious placeholder, never a real credential.
 */
final class GithubTokenTest {
    /** A placeholder that cannot be mistaken for a real GitHub PAT. */
    private const TOKEN = 'TESTTOKEN0123456789';
    private const DAY = 86400;

    /** The shipped defaults — the real schema, so the test tracks it. */
    private static function defaults(): array {
        return threeu_json_read(dirname(__DIR__) . '/source/default-settings.json') ?? [];
    }

    private static function config(?array $userSettings = null): Config {
        $dir = threeu_tmpdir('github-config');
        $defaultsFile = $dir . '/default-settings.json';
        $userFile = $dir . '/settings.json';
        file_put_contents($defaultsFile, json_encode(self::defaults()));
        if ($userSettings !== null) file_put_contents($userFile, json_encode($userSettings));
        return new Config($defaultsFile, $userFile);
    }

    /** The schema: an empty-string default, a settable token, a merge with the defaults. */
    public static function testSchemaAndDefaultMerge(): void {
        $s = self::config()->load();
        T::eq('', $s['github']['token'], 'the shipped default token is an empty string');
        T::ok(!isset(Config::validate($s)['errors']['github.token']), 'the default validates');
        T::eq([], self::config()->warnings, 'github is a known top-level key (no warning)');

        // a saved file without a github key merges with the defaults
        $partial = self::config(['version' => 1])->load();
        T::eq('', $partial['github']['token'], 'a file without a github key gets the default token');

        // a non-empty string token is legal
        $with = $s;
        $with['github']['token'] = self::TOKEN;
        T::ok(!isset(Config::validate($with)['errors']['github.token']), 'a string token is accepted');
    }

    /** Validation refuses a non-string token and an unknown subkey. */
    public static function testValidationRefusesBadToken(): void {
        $base = self::config()->load();
        $errors = function (array $github) use ($base) {
            $s = $base;
            $s['github'] = $github;
            return Config::validate($s)['errors'];
        };
        T::ok(isset($errors(['token' => 12345])['github.token']), 'an integer token is rejected');
        T::ok(isset($errors(['token' => ['x']])['github.token']), 'an array token is rejected');
        T::ok(isset($errors(['token' => null])['github.token']), 'a null token is rejected');
        $e = $errors(['token' => '', 'extra' => 'x']);
        T::ok(isset($e['github.extra']), 'an unknown github subkey is rejected');
        T::ok(!isset($e['github.token']), 'the sibling token stays valid');
        T::ok($errors([1]) !== [], 'a list is not a valid github section');
        $scalar = $base;
        $scalar['github'] = 'nope';
        T::ok(isset(Config::validate($scalar)['errors']['github']), 'a scalar github section is rejected');

        // save refuses the bad object and writes nothing
        $dir = threeu_tmpdir('github-refuse');
        file_put_contents($dir . '/default-settings.json', json_encode(self::defaults()));
        $c = new Config($dir . '/default-settings.json', $dir . '/settings.json');
        $bad = $base;
        $bad['github']['token'] = 42;
        $r = $c->save($bad);
        T::ok(!$r['ok'] && isset($r['errors']['github.token']), 'save refuses a non-string token');
        T::ok(!is_file($dir . '/settings.json'), 'a refused save writes nothing');
        threeu_rrmdir($dir);
    }

    /** The fetch layer: the header appears on the GitHub API host only. */
    public static function testFetchHeadersGithubOnly(): void {
        $gh = 'https://api.github.com/repos/acme/widget/releases/latest';
        T::eq([], threeu_fetch_headers($gh, ''), 'an empty token sends no header');
        T::eq(['Authorization: Bearer ' . self::TOKEN], threeu_fetch_headers($gh, self::TOKEN),
            'a set token sends the bearer header on api.github.com');
        T::eq(['Authorization: Bearer ' . self::TOKEN], threeu_fetch_headers('https://API.GitHub.com/repos/a/b', self::TOKEN),
            'the API host match ignores letter case');
        T::eq([], threeu_fetch_headers('https://example.com/thing.plg', self::TOKEN),
            'another host never receives the header');
        T::eq([], threeu_fetch_headers('https://raw.githubusercontent.com/acme/widget/main/x', self::TOKEN),
            'raw.githubusercontent.com is not the API host');
        /* the token is a credential: it never travels over cleartext, even to
           the right host (a pluginURL or any caller-supplied URL can be http) */
        T::eq([], threeu_fetch_headers('http://api.github.com/repos/a/b', self::TOKEN),
            'an http:// API URL receives no Authorization header');
        T::eq(['Authorization: Bearer ' . self::TOKEN],
            threeu_fetch_headers('HTTPS://API.GitHub.com/repos/a/b', self::TOKEN),
            'the scheme match ignores letter case too');
    }

    /** threeu_fetch hands the headers to the transport; the seam captures them. */
    public static function testFetchAttachesHeaderViaTransport(): void {
        $seen = [];
        $transport = function (string $url, array $headers, int $timeout, int $maxBytes) use (&$seen) {
            $seen[] = [$url, $headers, $timeout, $maxBytes];
            return ['body' => '{}', 'code' => 200];
        };
        $gh = 'https://api.github.com/repos/acme/widget/releases/latest';
        $res = threeu_fetch($gh, 7, 4096, self::TOKEN, $transport);
        T::eq(200, $res['code'], 'the transport result is returned unchanged');
        T::eq([$gh, ['Authorization: Bearer ' . self::TOKEN], 7, 4096], $seen[0],
            'the fetch layer attaches the bearer header and forwards timeout/cap');
        threeu_fetch($gh, 10, 1048576, '', $transport);
        T::eq([], $seen[1][1], 'an empty token sends exactly the pre-token headers (none)');
        threeu_fetch('https://example.com/notes.xml', 10, 1048576, self::TOKEN, $transport);
        T::eq([], $seen[2][1], 'a non-GitHub URL is never sent the header');
        T::eq(false, threeu_fetch('ftp://example.com/x', 10, 1048576, self::TOKEN, $transport),
            'a non-http scheme is refused before the transport runs');
        threeu_fetch('http://api.github.com/repos/a/b', 10, 1048576, self::TOKEN, $transport);
        T::eq([], $seen[3][1], 'an http API URL is fetched without the token, never with it');
        T::eq(4, count($seen), 'the refused scheme never reached the transport');
    }

    /** Check and Changelog carry the configured token down to the fetch layer. */
    public static function testCheckAndChangelogCarryToken(): void {
        // Changelog: no injected fetcher, so the token travels with the request;
        // the transport captures the headers the real fetch would send.
        $dir = threeu_tmpdir('github-changelog');
        $seen = [];
        $transport = function (string $url, array $headers) use (&$seen) {
            $seen[] = [$url, $headers];
            return ['body' => json_encode(['tag_name' => 'v9.9.9',
                        'published_at' => '2026-10-01T00:00:00Z', 'body' => 'notes']), 'code' => 200];
        };
        $c = new Changelog(['cacheFile' => $dir . '/cache.json', 'stateDir' => $dir],
            null, self::TOKEN, $transport);
        $rel = $c->ghLatest('acme/widget');
        T::eq('v9.9.9', $rel['tag'] ?? null, 'the GitHub release is still parsed');
        T::eq('https://api.github.com/repos/acme/widget/releases/latest', $seen[0][0] ?? null,
            'the GitHub API URL is the one fetched');
        T::eq(['Authorization: Bearer ' . self::TOKEN], $seen[0][1] ?? null,
            'Changelog sends the configured token to the fetch layer');

        // Check: the settings token reaches the network probe.
        $dir2 = threeu_tmpdir('github-check');
        $settings = self::defaults();
        $settings['github']['token'] = self::TOKEN;
        file_put_contents($dir2 . '/default-settings.json', json_encode($settings));
        $seen2 = [];
        $transport2 = function (string $url, array $headers) use (&$seen2) {
            $seen2[] = [$url, $headers];
            return ['body' => '', 'code' => 200];
        };
        $check = new Check(['defaultsFile' => $dir2 . '/default-settings.json',
                            'settingsFile' => $dir2 . '/settings.json'],
            null, null, $transport2);
        T::ok($check->selftestNetwork(), 'selftestNetwork answers true on a successful probe');
        T::eq([['https://api.github.com/rate_limit', ['Authorization: Bearer ' . self::TOKEN]]], $seen2,
            'Check forwards the settings token to the fetch layer');

        threeu_rrmdir($dir);
        threeu_rrmdir($dir2);
    }

    /** selftestToken reports how the API sees the token: not set, authenticated, rejected. */
    public static function testSelftestTokenReportsAuthState(): void {
        $dir = threeu_tmpdir('github-selftest');
        $defaultsFile = $dir . '/default-settings.json';
        $settingsFile = $dir . '/settings.json';

        // no token: neutral "not set" (the token is optional), never a failure
        file_put_contents($defaultsFile, json_encode(self::defaults()));
        $unset = new Check(['defaultsFile' => $defaultsFile, 'settingsFile' => $settingsFile],
            null, fn (string $url) => ['body' => '', 'code' => 200]);
        [$ok, $msg] = $unset->selftestToken();
        T::eq(null, $ok, 'an unset token is neutral (the token is optional)');
        T::ok(str_contains($msg, 'not set'), 'and says not set');

        // a set token that authenticates: 200 with the core limit
        $auth = self::defaults();
        $auth['github']['token'] = self::TOKEN;
        file_put_contents($defaultsFile, json_encode($auth));
        $okCheck = new Check(['defaultsFile' => $defaultsFile, 'settingsFile' => $settingsFile],
            null, fn (string $url) => ['body' => '{"resources":{"core":{"limit":5000}}}', 'code' => 200]);
        [$ok2, $msg2] = $okCheck->selftestToken();
        T::eq(true, $ok2, 'an authenticating token is OK');
        T::ok(str_contains($msg2, 'OK'), 'and says OK');

        // a rejected token: 401 — a real misconfiguration
        $rej = new Check(['defaultsFile' => $defaultsFile, 'settingsFile' => $settingsFile],
            null, fn (string $url) => ['body' => '{"message":"Bad credentials"}', 'code' => 401]);
        [$ok3, $msg3] = $rej->selftestToken();
        T::eq(false, $ok3, 'a rejected token is a failure');
        T::ok(str_contains($msg3, '401'), 'and the message names the rejection');

        // an unreachable probe is neutral: it is not a token verdict
        $down = new Check(['defaultsFile' => $defaultsFile, 'settingsFile' => $settingsFile],
            null, fn (string $url) => false);
        [$ok4, $msg4] = $down->selftestToken();
        T::eq(null, $ok4, 'an unreachable probe is neutral');
        T::ok(str_contains($msg4, 'unreachable'), 'and says unreachable');

        // the expiry and each classic scope 3U does not need: warnings, not a failure
        $exp = gmdate('Y-m-d H:i:s', time() + 40 * 86400 + 3600) . ' UTC';
        $scoped = new Check(['defaultsFile' => $defaultsFile, 'settingsFile' => $settingsFile],
            null, fn (string $url) => ['body' => '{"resources":{"core":{"limit":5000}}}', 'code' => 200,
                'headers' => ['github-authentication-token-expiration' => $exp, 'x-oauth-scopes' => 'repo, workflow']]);
        [$ok5, $msg5, $warn5] = $scoped->selftestToken();
        T::eq(true, $ok5, 'a token with extra scopes still passes');
        T::ok(str_contains($msg5, 'expires ' . substr($exp, 0, 10) . ' (40 days left)'), 'the message adds the expiry');
        T::eq(3, count($warn5), 'one warning per extra scope, then the fix');
        T::ok(str_starts_with($warn5[0], 'scope repo: '), 'each names the scope');
        $never = new Check(['defaultsFile' => $defaultsFile, 'settingsFile' => $settingsFile],
            null, fn (string $url) => ['body' => '{}', 'code' => 200, 'headers' => ['x-oauth-scopes' => '']]);
        [$ok6, $msg6, $warn6] = $never->selftestToken();
        T::eq([true, true, []], [$ok6, str_contains($msg6, 'never expires'), $warn6],
            'no expiry header: never expires; no scopes: no warning');

        threeu_rrmdir($dir);
    }

    /** selftestDockerhubToken reports how Docker Hub sees the credential. */
    public static function testSelftestDockerhubTokenReportsAuthState(): void {
        $dir = threeu_tmpdir('github-selftest-dh');
        $defaultsFile = $dir . '/default-settings.json';
        $settingsFile = $dir . '/settings.json';

        // no token: neutral "not set", never a failure
        file_put_contents($defaultsFile, json_encode(self::defaults()));
        $unset = new Check(['defaultsFile' => $defaultsFile, 'settingsFile' => $settingsFile],
            null, fn (string $url) => ['body' => '', 'code' => 200]);
        [$ok, $msg] = $unset->selftestDockerhubToken();
        T::eq(null, $ok, 'an unset Docker Hub token is neutral (it is optional)');
        T::ok(str_contains($msg, 'not set'), 'and says not set');

        // a token without its username cannot authenticate
        $half = self::defaults();
        $half['dockerhub']['token'] = self::TOKEN;
        file_put_contents($defaultsFile, json_encode($half));
        $noUser = new Check(['defaultsFile' => $defaultsFile, 'settingsFile' => $settingsFile],
            null, fn (string $url) => ['body' => '', 'code' => 200]);
        [$ok1, $msg1] = $noUser->selftestDockerhubToken();
        T::eq(false, $ok1, 'a token without a username cannot authenticate');
        T::ok(str_contains($msg1, 'username'), 'and the message names the missing username');

        // a full credential Docker Hub accepts: 200 with a pull token
        $auth = self::defaults();
        $auth['dockerhub']['username'] = 'tester';
        $auth['dockerhub']['token'] = self::TOKEN;
        file_put_contents($defaultsFile, json_encode($auth));
        $okCheck = new Check(['defaultsFile' => $defaultsFile, 'settingsFile' => $settingsFile],
            null, fn (string $url) => ['body' => '{"token":"x"}', 'code' => 200]);
        [$ok2, $msg2] = $okCheck->selftestDockerhubToken();
        T::eq(true, $ok2, 'an accepted Docker Hub credential is OK');
        T::ok(str_contains($msg2, 'OK'), 'and says OK');

        // a rejected credential: 401
        $rej = new Check(['defaultsFile' => $defaultsFile, 'settingsFile' => $settingsFile],
            null, fn (string $url) => ['body' => '{"message":"unauthorized"}', 'code' => 401]);
        [$ok3, $msg3] = $rej->selftestDockerhubToken();
        T::eq(false, $ok3, 'a rejected Docker Hub credential is a failure');
        T::ok(str_contains($msg3, '401'), 'and the message names the rejection');

        threeu_rrmdir($dir);
    }

    /** The Docker Hub credential is a username + token pair, sent to Docker Hub as Basic. */
    public static function testDockerhubToken(): void {
        $s = self::config()->load();
        T::eq('', $s['dockerhub']['token'], 'the shipped default dockerhub token is empty');
        T::eq('', $s['dockerhub']['username'], 'the shipped default dockerhub username is empty');
        T::ok(!isset(Config::validate($s)['errors']['dockerhub.token']), 'the default validates');
        $bad = $s;
        $bad['dockerhub']['token'] = 123;
        T::ok(isset(Config::validate($bad)['errors']['dockerhub.token']), 'a non-string dockerhub token is rejected');
        $badU = $s;
        $badU['dockerhub']['username'] = 123;
        T::ok(isset(Config::validate($badU)['errors']['dockerhub.username']), 'a non-string dockerhub username is rejected');
        $bad2 = $s;
        $bad2['dockerhub'] = ['token' => '', 'username' => '', 'extra' => 'x'];
        T::ok(isset(Config::validate($bad2)['errors']['dockerhub.extra']), 'an unknown dockerhub subkey is rejected');

        $basic = 'Basic ' . base64_encode('tester:' . self::TOKEN);
        T::eq([], threeu_dockerhub_headers('https://auth.docker.io/token', 'tester', ''), 'a token without a username sends no header');
        T::eq([], threeu_dockerhub_headers('https://auth.docker.io/token', '', self::TOKEN), 'a username without a token sends no header');
        T::eq(['Authorization: ' . $basic], threeu_dockerhub_headers('https://auth.docker.io/token', 'tester', self::TOKEN),
            'a full credential sends the Basic username:token header to the Docker Hub token realm');
        T::eq(['Authorization: ' . $basic], threeu_dockerhub_headers('https://registry-1.docker.io/v2/library/nginx', 'tester', self::TOKEN),
            'the Docker Hub registry host receives it');
        T::eq([], threeu_dockerhub_headers('https://api.github.com/rate_limit', 'tester', self::TOKEN),
            'GitHub never receives the Docker Hub credential');
        T::eq([], threeu_dockerhub_headers('https://ghcr.io/token', 'tester', self::TOKEN),
            'ghcr never receives the Docker Hub credential');
        T::eq([], threeu_dockerhub_headers('http://auth.docker.io/token', 'tester', self::TOKEN),
            'a cleartext Docker Hub URL receives no credential');
    }

    // What one /rate_limit answer says about the token

    public static function testTokenExpiryHeaderShapes(): void {
        T::eq(gmmktime(18, 9, 44, 3, 10, 2027), Check::parseTokenExpiry('2027-03-10 18:09:44 UTC'),
            'a classic token\'s expiry (UTC) parses');
        T::eq(gmmktime(9, 0, 0, 12, 1, 2026), Check::parseTokenExpiry('2026-12-01 10:00:00 +0100'),
            'a fine-grained token\'s expiry (offset) parses to the same instant in UTC');
        T::eq(null, Check::parseTokenExpiry(null), 'an absent header gives no date');
        T::eq(null, Check::parseTokenExpiry('tomorrow'), 'a malformed header gives no date');
        T::eq(null, Check::parseTokenExpiry('2027-02-30 00:00:00 UTC'), 'an impossible date gives no date');
        T::eq(null, Check::parseTokenExpiry('2027-03-10T18:09:44Z'), 'another format is not guessed at');
    }

    public static function testTokenScopesHeader(): void {
        T::eq(null, Check::parseTokenScopes(null), 'no X-OAuth-Scopes header (fine-grained) is null, not "no scopes"');
        T::eq([], Check::parseTokenScopes(''), 'an empty header is a classic token with no scopes');
        T::eq(['repo', 'workflow'], Check::parseTokenScopes('repo, workflow'), 'a list is split and trimmed');
        T::eq(['admin:org'], Check::parseTokenScopes(' Admin:Org ,'), 'names are lowercased, empties dropped');
    }

    public static function testTokenScopeWarnings(): void {
        T::eq([], Check::tokenScopeWarnings([]), 'no scopes: no warning');
        T::eq([], Check::tokenScopeWarnings(null), 'a fine-grained token (no header): no false warning');
        $one = Check::tokenScopeWarnings(['public_repo']);
        T::eq(1, count($one), 'public_repo: one line');
        T::ok(str_contains($one[0], 'write access to your public repositories'), 'which says it can write');
        T::eq(2, count(Check::tokenScopeWarnings(['repo', 'workflow'])), 'repo and workflow: two lines');
        T::ok(str_contains(Check::tokenScopeWarnings(['admin:org'])[0] ?? '', 'full control of org'), 'admin:* names full control');
        T::ok(str_contains(Check::tokenScopeWarnings(['gist'])[0] ?? '', 'more access than reading public release notes needs'),
            'an unlisted scope gets the generic note');
    }

    public static function testTokenProbeAnswers(): void {
        $now = gmmktime(12, 0, 0, 12, 14, 2026);
        $date = gmdate('D, d M Y H:i:s', $now) . ' GMT';
        $res = fn (int $code, array $headers = [], string $body = '{}'): array =>
            ['body' => $body, 'code' => $code, 'headers' => $headers];
        $st = Check::fromTokenProbe($res(200, ['github-authentication-token-expiration' => '2027-03-10 18:09:44 UTC',
            'x-oauth-scopes' => '', 'date' => $date], '{"resources":{"core":{"limit":5000}}}'), $now);
        T::eq(['ok', 5000, 'date', gmmktime(18, 9, 44, 3, 10, 2027), []],
            [$st['result'], $st['limit'], $st['expiry'], $st['expires'], $st['scopes']], 'a classic token with an expiry');
        $never = Check::fromTokenProbe($res(200, ['x-oauth-scopes' => 'public_repo']), $now);
        T::eq(['ok', 'never', ['public_repo']], [$never['result'], $never['expiry'], $never['scopes']],
            'no expiry header: the token never expires');
        T::eq('rejected', Check::fromTokenProbe($res(401, [], '{"message":"Bad credentials"}'), $now)['result'],
            'a 401 is a rejection');
        T::eq('unreachable', Check::fromTokenProbe(false, $now)['result'], 'no answer is unreachable, not a verdict');
        T::eq('error', Check::fromTokenProbe($res(503), $now)['result'], 'another code is an error');
        $suspect = Check::fromTokenProbe($res(200, ['github-authentication-token-expiration' =>
            gmdate('Y-m-d H:i:s', $now + 60) . ' +0000', 'date' => $date]), $now);
        T::eq(['unknown', null], [$suspect['expiry'], $suspect['expires']],
            'an expiry one minute after GitHub\'s own clock is not believed (fine-grained header fault)');
        $bad = Check::fromTokenProbe($res(200, ['github-authentication-token-expiration' => 'soon']), $now);
        T::eq('unknown', $bad['expiry'], 'a malformed expiry is unknown, never "never expires"');
        $fine = Check::fromTokenProbe($res(200, ['github-authentication-token-expiration' => '2027-01-13 12:00:00 +0200']), $now);
        T::eq(null, $fine['scopes'], 'a fine-grained token sends no scopes header');

        // the field verdict: compact state and line, never the token
        T::eq(['state' => 'ok', 'text' => 'Valid'],
            Check::tokenProbeView($res(200, ['github-authentication-token-expiration' =>
                gmdate('Y-m-d H:i:s', $now + 78 * self::DAY + 3600) . ' UTC'],
                '{"resources":{"core":{"limit":5000}}}'), $now),
            'a working token shows Valid');
        T::eq(['state' => 'ok', 'text' => 'Valid'],
            Check::tokenProbeView($res(200, [], '{"resources":{"core":{"limit":5000}}}'), $now),
            'a working token with no expiry header also shows Valid');
        T::eq(['state' => 'error', 'text' => 'Rejected (HTTP 401)'],
            Check::tokenProbeView($res(401, [], '{"message":"Bad credentials"}'), $now),
            'a refusal names the HTTP code');
        T::eq(['state' => 'warn', 'text' => 'GitHub error (HTTP 503)'],
            Check::tokenProbeView($res(503), $now), 'a 5xx is a warning with the code');
        T::eq(['state' => 'warn', 'text' => 'GitHub unreachable; not checked'],
            Check::tokenProbeView(false, $now), 'no answer is a warning');

        // Docker Hub: works, rejected, error, unreachable
        T::eq(['state' => 'ok', 'text' => 'Valid'], Check::dockerTokenProbeView($res(200, [], '{"token":"x"}')),
            'an accepted Docker Hub credential shows Valid');
        T::eq(['state' => 'error', 'text' => 'Rejected (HTTP 401)'],
            Check::dockerTokenProbeView($res(401)), 'a rejected Docker Hub credential names the HTTP code');
        T::eq(['state' => 'error', 'text' => 'Rejected (HTTP 403)'],
            Check::dockerTokenProbeView($res(403)), 'and uses the code GitHub sent, not a fixed one');
        T::eq(['state' => 'warn', 'text' => 'Docker Hub error (HTTP 503)'],
            Check::dockerTokenProbeView($res(503)), 'a Docker Hub error keeps its code');
        T::eq(['state' => 'warn', 'text' => 'Docker Hub unreachable; not checked'],
            Check::dockerTokenProbeView(false), 'no answer from Docker Hub is a warning');
    }

    /** GitHub answers 401 to a request that carried the saved token: one warning, then
     *  the run reads without the token, so release notes still come. */
    public static function testA401DropsTheTokenWithOneWarning(): void {
        $dir = threeu_tmpdir('token-401');
        $seen = [];
        $transport = function (string $url, array $headers) use (&$seen) {
            $seen[] = [$url, $headers];
            if ($headers) return ['body' => '{"message":"Bad credentials"}', 'code' => 401, 'headers' => []];
            return ['body' => json_encode(['tag_name' => 'v2.0.0', 'published_at' => '2026-10-01T00:00:00Z',
                'body' => 'notes', 'html_url' => 'https://github.com/acme/x/releases/tag/v2.0.0']),
                'code' => 200, 'headers' => []];
        };
        $c = new Changelog(['cacheFile' => $dir . '/cache.json', 'stateDir' => $dir], null, self::TOKEN, $transport);
        ob_start();
        $a = $c->ghRelease('acme/widget', 'v2.0.0');
        $b = $c->ghRelease('acme/gadget', 'v2.0.0');
        $out = (string)ob_get_clean();
        T::eq(['notes', 'notes'], [$a['body'] ?? null, $b['body'] ?? null], 'release notes still come, read without the token');
        T::eq(true, $c->tokenRejected(), 'the rejection is known to the caller');
        $warn = array_values(array_filter(T::logLines($out), fn ($l) => $l['level'] === 'warn'));
        T::eq(1, count($warn), 'one warning for the whole run, not one per repo');
        T::ok(str_contains($warn[0]['msg'] ?? '', 'GitHub rejected the saved API token (HTTP 401: mistyped, expired, or revoked). Reading release notes without it.'),
            'it names the token as the cause and says the run continues without it');
        T::ok(!str_contains($out, self::TOKEN), 'the log never holds the token');
        T::eq(3, count($seen), 'one refused request, then each repo read once without it');
        T::eq([], $seen[2][1], 'later requests carry no Authorization header');
        threeu_rrmdir($dir);
    }

    /** A scratch tree for a whole check whose settings hold TOKEN. */
    private static function checkPaths(string $tmp): array {
        @mkdir($tmp . '/flash', 0777, true);
        $settings = self::defaults();
        $settings['github']['token'] = self::TOKEN;
        file_put_contents($tmp . '/flash/settings.json', (string)json_encode($settings));
        return ['stateDir' => $tmp, 'flashDir' => $tmp . '/flash', 'stateFile' => $tmp . '/state.json',
            'cacheFile' => $tmp . '/cache.json', 'lockFile' => $tmp . '/3u.lock',
            'settingsFile' => $tmp . '/flash/settings.json',
            'defaultsFile' => dirname(__DIR__) . '/source/default-settings.json',
            'tmpPlugins' => $tmp . '/staged', 'varLogPlugins' => $tmp . '/installed',
            'updateStatus' => $tmp . '/update-status.json', 'dockerJson' => $tmp . '/docker.json',
            'templatesUser' => $tmp . '/templates-user'];
    }

    /** A whole check with a rejected token: the probe's 401 drops it for the run, once. */
    public static function testCheckRunDropsARejectedToken(): void {
        $tmp = threeu_tmpdir('token-check');
        $paths = self::checkPaths($tmp);
        $executor = fn (string $cmd): array => str_contains($cmd, 'pgrep') ? ["1001\n1002", 0] : ['', 0];
        $fetcher = fn (string $url) => str_contains($url, '/rate_limit')
            ? ['body' => '{"message":"Bad credentials"}', 'code' => 401, 'headers' => []]
            : ['body' => '{}', 'code' => 200, 'headers' => []];
        ob_start();
        (new Check($paths, $executor, $fetcher))->run(false);
        $out = (string)ob_get_clean();
        T::eq(1, substr_count($out, 'rejected the saved API token'), 'the check names the rejection once');
        T::ok(!str_contains($out, self::TOKEN), 'and the log never holds the token');
        threeu_rrmdir($tmp);
    }

    /**
     * A rejected GitHub token sends one Unraid notice per token, not one per
     * check; the notice carries the cause and never the token.
     */
    public static function testCheckNotifiesOnceWhenTheGithubTokenIsRejected(): void {
        $tmp = threeu_tmpdir('token-notify');
        $paths = self::checkPaths($tmp);
        $settings = threeu_json_read($paths['settingsFile']);
        $settings['notify']['enabled'] = true;
        file_put_contents($paths['settingsFile'], (string)json_encode($settings));
        $log = $tmp . '/notify.log';
        $script = $tmp . '/notify-stub';
        file_put_contents($script, "#!/bin/sh\nprintf '%s\\n' \"\$*\" >> " . escapeshellarg($log) . "\nexit 0\n");
        chmod($script, 0755);
        $paths['notifyScript'] = $script;
        $executor = fn (string $cmd): array => str_contains($cmd, 'pgrep') ? ["1001\n1002", 0] : ['', 0];
        $fetcher = fn (string $url) => str_contains($url, '/rate_limit')
            ? ['body' => '{"message":"Bad credentials"}', 'code' => 401, 'headers' => []]
            : ['body' => '{}', 'code' => 200, 'headers' => []];
        $tokenNotices = function () use ($log): array {
            $lines = is_file($log) ? (file($log, FILE_IGNORE_NEW_LINES) ?: []) : [];
            return array_values(array_filter($lines, fn ($l) => str_contains((string)$l, '3U: API Token Rejected')));
        };
        ob_start();
        (new Check($paths, $executor, $fetcher))->run(false);
        ob_end_clean();
        $first = $tokenNotices();
        T::eq(1, count($first), 'one token notice after the broken token is seen');
        T::ok(str_contains($first[0] ?? '', 'GitHub rejected the saved API token (HTTP 401)')
            && !str_contains((string)file_get_contents($log), self::TOKEN),
            'it names the cause and never the token');
        $sig = threeu_json_read($tmp . '/notify-sig.json') ?? [];
        T::eq(true, isset($sig['token-github']) && str_contains((string)$sig['token-github'], Notify::tokenPrint(self::TOKEN)),
            'the notice is recorded by token fingerprint');

        ob_start();
        (new Check($paths, $executor, $fetcher))->run(false);
        ob_end_clean();
        T::eq(1, count($tokenNotices()), 'the same broken token does not notify again on the next check');
        threeu_rrmdir($tmp);
    }

    /** One api.php call against the CLI harness with a fetch fixture; returns
     *  [doc, raw]. $fixture maps URL substrings to responses (false: no answer). */
    private static function apiCall(string $dir, array $body, ?array $fixture): array {
        $root = dirname(__DIR__);
        $env = 'THREEU_API_TEST=1 THREEU_PLUGIN_DIR=' . escapeshellarg($root . '/source')
            . ' THREEU_STATE_DIR=' . escapeshellarg($dir) . ' THREEU_FLASH_DIR=' . escapeshellarg($dir);
        if ($fixture !== null) {
            file_put_contents($dir . '/fixture.json', (string)json_encode($fixture));
            $env .= ' THREEU_FETCH_FIXTURE=' . escapeshellarg($dir . '/fixture.json');
        }
        $p = proc_open($env . ' ' . escapeshellarg($root . '/tools/php') . ' ' . escapeshellarg($root . '/source/api.php'),
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', $dir . '/api.stderr', 'w']], $pipes);
        fwrite($pipes[0], (string)json_encode($body));
        fclose($pipes[0]);
        $out = (string)stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        proc_close($p);
        $doc = json_decode($out, true);
        return [is_array($doc) ? $doc : [], $out];
    }

    /** The probe-token action: a typed GitHub or Docker Hub token is tried at once,
     *  nothing is stored or logged, and the field gets a compact state and line. */
    public static function testProbeTokenAction(): void {
        $exp = gmdate('Y-m-d H:i:s', time() + 86 * self::DAY + 3600) . ' UTC';
        $cases = [
            'github 200 with expiry' => [['kind' => 'github', 'token' => self::TOKEN],
                ['rate_limit' => ['code' => 200, 'headers' => ['github-authentication-token-expiration' => $exp],
                    'body' => '{"resources":{"core":{"limit":5000}}}']],
                ['ok', true], 'Valid'],
            'github 200 without expiry' => [['kind' => 'github', 'token' => self::TOKEN],
                ['rate_limit' => ['code' => 200, 'headers' => [], 'body' => '{"resources":{"core":{"limit":5000}}}']],
                ['ok', true], 'Valid'],
            'github 401' => [['kind' => 'github', 'token' => self::TOKEN],
                ['rate_limit' => ['code' => 401, 'body' => '{"message":"Bad credentials"}']],
                ['error', true], 'Rejected (HTTP 401)'],
            'github 503' => [['kind' => 'github', 'token' => self::TOKEN],
                ['rate_limit' => ['code' => 503, 'body' => '{}']],
                ['warn', true], 'GitHub error (HTTP 503)'],
            'github no answer' => [['kind' => 'github', 'token' => self::TOKEN],
                ['rate_limit' => false],
                ['warn', true], 'GitHub unreachable; not checked'],
            'dockerhub works' => [['kind' => 'dockerhub', 'token' => self::TOKEN, 'username' => 'tester'],
                ['auth.docker.io' => ['code' => 200, 'body' => '{"token":"x"}']],
                ['ok', true], 'Valid'],
            'dockerhub rejected' => [['kind' => 'dockerhub', 'token' => self::TOKEN, 'username' => 'tester'],
                ['auth.docker.io' => ['code' => 401, 'body' => '{"details":"incorrect auth"}']],
                ['error', true], 'Rejected (HTTP 401)'],
            'dockerhub 503' => [['kind' => 'dockerhub', 'token' => self::TOKEN, 'username' => 'tester'],
                ['auth.docker.io' => ['code' => 503, 'body' => '{}']],
                ['warn', true], 'Docker Hub error (HTTP 503)'],
            'dockerhub no answer' => [['kind' => 'dockerhub', 'token' => self::TOKEN, 'username' => 'tester'],
                ['auth.docker.io' => false],
                ['warn', true], 'Docker Hub unreachable; not checked'],
            'dockerhub no username' => [['kind' => 'dockerhub', 'token' => self::TOKEN], null,
                ['warn', true], 'Enter your Docker Hub username'],
        ];
        foreach ($cases as $name => [$body, $fixture, [$state, $hasText], $needle]) {
            $dir = threeu_tmpdir('token-probe');
            [$doc, $raw] = self::apiCall($dir, ['action' => 'probe-token'] + $body, $fixture);
            T::eq([true, $state, $hasText], [$doc['ok'] ?? null, $doc['data']['state'] ?? null,
                is_string($doc['data']['text'] ?? null) && str_contains($doc['data']['text'], $needle)],
                "$name: the field gets the verdict");
            T::ok(!str_contains($raw, self::TOKEN), "$name: the answer never holds the token");
            T::ok(!is_file($dir . '/settings.json'), "$name: nothing is stored");
            threeu_rrmdir($dir);
        }

        // bad payloads are refused before any request
        foreach ([['kind' => 'npm', 'token' => self::TOKEN],
                  ['kind' => 'github', 'token' => ''],
                  ['kind' => 'github', 'token' => "two\nlines"]] as $bad) {
            $dir = threeu_tmpdir('token-probe-bad');
            [$doc] = self::apiCall($dir, ['action' => 'probe-token'] + $bad, null);
            T::eq('invalid_payload', $doc['error']['code'] ?? null, 'refused: ' . json_encode($bad));
            threeu_rrmdir($dir);
        }
    }
}
