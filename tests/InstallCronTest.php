<?php
/**
 * InstallCronTest — after 3u.plg's install script, 3U's line is in the live
 * crontab.
 *
 * Unraid's /usr/local/sbin/update_cron rebuilds the system crontab from
 * /boot/config/plugins/dynamix/*.cron plus the cron files of every plugin
 * listed in /var/log/plugins. The plugin manager lists a plugin there only
 * after its install script ends, so on a fresh install (and at boot, where
 * every plugin installs fresh) the script's own update_cron leaves 3U out.
 *
 * The test runs the real install script from 3u.plg with its absolute paths
 * moved under a temporary root, and stand-ins for crontab, update_cron (same
 * rule as above), logger and the 3u runner.
 */
final class InstallCronTest {

    private const LINE = '0 3 * * * /usr/local/emhttp/plugins/3u/scripts/3u check --auto nchan >/dev/null 2>&1';
    private const DYNAMIX = '*/1 * * * * /usr/local/emhttp/plugins/dynamix/scripts/monitor &> /dev/null';

    /** The install script (the bash FILE without a Method), entities expanded. */
    private static function installScript(): string {
        $doc = new DOMDocument();
        $doc->loadXML((string)file_get_contents(dirname(__DIR__) . '/3u.plg'), LIBXML_NOENT | LIBXML_DTDLOAD);
        foreach ($doc->getElementsByTagName('FILE') as $f) {
            if ($f->getAttribute('Run') === '/bin/bash' && $f->getAttribute('Method') === '') {
                return $f->getElementsByTagName('INLINE')->item(0)->textContent;
            }
        }
        return '';
    }

    private static function put(string $path, string $body, int $mode = 0644): void {
        @mkdir(dirname($path), 0777, true);
        file_put_contents($path, $body);
        chmod($path, $mode);
    }

    /**
     * Run the install script under a temporary root.
     * $listed: 3u.plg is already in /var/log/plugins (an upgrade), else a fresh install.
     * $schedule: the line `3u cron` writes, or '' when the schedule is off.
     * $otherCron: a line in another listed plugin's cron file.
     * $readFails: `crontab -l` fails, as on a read error.
     * @return array{0:int,1:string,2:string} exit, crontab after the run, root
     */
    private static function install(bool $listed, string $schedule = self::LINE, string $otherCron = '', bool $readFails = false): array {
        $root = threeu_tmpdir('install-cron');
        $bin = $root . '/stub-bin';
        $plug = $root . '/usr/local/emhttp/plugins/3u';
        self::put($plug . '/default-settings.json', "{}\n");
        self::put($root . '/boot/config/plugins/dynamix/monitor.cron', self::DYNAMIX . "\n");
        self::put($root . '/etc/cron.d/root', self::DYNAMIX . "\n");
        // another plugin is always listed, as on a real server (unRAIDServer.plg)
        self::put($root . '/var/log/plugins/unRAIDServer.plg', '');
        if ($otherCron !== '') {
            self::put($root . '/var/log/plugins/other.plg', '');
            self::put($root . '/boot/config/plugins/other/other.cron', $otherCron . "\n");
        }
        if ($listed) self::put($root . '/var/log/plugins/3u.plg', '');
        if ($readFails) self::put($root . '/crontab-read-fails', '');
        // the runner: `3u cron` writes or removes the cron file; the rest is silent
        $cronFile = $root . '/boot/config/plugins/3u/3u.cron';
        self::put($plug . '/scripts/3u', "#!/bin/bash\n"
            . "[ \"\$1\" = cron ] || exit 0\n"
            . ($schedule === '' ? "rm -f '$cronFile'\n" : "printf '%s\\n' " . escapeshellarg($schedule) . " > '$cronFile'\n"), 0755);
        // crontab -c DIR -l | - | -d, the forms update_cron and the script use; as
        // dcron 4.5, -l without a table says so on stderr and exits 0
        self::put($bin . '/crontab', "#!/bin/bash\n"
            . "d=\n"
            . "while [ \$# -gt 0 ]; do case \"\$1\" in\n"
            . "  -c) d=\$2; shift 2;;\n"
            . "  -l) [ -e '$root/crontab-read-fails' ] && { echo 'read error' >&2; exit 1; }\n"
            . "      [ -f \"\$d/root\" ] || { echo 'no crontab for root' >&2; exit 0; }; cat \"\$d/root\"; exit 0;;\n"
            . "  -d) rm -f \"\$d/root\"; exit 0;;\n"
            . "  -) cat > \"\$d/root\"; exit 0;;\n"
            . "  *) shift;;\n"
            . "esac; done\n", 0755);
        self::put($bin . '/logger', "#!/bin/sh\nexit 0\n", 0755);
        // update_cron's rule: dynamix's cron files, then those of each listed plugin
        self::put($root . '/usr/local/sbin/update_cron', "#!/bin/bash\n"
            . "R='$root'\n"
            . "e=\$( cat \$R/boot/config/plugins/dynamix/*.cron 2>/dev/null\n"
            . "  for p in \$R/var/log/plugins/*.plg; do p=\${p##*/}; cat \$R/boot/config/plugins/\${p%.*}/*.cron 2>/dev/null; done )\n"
            . "if [ -n \"\$e\" ]; then echo \"\$e\" | crontab -c \$R/etc/cron.d -; else crontab -c \$R/etc/cron.d -d; fi\n", 0755);

        $script = preg_replace('#(?<![\w.])/(usr/local|boot|var/log|etc/cron\.d)(?=/|\s|$)#m', $root . '/$1', self::installScript());
        self::put($root . '/install.sh', (string)$script);
        $env = ['PATH' => $bin . ':' . (getenv('PATH') ?: '/usr/bin:/bin')];
        // output to a file: two pipes read one after the other can stall the child
        $proc = proc_open(['bash', $root . '/install.sh'], [0 => ['file', '/dev/null', 'r'], 1 => ['file', $root . '/install.out', 'w'],
            2 => ['file', $root . '/install.out', 'a']], $pipes, $root, $env);
        if (!is_resource($proc)) return [-1, '', $root];
        $rc = proc_close($proc);
        return [$rc, (string)@file_get_contents($root . '/etc/cron.d/root'), $root];
    }

