<?php
/**
 * GithubTokenStatusTest — what GitHub says about the saved token (GithubToken):
 *  - the expiry header (classic `UTC`, fine-grained offset, absent, malformed,
 *    and the request-time value GitHub has sent for fine-grained tokens);
 *  - the classic scopes header and the warnings for scopes 3U does not need;
 *  - the reminder maths and the once-per-token-and-expiry notices;
 *  - a 401: one warning naming the token, the run goes on without it;
 *  - the save path in api.php against fixture answers;
 *  - the token value never in a log line, a notice, the status file or a page.
 * The token literals are placeholders, never real credentials.
 */
final class GithubTokenStatusTest {
    private const TOKEN = 'TESTTOKEN0123456789';
    private const TOKEN2 = 'TESTTOKEN9876543210';
    private const DAY = 86400;

    private static function res(int $code, array $headers = [], string $body = '{"resources":{"core":{"limit":5000}}}'): array {
        return ['body' => $body, 'code' => $code, 'headers' => $headers];
    }

    // Header parsing

    public static function testExpiryHeaderShapes(): void {
        T::eq(gmmktime(18, 9, 44, 3, 10, 2027), GithubToken::parseExpiry('2027-03-10 18:09:44 UTC'),
            'a classic token\'s expiry (UTC) parses');
        T::eq(gmmktime(9, 0, 0, 12, 1, 2026), GithubToken::parseExpiry('2026-12-01 10:00:00 +0100'),
            'a fine-grained token\'s expiry (offset) parses to the same instant in UTC');
        T::eq(null, GithubToken::parseExpiry(null), 'an absent header gives no date');
        T::eq(null, GithubToken::parseExpiry('tomorrow'), 'a malformed header gives no date');
        T::eq(null, GithubToken::parseExpiry('2027-02-30 00:00:00 UTC'), 'an impossible date gives no date');
        T::eq(null, GithubToken::parseExpiry('2027-03-10T18:09:44Z'), 'another format is not guessed at');
    }

    public static function testScopesHeader(): void {
        T::eq(null, GithubToken::parseScopes(null), 'no X-OAuth-Scopes header (fine-grained) is null, not "no scopes"');
        T::eq([], GithubToken::parseScopes(''), 'an empty header is a classic token with no scopes');
        T::eq(['repo', 'workflow'], GithubToken::parseScopes('repo, workflow'), 'a list is split and trimmed');
        T::eq(['admin:org'], GithubToken::parseScopes(' Admin:Org ,'), 'names are lowercased, empties dropped');
    }

    public static function testScopeWarnings(): void {
        T::eq([], GithubToken::scopeWarnings([]), 'no scopes: no warning');
        T::eq([], GithubToken::scopeWarnings(null), 'a fine-grained token (no header): no false warning');
        $one = GithubToken::scopeWarnings(['public_repo']);
        T::eq(1, count($one), 'public_repo: one line');
        T::ok(str_contains($one[0], 'write access to your public repositories'), 'which says it can write');
        T::eq(2, count(GithubToken::scopeWarnings(['repo', 'workflow'])), 'repo and workflow: two lines');
        T::ok(str_contains(GithubToken::scopeWarnings(['admin:org'])[0] ?? '', 'full control of org'), 'admin:* names full control');
        T::ok(str_contains(GithubToken::scopeWarnings(['gist'])[0] ?? '', 'more access than reading public release notes needs'),
            'an unlisted scope gets the generic note');
    }

    // One probe answer

