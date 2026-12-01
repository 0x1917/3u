<?php
/**
 * ApiGuardTest — api.php's only authentication gate is the dynamix Secure.php
 * include, and its absence must refuse the request on every SAPI but the CLI.
 *
 * The threeu-api fixture's era left a carve-out: the refusal was an elseif that
 * also asked for THREEU_API_TEST, so a guard-less endpoint became an
 * unauthenticated one whenever that variable was set in the PHP handler's
 * environment. The test seam is a CLI harness switch, not an authentication
 * bypass, so the check now keys on PHP_SAPI alone.
 *
 * Exercised over a real HTTP request to PHP's built-in server (SAPI
 * 'cli-server', so the web branch runs) against a docroot with no
 * plugins/dynamix/include/Secure.php. The CLI path stays covered by
 * ApiProjectionTest.
 */
final class ApiGuardTest {

    /**
     * One request to /api.php on a built-in server started with $env.
     * @return array{0:?array,1:string} decoded envelope (null when the answer
     *         is not JSON) and the raw body
     */
    private static function probe(array $env): array {
        $src = dirname(__DIR__) . '/source';
        /* a free port: bind :0, read the chosen port, release it */
        $sock = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        if ($sock === false) { return [null, 'no free port: ' . $errstr]; }
        $name = (string)stream_socket_get_name($sock, false);
        fclose($sock);
        $port = (int)substr($name, strrpos($name, ':') + 1);
        if ($port <= 0) { return [null, 'no free port']; }

        /* no auto_prepend_file: on Unraid, php.ini prepends the web UI's own
           request guard, which would answer before api.php's guard is reached */
        $cmd = escapeshellarg(PHP_BINARY) . ' -d auto_prepend_file= -S 127.0.0.1:' . $port
            . ' -t ' . escapeshellarg($src);
        /* inherit the caller's environment (a provisioned PHP needs its own
           LD_LIBRARY_PATH) and add the flags this probe wants on top */
        $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes, $src, array_merge((array)getenv(), $env));
        if (!is_resource($proc)) { return [null, 'server did not start']; }

        /* wait for the listener, then one POST */
        $up = false;
        for ($i = 0; $i < 60 && !$up; $i++) {
            $c = @fsockopen('127.0.0.1', $port, $e, $es, 0.2);
            if ($c !== false) { fclose($c); $up = true; break; }
            usleep(50000);
        }
        $body = '{"action":"get-status"}';
        $raw = '';
        if ($up) {
            $ctx = stream_context_create(['http' => [
                'method' => 'POST',
                'header' => "Content-Type: application/json\r\nContent-Length: " . strlen($body) . "\r\n",
                'content' => $body,
                'timeout' => 5,
                'ignore_errors' => true,
            ]]);
            $raw = (string)@file_get_contents("http://127.0.0.1:$port/api.php", false, $ctx);
        } else {
            $raw = 'server never accepted a connection';
        }

        proc_terminate($proc);
        foreach ($pipes as $p) { if (is_resource($p)) fclose($p); }
        proc_close($proc);
        return [json_decode($raw, true), $raw];
    }

    /** A web request with no guard file is refused, with or without the CLI flag. */
    public static function testMissingGuardRefusesAWebRequest(): void {
        $base = [
            'THREEU_STATE_DIR' => threeu_tmpdir('apiguard'),
            'THREEU_FLASH_DIR' => threeu_tmpdir('apiguard'),
        ];
        foreach (['with THREEU_API_TEST' => ['THREEU_API_TEST' => '1'],
                  'without it' => []] as $label => $extra) {
            [$doc, $raw] = self::probe($base + $extra);
            T::ok(is_array($doc), "{$label}: the endpoint answers JSON: " . substr($raw, 0, 120));
            if (!is_array($doc)) { continue; }
            T::eq(false, $doc['ok'] ?? null, "{$label}: the answer is a refusal");
            T::eq('forbidden', $doc['error']['code'] ?? null,
                "{$label}: a missing guard file refuses the request");
        }
    }
}