    private static function count(string $table, string $line): int {
        return count(array_keys(explode("\n", $table), $line, true));
    }

    public static function testTheInstallScriptIsFound(): void {
        $s = self::installScript();
        T::ok(str_contains($s, '/usr/local/sbin/update_cron'), 'the install script runs update_cron');
        T::ok(str_contains($s, '/usr/local/emhttp/plugins/3u/scripts/3u" cron'), 'and writes the cron file with 3u cron');
    }

    public static function testFreshInstallMakesTheLineLive(): void {
        [$rc, $table, $root] = self::install(false);
        T::eq(0, $rc, 'the install script exits 0');
        T::eq(1, self::count($table, self::LINE), 'a fresh install (3u.plg not yet listed) puts 3U\'s line in the crontab once');
        T::eq(1, self::count($table, self::DYNAMIX), 'and keeps the lines that were already there');
        threeu_rrmdir($root);
    }

    public static function testUpgradeKeepsOneLine(): void {
        [$rc, $table, $root] = self::install(true);
        T::eq(0, $rc, 'the install script exits 0');
        T::eq(1, self::count($table, self::LINE), 'an upgrade (3u.plg listed) has 3U\'s line exactly once');
        T::eq(1, self::count($table, self::DYNAMIX), 'and keeps the dynamix line once');
        threeu_rrmdir($root);
    }

    public static function testScheduleOffAddsNoLine(): void {
        [$rc, $table, $root] = self::install(false, '');
        T::eq(0, $rc, 'the install script exits 0');
        T::eq(0, substr_count($table, '/plugins/3u/scripts/3u'), 'with the schedule off, no 3U line is added');
        T::eq(1, self::count($table, self::DYNAMIX), 'and the dynamix line stays');
        threeu_rrmdir($root);
    }

    public static function testACommentedCopyIsNotTheLiveLine(): void {
        [$rc, $table, $root] = self::install(false, self::LINE, '# ' . self::LINE);
        T::eq(0, $rc, 'the install script exits 0');
        T::eq(1, self::count($table, self::LINE), 'a commented-out copy elsewhere in the crontab does not count: the live line is added');
        threeu_rrmdir($root);
    }

    public static function testAFailedReadLeavesTheTable(): void {
        [$rc, $table, $root] = self::install(false, self::LINE, '', true);
        T::eq(0, $rc, 'the install script exits 0');
        T::eq(1, self::count($table, self::DYNAMIX), 'when crontab -l fails, the table is not rewritten from an empty read');
        threeu_rrmdir($root);
    }

    public static function testAnEmptyTableGetsTheLine(): void {
        [$rc, $table, $root] = self::install(false);
        T::eq(0, $rc, 'the install script exits 0');
        // no cron file of any listed plugin and no table: update_cron deletes the table
        @unlink($root . '/boot/config/plugins/dynamix/monitor.cron');
        @unlink($root . '/etc/cron.d/root');
        $run = proc_open(['bash', $root . '/install.sh'], [0 => ['file', '/dev/null', 'r'], 1 => ['file', $root . '/install.out', 'w'],
            2 => ['file', $root . '/install.out', 'a']], $pipes, $root, ['PATH' => $root . '/stub-bin:' . (getenv('PATH') ?: '/usr/bin:/bin')]);
        T::eq(0, proc_close($run), 'a run with no other cron line and no table exits 0');
        T::eq(1, self::count((string)@file_get_contents($root . '/etc/cron.d/root'), self::LINE), 'and the table it writes holds 3U\'s line');
        threeu_rrmdir($root);
    }
}