    public static function testProbeAnswers(): void {
        $now = gmmktime(12, 0, 0, 12, 14, 2026);
        $date = gmdate('D, d M Y H:i:s', $now) . ' GMT';
        $st = GithubToken::fromProbe(self::res(200, ['github-authentication-token-expiration' => '2027-03-10 18:09:44 UTC',
            'x-oauth-scopes' => '', 'date' => $date]), $now);
        T::eq(['ok', 5000, 'date', gmmktime(18, 9, 44, 3, 10, 2027), []],
            [$st['result'], $st['limit'], $st['expiry'], $st['expires'], $st['scopes']], 'a classic token with an expiry');
        $never = GithubToken::fromProbe(self::res(200, ['x-oauth-scopes' => 'public_repo']), $now);
        T::eq(['ok', 'never', ['public_repo']], [$never['result'], $never['expiry'], $never['scopes']],
            'no expiry header: the token never expires');
        T::eq('rejected', GithubToken::fromProbe(self::res(401, [], '{"message":"Bad credentials"}'), $now)['result'],
            'a 401 is a rejection');
        T::eq('unreachable', GithubToken::fromProbe(false, $now)['result'], 'no answer is unreachable, not a verdict');
        T::eq('error', GithubToken::fromProbe(self::res(503), $now)['result'], 'another code is an error');
        $suspect = GithubToken::fromProbe(self::res(200, ['github-authentication-token-expiration' =>
            gmdate('Y-m-d H:i:s', $now + 60) . ' +0000', 'date' => $date]), $now);
        T::eq(['unknown', null], [$suspect['expiry'], $suspect['expires']],
            'an expiry one minute after GitHub\'s own clock is not believed (fine-grained header fault)');
        $bad = GithubToken::fromProbe(self::res(200, ['github-authentication-token-expiration' => 'soon']), $now);
        T::eq('unknown', $bad['expiry'], 'a malformed expiry is unknown, never "never expires"');
        $fine = GithubToken::fromProbe(self::res(200, ['github-authentication-token-expiration' => '2027-01-13 12:00:00 +0200']), $now);
        T::eq([null, []], [$fine['scopes'], GithubToken::view($fine + ['savedAt' => $now], $now, 10)['scopeWarnings']],
            'a fine-grained token sends no scopes header and gets no scope warning');
    }

    // Reminder maths

    public static function testReminderThreshold(): void {
        $t0 = 1_800_000_000;
        T::eq((int)round(366 * self::DAY * 0.10), (366 * self::DAY + $t0) - GithubToken::remindAt($t0, $t0 + 366 * self::DAY, 10),
            '366-day token at 10%: 36.6 days before the end');
        T::eq(3 * self::DAY, ($t0 + 30 * self::DAY) - GithubToken::remindAt($t0, $t0 + 30 * self::DAY, 10),
            '30-day token at 10%: 3 days before the end');
        T::eq(self::DAY, ($t0 + 7 * self::DAY) - GithubToken::remindAt($t0, $t0 + 7 * self::DAY, 10),
            '7-day token at 10%: the floor of one day, not 17 hours');
        T::eq(15 * self::DAY, ($t0 + 30 * self::DAY) - GithubToken::remindAt($t0, $t0 + 30 * self::DAY, 50),
            '50% of 30 days is 15 days');
        T::eq(10, GithubToken::remindPercent([]), 'the default is 10%');
        T::eq(50, GithubToken::remindPercent(['github' => ['remindPercent' => 90]]), 'clamped to 50');
        T::eq(1, GithubToken::remindPercent(['github' => ['remindPercent' => 0]]), 'clamped to 1');
    }

    public static function testViewStates(): void {
        $t0 = 1_800_000_000;
        $base = ['result' => 'ok', 'limit' => 5000, 'expiry' => 'date', 'expires' => $t0 + 30 * self::DAY,
                 'scopes' => [], 'savedAt' => $t0, 'checkedAt' => $t0];
        $v = GithubToken::view($base, $t0 + self::DAY, 10);
        T::eq(['ok', false, null], [$v['state'], $v['remind'], $v['alert']], 'early in its life: works, no reminder');
        T::ok(str_contains($v['line'], 'Token works: 5,000 requests an hour; expires ') && str_contains($v['line'], '(in 29 days)'),
            'the line says it works, the limit and the days left');
        $v = GithubToken::view($base, $t0 + 27 * self::DAY + 1, 10);
        T::eq(['warn', true], [$v['state'], $v['remind']], 'inside the last 10%: the reminder is due');
        T::ok(str_contains((string)$v['alert'], 'expires'), 'and the page banner has a line');
        $v = GithubToken::view($base, $t0 + 31 * self::DAY, 10);
        T::eq('error', $v['state'], 'past the expiry: an error');
        $v = GithubToken::view(['expiry' => 'never', 'expires' => null] + $base, $t0, 10);
        T::eq(['warn', true], [$v['state'], str_contains($v['advice'], 'plain text')],
            'never expires: a warning with the reason to set an expiry');
        $v = GithubToken::view(['result' => 'rejected'] + $base, $t0, 10);
        T::eq('error', $v['state'], 'rejected: an error');
        T::ok(str_contains((string)$v['alert'], 'HTTP 401'), 'with the banner line');
        $v = GithubToken::view(['scopes' => ['repo']] + $base, $t0, 10);
        T::eq(['warn', 1, GithubToken::SCOPE_FIX], [$v['state'], count($v['scopeWarnings']), $v['scopeFix']],
            'an extra scope makes a working token a warning, with the fix');
        T::eq('unknown', GithubToken::view(null, $t0, 10)['state'], 'not checked yet: unknown');
    }

