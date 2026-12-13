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
}
