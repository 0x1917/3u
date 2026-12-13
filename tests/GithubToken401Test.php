<?php
/**
 * GithubToken401Test — GitHub answers 401 to a request that carried the saved
 * token (mistyped, expired or revoked): one warning that names the token and where to
 * change it, then the run goes on without the token, so release notes still
 * come. It uses Changelog only, so it also runs against code from before the
 * change (the control: one "answered HTTP 401" line per repo, no notes).
 * The token literal is a placeholder, never a real credential.
 */
final class GithubToken401Test {
    private const TOKEN = 'TESTTOKEN0123456789';

    private static function res(int $code, array $headers = [], string $body = '{}'): array {
        return ['body' => $body, 'code' => $code, 'headers' => $headers];
    }

    public static function testA401DropsTheTokenWithOneWarning(): void {
        $dir = threeu_tmpdir('token-401');
        $seen = [];
        $transport = function (string $url, array $headers) use (&$seen) {
            $seen[] = [$url, $headers];
            if ($headers) return self::res(401, [], '{"message":"Bad credentials"}');
            return self::res(200, [], json_encode(['tag_name' => 'v2.0.0', 'published_at' => '2026-10-01T00:00:00Z',
                'body' => 'notes', 'html_url' => 'https://github.com/acme/x/releases/tag/v2.0.0']));
        };
        $c = new Changelog(['cacheFile' => $dir . '/cache.json', 'stateDir' => $dir], null, self::TOKEN, $transport);
        ob_start();
        $a = $c->ghRelease('acme/widget', 'v2.0.0');
        $b = $c->ghRelease('acme/gadget', 'v2.0.0');
        $out = (string)ob_get_clean();
        T::eq(['notes', 'notes'], [$a['body'] ?? null, $b['body'] ?? null], 'release notes still come, read without the token');
        T::eq(true, method_exists($c, 'tokenRejected') && $c->tokenRejected(), 'the rejection is known to the caller');
        $warn = array_values(array_filter(T::logLines($out), fn ($l) => $l['level'] === 'warn'));
        T::eq(1, count($warn), 'one warning for the whole run, not one per repo');
        T::ok(str_contains($warn[0]['msg'] ?? '', 'rejected the saved GitHub token') && str_contains($warn[0]['msg'] ?? '', 'Settings > User Utilities > 3U > API Tokens'),
            'it names the token as the cause and where to change it');
        T::ok(!str_contains($out, 'no release notes from this spelling'), 'no per-repo HTTP 401 line');
        T::ok(!str_contains($out, self::TOKEN), 'the log never holds the token');
        T::eq(3, count($seen), 'one refused request, then each repo read once without it');
        T::eq([], $seen[2][1], 'later requests carry no Authorization header');
        threeu_rrmdir($dir);
    }
}