    // The status file and the notices

    private static function notifier(array &$sent, int $code = 0): Notify {
        return new Notify(['notify' => ['enabled' => true, 'bitmask' => 5]], '/bin/notify-stub',
            function (string $cmd) use (&$sent, $code) { $sent[] = $cmd; return $code; });
    }

    public static function testReminderIsSentOncePerExpiry(): void {
        $dir = threeu_tmpdir('token-remind');
        $gt = new GithubToken(['tokenStatusFile' => $dir . '/github-token.json']);
        $t0 = 1_800_000_000;
        $probe = ['result' => 'ok', 'code' => 200, 'limit' => 5000, 'expiry' => 'date',
                  'expires' => $t0 + 30 * self::DAY, 'scopes' => [], 'checkedAt' => $t0];
        $gt->record(self::TOKEN, $probe, $t0);
        $on = ['notify' => ['enabled' => true]];
        $sent = [];
        T::eq(null, $gt->notifyDue(self::TOKEN, self::notifier($sent), $on, $t0 + 10 * self::DAY),
            'no reminder before the window');
        $late = $t0 + 28 * self::DAY;
        $failed = [];
        T::eq(null, $gt->notifyDue(self::TOKEN, self::notifier($failed, 1), $on, $late), 'a failed send reports nothing sent');
        T::eq(1, count($failed), 'it was tried');
        T::eq('expiring', $gt->notifyDue(self::TOKEN, self::notifier($sent), $on, $late),
            'a failed send is not remembered: the next check sends it');
        T::eq(null, $gt->notifyDue(self::TOKEN, self::notifier($sent), $on, $late + 3600), 'then never again for this expiry');
        T::eq(1, count($sent), 'exactly one reminder went out');
        T::ok(str_contains($sent[0], 'expires in 2 days'), 'its subject says when');

        // the same token renewed with a new expiry is reminded again
        $gt->record(self::TOKEN, ['expires' => $t0 + 60 * self::DAY] + $probe, $late);
        T::eq('expiring', $gt->notifyDue(self::TOKEN, self::notifier($sent), $on, $t0 + 58 * self::DAY),
            'a new expiry date is a new reminder');
        // a new token starts over: its own lifetime from its save time
        $gt->record(self::TOKEN2, ['expires' => $t0 + 100 * self::DAY] + $probe, $t0 + 70 * self::DAY);
        $st = $gt->load();
        T::eq([$t0 + 70 * self::DAY, null], [$st['savedAt'], $st['remindedFor']], 'a new token resets the save time and the reminder');
        // notifications off: nothing is sent (the page banner shows it instead)
        $off = [];
        T::eq(null, $gt->notifyDue(self::TOKEN2, self::notifier($off), ['notify' => ['enabled' => false]], $t0 + 99 * self::DAY),
            'notifications off: no notice');
        T::eq(0, count($off), 'and the script is not run');
        threeu_rrmdir($dir);
    }

    public static function testRejectionIsNotifiedOncePerToken(): void {
        $dir = threeu_tmpdir('token-reject');
        $gt = new GithubToken(['tokenStatusFile' => $dir . '/github-token.json']);
        $on = ['notify' => ['enabled' => true]];
        $gt->recordRejected(self::TOKEN, 1000);
        $sent = [];
        T::eq('rejected', $gt->notifyDue(self::TOKEN, self::notifier($sent), $on, 1000), 'a rejection is notified');
        T::eq(null, $gt->notifyDue(self::TOKEN, self::notifier($sent), $on, 2000), 'once per token');
        T::eq(1, count($sent), 'one notice');
        T::ok(str_contains($sent[0], 'GitHub token rejected') && str_contains($sent[0], GithubToken::WHERE),
            'it says what happened and where to fix it');
        // a rejection shown on the Settings page right after a save needs no notice
        $gt->record(self::TOKEN2, GithubToken::fromProbe(['code' => 401, 'body' => ''], 3000), 3000);
        $gt->markRejectionShown(self::TOKEN2);
        T::eq(null, $gt->notifyDue(self::TOKEN2, self::notifier($sent), $on, 3000), 'a rejection already shown on the page');
        $file = (string)file_get_contents($dir . '/github-token.json');
        T::ok(!str_contains($file, self::TOKEN) && !str_contains($file, self::TOKEN2), 'the status file never holds a token');
        T::ok(!str_contains(implode("\n", $sent), self::TOKEN), 'no notice names the token');
        threeu_rrmdir($dir);
    }

    /** A GitHub outage (5xx) is no verdict: the known expiry stays and the reminder still comes. */
    public static function testAnErrorAnswerKeepsTheKnownExpiry(): void {
        $dir = threeu_tmpdir('token-error');
        $gt = new GithubToken(['tokenStatusFile' => $dir . '/github-token.json']);
        $t0 = 1_800_000_000;
        $gt->record(self::TOKEN, ['result' => 'ok', 'code' => 200, 'limit' => 5000, 'expiry' => 'date',
            'expires' => $t0 + 30 * self::DAY, 'scopes' => [], 'checkedAt' => $t0], $t0);
        $late = $t0 + 28 * self::DAY;
        $st = $gt->record(self::TOKEN, GithubToken::fromProbe(['code' => 503, 'body' => ''], $late), $late);
        T::eq(['ok', $t0 + 30 * self::DAY, $late], [$st['result'], $st['expires'], $st['lastAttempt']],
            'a 503 keeps the last answer and its expiry, and notes the attempt');
        $sent = [];
        T::eq('expiring', $gt->notifyDue(self::TOKEN, self::notifier($sent), ['notify' => ['enabled' => true]], $late),
            'so the reminder is still sent');
        // a new token whose first answer is an error has nothing to keep: the error shows
        $st2 = $gt->record(self::TOKEN2, GithubToken::fromProbe(['code' => 503, 'body' => ''], $late), $late);
        T::eq('error', $st2['result'], 'a first answer that is an error is recorded as one');
        threeu_rrmdir($dir);
    }

    /** A works-answer with the request-time expiry (unknown) does not erase a known date. */
    public static function testAnUnknownExpiryKeepsTheKnownDate(): void {
        $dir = threeu_tmpdir('token-unknown');
        $gt = new GithubToken(['tokenStatusFile' => $dir . '/github-token.json']);
        $t0 = 1_800_000_000;
        $gt->record(self::TOKEN, ['result' => 'ok', 'code' => 200, 'limit' => 5000, 'expiry' => 'date',
            'expires' => $t0 + 30 * self::DAY, 'scopes' => [], 'checkedAt' => $t0], $t0);
        $late = $t0 + 28 * self::DAY;
        $hdr = gmdate('Y-m-d H:i:s', $late + 60) . ' UTC';
        $probe = GithubToken::fromProbe(self::res(200, ['github-authentication-token-expiration' => $hdr,
            'date' => gmdate('D, d M Y H:i:s', $late) . ' GMT']), $late);
        T::eq('unknown', $probe['expiry'], 'the request-time expiry is read as unknown');
        $st = $gt->record(self::TOKEN, $probe, $late);
        T::eq(['ok', 'date', $t0 + 30 * self::DAY, $late], [$st['result'], $st['expiry'], $st['expires'], $st['checkedAt']],
            'the known expiry stays; the answer itself is recorded');
        $sent = [];
        T::eq('expiring', $gt->notifyDue(self::TOKEN, self::notifier($sent), ['notify' => ['enabled' => true]], $late),
            'so the reminder is still sent');
        // a new token has no known date to keep
        $st2 = $gt->record(self::TOKEN2, $probe, $late);
        T::eq(['unknown', null], [$st2['expiry'], $st2['expires']], 'a first unknown expiry stays unknown');
        threeu_rrmdir($dir);
    }

    /** For the same token, an answer asked for before the stored one was recorded is the older one. */
    public static function testAnOlderAnswerForTheSameTokenIsDropped(): void {
        $dir = threeu_tmpdir('token-older');
        $gt = new GithubToken(['tokenStatusFile' => $dir . '/github-token.json']);
        $t0 = 1_800_000_000;
        $gt->recordRejected(self::TOKEN, $t0 + 10);
        T::eq(null, $gt->record(self::TOKEN, ['result' => 'ok', 'code' => 200, 'limit' => 5000, 'expiry' => 'never',
            'expires' => null, 'scopes' => [], 'checkedAt' => $t0], $t0), 'a 200 asked for before a newer 401 is dropped');
        T::eq('rejected', $gt->load()['result'] ?? null, 'the newer rejection stays');
        threeu_rrmdir($dir);
    }

    /** A read that began with the old token and fails after a new one was saved changes nothing. */
    public static function testAStaleRejectionLeavesTheNewTokenAlone(): void {
        $dir = threeu_tmpdir('token-stale');
        $gt = new GithubToken(['tokenStatusFile' => $dir . '/github-token.json']);
        $t0 = 1_800_000_000;
        $gt->record(self::TOKEN2, ['result' => 'ok', 'code' => 200, 'limit' => 5000, 'expiry' => 'never',
            'expires' => null, 'scopes' => [], 'checkedAt' => $t0], $t0);
        T::eq(null, $gt->recordRejected(self::TOKEN, $t0 + 5), 'the old token\'s 401 is not recorded');
        T::eq('ok', $gt->load()['result'], 'the new token keeps its own answer');
        T::eq(null, $gt->loadFor(self::TOKEN), 'and the status is not read as the old token\'s');
        T::eq('ok', $gt->loadFor(self::TOKEN2)['result'], 'only as the token it was written for');
        // a check or save that asked GitHub about the old token before the new one was recorded
        T::eq(null, $gt->record(self::TOKEN, GithubToken::fromProbe(['code' => 401, 'body' => ''], $t0 - 5), $t0 - 5),
            'an answer asked for before the new token\'s status is dropped');
        T::eq('ok', $gt->loadFor(self::TOKEN2)['result'] ?? null, 'the new token keeps its status');
        // asked after it (the old token saved back): recorded as usual
        T::eq('rejected', $gt->record(self::TOKEN, GithubToken::fromProbe(['code' => 401, 'body' => ''], $t0 + 10), $t0 + 10)['result'] ?? null,
            'a later answer for another token replaces it');
        threeu_rrmdir($dir);
    }

    public static function testTheTokenGoesToTheGithubApiOnly(): void {
        $seen = [];
        $gt = new GithubToken(['tokenStatusFile' => '/nonexistent/x.json'],
            function (string $url, array $headers) use (&$seen) { $seen[] = [$url, $headers]; return false; });
        $gt->probe(self::TOKEN);
        T::eq([[GithubToken::PROBE_URL, ['Authorization: Bearer ' . self::TOKEN]]], $seen,
            'the probe sends the token to https://api.github.com/rate_limit only');
        T::ok(threeu_is_github_api(GithubToken::PROBE_URL), 'and that URL passes the GitHub-only guard');
    }

    /** A scratch tree for a whole check whose settings hold TOKEN. */
    private static function checkPaths(string $tmp): array {
        @mkdir($tmp . '/flash', 0777, true);
        $settings = threeu_json_read(dirname(__DIR__) . '/source/default-settings.json');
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

    /** A whole check with a rejected token: the probe's 401 drops it for the run and records it. */
    public static function testCheckRunRecordsARejection(): void {
        $tmp = threeu_tmpdir('token-check');
        $paths = self::checkPaths($tmp);
        $executor = fn (string $cmd): array => str_contains($cmd, 'pgrep') ? ["1001\n1002", 0] : ['', 0];
        $fetcher = fn (string $url) => str_contains($url, '/rate_limit')
            ? self::res(401, [], '{"message":"Bad credentials"}') : self::res(200, [], '{}');
        ob_start();
        (new Check($paths, $executor, $fetcher))->run(false);
        $out = (string)ob_get_clean();
        $st = threeu_json_read($tmp . '/github-token.json');
        T::eq('rejected', $st['result'] ?? null, 'the check records the rejection for the page');
        T::eq(1, substr_count($out, 'rejected the saved GitHub token'), 'and logs it once');
        T::ok(!str_contains($out, self::TOKEN) && !str_contains((string)json_encode($st), self::TOKEN),
            'neither the log nor the status file holds the token');
        threeu_rrmdir($tmp);
    }

    /** A check that read the old token before a new one was saved leaves the new token's status alone. */
    public static function testACheckOnTheOldTokenLeavesASavedNewOneAlone(): void {
        $tmp = threeu_tmpdir('token-check-old');
        $paths = self::checkPaths($tmp);
        $executor = fn (string $cmd): array => str_contains($cmd, 'pgrep') ? ["1001\n1002", 0] : ['', 0];
        $fetcher = fn (string $url) => str_contains($url, '/rate_limit')
            ? self::res(401, [], '{"message":"Bad credentials"}') : self::res(200, [], '{}');
        $check = new Check($paths, $executor, $fetcher);
        // the check read TOKEN a minute ago; TOKEN2 was saved (and its answer recorded) after that
        $read = new ReflectionProperty(Check::class, 'tokenReadAt');
        $read->setAccessible(true);
        $read->setValue($check, time() - 60);
        $gt = new GithubToken(['tokenStatusFile' => $tmp . '/github-token.json']);
        $gt->record(self::TOKEN2, ['result' => 'ok', 'code' => 200, 'limit' => 5000, 'expiry' => 'never',
            'expires' => null, 'scopes' => [], 'checkedAt' => time() - 30], time() - 30);
        ob_start();
        $check->run(false);
        ob_end_clean();
        T::eq('ok', $gt->loadFor(self::TOKEN2)['result'] ?? null, 'the new token keeps its status after a check on the old one');
        threeu_rrmdir($tmp);
    }

    // The save path (api.php through its CLI harness)

    private static function api(string $dir, array $body, ?array $fixture): array {
        $root = dirname(__DIR__);
        $env = 'THREEU_API_TEST=1 THREEU_PLUGIN_DIR=' . escapeshellarg($root . '/source')
            . ' THREEU_STATE_DIR=' . escapeshellarg($dir) . ' THREEU_FLASH_DIR=' . escapeshellarg($dir);
        if ($fixture !== null) {
            file_put_contents($dir . '/fixture.json', (string)json_encode($fixture));
            $env .= ' THREEU_FETCH_FIXTURE=' . escapeshellarg($dir . '/fixture.json');
        }
        $p = proc_open($env . ' ' . escapeshellarg($root . '/tools/php') . ' ' . escapeshellarg($root . '/source/api.php'),
            // stderr to a file: two pipes read one after the other can stall the child
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', $dir . '/api.stderr', 'w']], $pipes);
        fwrite($pipes[0], (string)json_encode($body)); fclose($pipes[0]);
        $out = (string)stream_get_contents($pipes[1]); fclose($pipes[1]);
        proc_close($p);
        $doc = json_decode($out, true);
        return [is_array($doc) ? $doc : [], $out];
    }

    public static function testSaveAsksGithubAtOnce(): void {
        $defaults = threeu_json_read(dirname(__DIR__) . '/source/default-settings.json');
        $exp = gmdate('Y-m-d H:i:s', time() + 86 * self::DAY + 3600) . ' UTC';
        $cases = [
            '200 with expiry' => [['rate_limit' => self::res(200, ['github-authentication-token-expiration' => $exp, 'x-oauth-scopes' => ''])],
                'ok', 'Token works: 5,000 requests an hour; expires '],
            '200 without expiry' => [['rate_limit' => self::res(200, ['x-oauth-scopes' => 'public_repo'])],
                'warn', 'never expires'],
            '401' => [['rate_limit' => self::res(401, [], '{"message":"Bad credentials"}')], 'error', 'GitHub rejected this token (HTTP 401)'],
            'timeout' => [['rate_limit' => false], 'unknown', 'GitHub could not be reached'],
        ];
        foreach ($cases as $name => [$fixture, $state, $line]) {
            $dir = threeu_tmpdir('token-save');
            $s = $defaults;
            $s['github']['token'] = self::TOKEN;
            [$doc, $raw] = self::api($dir, ['action' => 'save-settings', 'settings' => $s], $fixture);
            T::eq(true, $doc['ok'] ?? null, "$name: the settings are saved");
            T::eq(self::TOKEN, threeu_json_read($dir . '/settings.json')['github']['token'] ?? null, "$name: the token is stored");
            T::eq([true, $state], [$doc['data']['tokenChecked'] ?? null, $doc['data']['tokenStatus']['state'] ?? null],
                "$name: the answer carries GitHub's verdict");
            T::ok(str_contains((string)($doc['data']['tokenStatus']['line'] ?? ''), $line), "$name: in words");
            T::ok(!str_contains($raw, self::TOKEN), "$name: the answer never holds the token");
            $st = (string)@file_get_contents($dir . '/github-token.json');
            T::ok($st !== '' && !str_contains($st, self::TOKEN), "$name: the status file is written without the token");
            if ($name === '200 without expiry') {
                T::eq(1, count($doc['data']['tokenStatus']['scopeWarnings'] ?? []), "$name: the public_repo warning");
            }
            // the next page load shows the same, and a save without a new token does not ask again
            [$doc2] = self::api($dir, ['action' => 'get-settings'], ['rate_limit' => self::res(500)]);
            T::eq($state, $doc2['data']['tokenStatus']['state'] ?? null, "$name: get-settings shows the stored answer");
            $s['github']['token'] = '';
            [$doc3] = self::api($dir, ['action' => 'save-settings', 'settings' => $s], ['rate_limit' => self::res(500)]);
            T::eq([false, $state], [$doc3['data']['tokenChecked'] ?? null, $doc3['data']['tokenStatus']['state'] ?? null],
                "$name: a save that keeps the token does not ask again");
            [$doc4] = self::api($dir, ['action' => 'save-settings', 'settings' => $s, 'clearToken' => true], null);
            T::eq([true, false], [$doc4['ok'] ?? null, $doc4['data']['tokenSet'] ?? null], "$name: the removal is saved");
            T::eq([null, false], [$doc4['data']['tokenStatus'] ?? null, is_file($dir . '/github-token.json')],
                "$name: removing the token removes its status");
            threeu_rrmdir($dir);
        }
    }

    public static function testStatusBannerOnTheMainPage(): void {
        $dir = threeu_tmpdir('token-banner');
        $s = threeu_json_read(dirname(__DIR__) . '/source/default-settings.json');
        $s['github']['token'] = self::TOKEN;
        self::api($dir, ['action' => 'save-settings', 'settings' => $s], ['rate_limit' => self::res(401)]);
        [$doc, $raw] = self::api($dir, ['action' => 'get-status'], null);
        T::ok(str_contains((string)($doc['data']['tokenAlert']['line'] ?? ''), 'HTTP 401'), 'get-status carries the rejection for the banner');
        T::ok(!str_contains($raw, self::TOKEN), 'and never the token');
        threeu_rrmdir($dir);
    }

    public static function testReminderSetting(): void {
        $s = threeu_json_read(dirname(__DIR__) . '/source/default-settings.json');
        T::eq(10, $s['github']['remindPercent'] ?? null, 'the shipped default is 10%');
        foreach ([[1, false], [50, false], [0, true], [51, true], ['10', true]] as [$v, $bad]) {
            $t = $s; $t['github']['remindPercent'] = $v;
            T::eq($bad, isset(Config::validate($t)['errors']['github.remindPercent']),
                'remindPercent ' . var_export($v, true) . ($bad ? ' is refused' : ' is accepted'));
        }
        $t = $s; $t['dockerhub']['remindPercent'] = 10;
        T::ok(isset(Config::validate($t)['errors']['dockerhub.remindPercent']), 'the Docker Hub section has no reminder');
    }
}
