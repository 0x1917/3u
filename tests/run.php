<?php
/**
 * 3U — zero-dependency test runner + lint/static checks.
 *
 *   tools/php tests/run.php          run unit tests
 *   tools/php tests/run.php --lint   lint + static checks
 *
 * No composer/phpunit (Unraid compatibility forbids runtime deps). Each
 * tests/*Test.php defines a class with public static test*() methods.
 */

error_reporting(E_ALL);
ini_set('display_errors', '1');
$ROOT = dirname(__DIR__);
// Tests never reach the real notify script. Run on an Unraid server, a test that
// provokes a failed check would otherwise send a real "3U: Failure" notice. A
// path that does not exist behaves as CI does, where the script is absent;
// child processes (the runner tests) inherit it.
putenv('THREEU_NOTIFY_SCRIPT=' . sys_get_temp_dir() . '/3u-tests-no-notify-script');
$INC = $ROOT . '/source/include';
require_once $INC . '/helpers.php';
require_once $INC . '/Version.php';
require_once $INC . '/Policy.php';
require_once $INC . '/Config.php';
require_once $INC . '/Cron.php';
require_once $INC . '/Inventory.php';
require_once $INC . '/Changelog.php';
require_once $INC . '/Registry.php';
require_once $INC . '/ImageVersions.php';
require_once $INC . '/Notify.php';
require_once $INC . '/Updater.php';
require_once $INC . '/Check.php';

/** Tiny assert helper. */
final class T {
    public static int $pass = 0;
    public static int $fail = 0;
    public static array $failures = [];

    /**
     * The canonical 3U log-line shape: `YYYY-MM-DD HH:MM:SS:<level>:3u: <message>`
     * (threeu_log_line in source/include/helpers.php; the frontend's console
     * pane keys on the same block). The timestamp and the metadata fields are
     * colon-delimited and the message starts after the final colon.
     */
    public const LOG_META = '/^(\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}):(info|warn|error):(3u): (.*)$/';

    /**
     * Every well-formed 3U log line in a captured output, as
     * ['level' => …, 'msg' => …]. Captured stdout can carry other text (child
     * noise, stub chatter), so assertions read the parsed lines, not raw
     * substrings.
     */
    public static function logLines(string $out): array {
        $found = [];
        foreach (preg_split('/\r?\n/', $out) as $line) {
            if (preg_match(self::LOG_META, $line, $m)) {
                $found[] = ['level' => $m[2], 'msg' => $m[4]];
            }
        }
        return $found;
    }

    /** The message halves of every well-formed 3U log line in $out. */
    public static function logMsgs(string $out): array {
        return array_column(self::logLines($out), 'msg');
    }

    /** The message half of ONE well-formed log line (metadata stripped). */
    public static function logMsg(string $line): string {
        $lines = self::logLines($line);
        if (count($lines) !== 1) {
            self::ok(false, 'expected exactly one well-formed log line: ' . var_export($line, true));
            return $line;
        }
        return $lines[0]['msg'];
    }

    public static function ok(bool $cond, string $msg): void {
        if ($cond) { self::$pass++; return; }
        self::$fail++;
        self::$failures[] = $msg;
        fwrite(STDERR, "  FAIL: {$msg}\n");
    }
    public static function eq($exp, $got, string $msg): void {
        if ($exp === $got) { self::$pass++; return; }
        self::$fail++;
        $d = 'expected ' . var_export($exp, true) . ', got ' . var_export($got, true);
        self::$failures[] = "$msg — $d";
        fwrite(STDERR, "  FAIL: {$msg} — {$d}\n");
    }
}

function threeu_tmpdir(string $tag): string {
    $dir = sys_get_temp_dir() . '/threeu-test-' . $tag . '-' . getmypid() . '-' . substr(md5((string)mt_rand()), 0, 6);
    if (is_dir($dir)) threeu_rrmdir($dir);
    mkdir($dir, 0777, true);
    return $dir;
}
function threeu_rrmdir(string $dir): void {
    foreach (glob($dir . '/*') ?: [] as $f) {
        if (is_dir($f)) threeu_rrmdir($f); else @unlink($f);
    }
    @rmdir($dir);
}

/**
 * The frontend controller's source as one string: the fragments under
 * source/javascript/threeu/ in filename order when they exist, else the single
 * file. The payload serves one concatenated script, so the tests read the same
 * bytes the browser gets (tests/js/threeu-source.js does the same for node).
 */
function threeu_js(): string {
    $dir = dirname(__DIR__) . '/source/javascript/threeu';
    $parts = glob($dir . '/*.js') ?: [];
    sort($parts, SORT_STRING);
    if ($parts) {
        return implode('', array_map(fn ($p) => (string)file_get_contents($p), $parts));
    }
    return (string)file_get_contents(dirname(__DIR__) . '/source/javascript/threeu.js');
}

/**
 * Count visible pixels of a PNG whose channels disagree (R != G or G != B).
 * Pure PHP (zlib inflate + per-scanline unfilter) so the grayscale-icon lint
 * needs no GD. Returns: >0 visible colour pixels, 0 grayscale (or a
 * grayscale-by-definition PNG type), <0 structure the check cannot decode
 * (1 signature, 2 unsupported depth/type/interlace, 3 inflate/length, 4 filter).
 */
function threeu_png_visible_colour_px(string $path): int {
    $raw = (string)file_get_contents($path);
    if (substr($raw, 0, 8) !== "\x89PNG\r\n\x1a\n") return -1;
    $idat = '';
    $w = $h = $bd = $ct = $il = -1;
    for ($pos = 8; $pos + 12 <= strlen($raw); ) {
        $len = unpack('N', substr($raw, $pos, 4))[1];
        $type = substr($raw, $pos + 4, 4);
        $data = substr($raw, $pos + 8, $len);
        if ($type === 'IHDR') {
            $f = unpack('Nw/Nh/Cbd/Cct/Ccm/Cfl/Cil', $data);
            $w = $f['w']; $h = $f['h']; $bd = $f['bd']; $ct = $f['ct']; $il = $f['il'];
        } elseif ($type === 'IDAT') { $idat .= $data; }
        elseif ($type === 'IEND') { break; }
        $pos += 12 + $len;
    }
    if ($w < 1 || $h < 1 || $idat === '') return -1;
    if ($bd !== 8 || $il !== 0) return -2;
    $channels = ([0 => 1, 2 => 3, 4 => 2, 6 => 4])[$ct] ?? 0;
    if ($channels === 0) return -2; // palette PNGs: not decoded here
    $stride = $w * $channels;
    $buf = @gzuncompress($idat);
    if ($buf === false || strlen($buf) !== ($stride + 1) * $h) return -3;
    $colour = 0;
    $prev = str_repeat("\x00", $stride);
    $p = 0;
    for ($y = 0; $y < $h; $y++) {
        $ft = ord($buf[$p]);
        $line = substr($buf, $p + 1, $stride);
        $p += $stride + 1;
        $cur = str_repeat("\x00", $stride);
        for ($i = 0; $i < $stride; $i++) {
            $x = ord($line[$i]);
            $a = $i >= $channels ? ord($cur[$i - $channels]) : 0;
            $b = ord($prev[$i]);
            $c = $i >= $channels ? ord($prev[$i - $channels]) : 0;
            if ($ft === 0) $v = $x;
            elseif ($ft === 1) $v = $x + $a;
            elseif ($ft === 2) $v = $x + $b;
            elseif ($ft === 3) $v = $x + (($a + $b) >> 1);
            elseif ($ft === 4) {
                $pp = $a + $b - $c; $pa = abs($pp - $a); $pb = abs($pp - $b); $pc = abs($pp - $c);
                $v = $x + ($pa <= $pb && $pa <= $pc ? $a : ($pb <= $pc ? $b : $c));
            } else return -4;
            $cur[$i] = chr($v & 0xFF);
        }
        if ($ct === 6) { // RGBA: fully transparent px are not visible
            for ($i = 0; $i + 3 < $stride; $i += 4) {
                if ($cur[$i + 3] !== "\x00"
                    && ($cur[$i] !== $cur[$i + 1] || $cur[$i + 1] !== $cur[$i + 2])) $colour++;
            }
        } elseif ($ct === 2) { // RGB: every px is visible
            for ($i = 0; $i + 2 < $stride; $i += 3) {
                if ($cur[$i] !== $cur[$i + 1] || $cur[$i + 1] !== $cur[$i + 2]) $colour++;
            }
        } // types 0/4 are grayscale by definition
        $prev = $cur;
    }
    return $colour;
}

// Tests
if ($argc < 2 || $argv[1] !== '--lint') {
    $files = glob(__DIR__ . '/*Test.php') ?: [];
    sort($files);
    $suites = [];
    foreach ($files as $f) {
        $class = basename($f, '.php');
        if ($class === 'run') continue;
        require_once $f;
        $suites[] = $class;
    }
    foreach ($suites as $class) {
        echo str_pad($class, 28), ' ';
        $before = T::$fail;
        foreach (get_class_methods($class) as $m) {
            if (!str_starts_with($m, 'test')) continue;
            $class::$m();
        }
        echo (T::$fail === $before) ? "ok\n" : "FAILED\n";
    }
    printf("\n%d passed, %d failed\n", T::$pass, T::$fail);
    exit(T::$fail === 0 ? 0 : 1);
}

// Lint
echo "== php -l: payload + tests ==\n";
$bad = 0;
$phpFiles = array_merge(
    glob($ROOT . '/source/*.php') ?: [],
    glob($ROOT . '/source/include/*.php') ?: [],
    glob($ROOT . '/tests/*.php') ?: []
);
foreach ($phpFiles as $f) {
    $o = [];  // exec() appends: a failure must print its own output only
    exec(escapeshellarg($ROOT . '/tools/php') . ' -l ' . escapeshellarg($f) . ' 2>&1', $o, $c);
    if ($c !== 0) { echo "  FAIL {$f}\n" . implode("\n", $o) . "\n"; $bad++; }
}
echo count($phpFiles), " php files linted\n";

echo "== .page files (frontend territory; linted when present) ==\n";
$pages = glob($ROOT . '/source/pages/*.page') ?: [];
$allowedHeader = ['Menu', 'Type', 'Title', 'Name', 'Icon', 'Href', 'Link', 'Tag', 'Code', 'Cond', 'Tabs', 'Lock', 'Nchan', 'Focus'];
foreach ($pages as $p) {
    $raw = (string)file_get_contents($p);
    $parts = explode("\n---\n", $raw, 2);
    if (count($parts) !== 2) { echo "  FAIL {$p}: missing --- separator\n"; $bad++; continue; }
    $ini = @parse_ini_string($parts[0]);
    if ($ini === false) { echo "  FAIL {$p}: header INI parse\n"; $bad++; continue; }
    foreach (array_keys($ini) as $k) {
        if (!in_array($k, $allowedHeader, true)) { echo "  FAIL {$p}: header key '$k' not allowed\n"; $bad++; }
    }
    $tmp = tempnam(sys_get_temp_dir(), 'page');
    file_put_contents($tmp, $parts[1]); // body linted as-is (HTML with PHP islands is valid)
    $o = [];
    exec(escapeshellarg($ROOT . '/tools/php') . ' -l ' . escapeshellarg($tmp) . ' 2>&1', $o, $c);
    @unlink($tmp);
    if ($c !== 0) { echo "  FAIL {$p}: php body lint\n" . implode("\n", $o) . "\n"; $bad++; }
    else echo "  ok {$p}\n";
}
if (!$pages) echo "  (none yet — frontend builder territory)\n";

echo "== plugin registration & navigation (Plugins-page row, /ThreeU tab group, Settings > User Utilities) ==\n";
// 3U must be reachable from its row on the Unraid Plugins page and from the
// Settings > "User Utilities" section. The framework collects top-navigation
// pages with find_pages('Tasks') / find_pages('Buttons') — a page whose Menu
// holds that token — and finds the tabs of a page from find_pages('<page name>')
// when that page is Type="xmenu". A Settings section groups its children the
// same way: the OS page dynamix/Utilities.page (Title="User Utilities") holds
// every page whose Menu holds the token "Utilities". tests/SettingsEntryTest.php
// reproduces the grouping and asserts the placement and the link. The optional
// sidebar shortcut (ThreeUSidebar.page) is the one sanctioned Buttons page:
// its Cond follows the saved settings, tested by SidebarSettingTest.
$pageDir = $ROOT . '/source';
$header = [];
foreach ($pages as $p) {
    $parts = explode("\n---\n", (string)file_get_contents($p), 2);
    $header[basename($p, '.page')] = @parse_ini_string($parts[0]) ?: [];
}
$parent = array_keys(array_filter($header, fn($h) => ($h['Type'] ?? '') === 'xmenu'));
if (count($parent) !== 1) {
    echo '  FAIL: exactly one page must be Type="xmenu" (the /ThreeU group parent), found ' . count($parent) . "\n"; $bad++;
} else {
    $landing = $parent[0];
    // The Settings > "User Utilities" registration, and nothing else: the page
    // name is the section's Menu token, so no ":rank" is needed (the section
    // sorts by page name), and a navigation token (Tasks/Buttons) or the
    // favourites token (which would list the page on the Favorites page too)
    // must not ride along.
    $menuTokens = isset($header[$landing]['Menu'])
        ? preg_split('/\s+/', trim((string)$header[$landing]['Menu'])) : [];
    if ($menuTokens !== ['Utilities']) {
        echo "  FAIL: {$landing}.page must carry Menu=\"Utilities\" — the Settings > User Utilities entry — found \"" . ($header[$landing]['Menu'] ?? '') . "\"\n"; $bad++;
    }
    $tabs = [];
    $navButtons = 0;
    foreach ($header as $n => $h) {
        if ($n === $landing) continue;
        $menu = $h['Menu'] ?? '';
        if (strtok($menu, ':') === 'Buttons' || strtok($menu, ':') === 'Tasks') { $navButtons++; continue; }
        if ($menu === '' || strtok($menu, ':') !== $landing) {
            echo "  FAIL: {$n}.page must carry Menu=\"{$landing}:<rank>\" to be a tab of /{$landing}\n"; $bad++;
            continue;
        }
        [, $rank] = array_pad(explode(':', $menu, 2), 2, '');
        if (isset($tabs[$rank])) { echo "  FAIL: tab rank \"{$rank}\" used twice\n"; $bad++; }
        $tabs[$rank] = $n;
    }
    ksort($tabs, SORT_NATURAL);
    if (count($tabs) !== count($header) - 1 - $navButtons) { echo "  FAIL: every non-landing page needs a distinct tab rank\n"; $bad++; }
    echo '  ok /' . $landing . ' (Menu="Utilities" -> Settings > User Utilities) hosts ' . count($tabs) . ' tab(s): ' . implode(', ', $tabs)
        . ' + ' . $navButtons . " optional nav button(s)\n";
    // Plugins page row: ShowPlugins.php builds href="/$launch", so a leading slash is wrong
    preg_match('/<!ENTITY\s+launch\s+"([^"]*)">/', (string)file_get_contents($ROOT . '/3u.plg'), $m);
    $launch = $m[1] ?? '';
    if ($launch === '' || str_starts_with($launch, '/')) {
        echo "  FAIL: launch entity \"{$launch}\" must be relative — the Plugins page prefixes a slash\n"; $bad++;
    } elseif (!isset($header[basename($launch)])) {
        echo "  FAIL: launch \"{$launch}\" does not resolve to a .page in the payload\n"; $bad++;
    } else {
        echo "  ok Plugins-page row launch=\"{$launch}\" -> /{$launch}\n";
    }
}

echo "== javascript (frontend territory; linted when present) ==\n";
$jsFiles = glob($ROOT . '/source/javascript/*.js') ?: [];
$node = trim((string)exec('which node 2>/dev/null'));
foreach ($jsFiles as $j) {
    if ($node === '') { echo "  SKIP {$j}: node unavailable\n"; continue; }
    $o = [];
    exec($node . ' --check ' . escapeshellarg($j) . ' 2>&1', $o, $c);
    if ($c !== 0) { echo "  FAIL {$j}\n" . implode("\n", $o) . "\n"; $bad++; }
    else echo "  ok {$j}\n";
}
if (!$jsFiles) echo "  (none yet — frontend builder territory)\n";
/* The controller is authored as fragments under source/javascript/threeu/ and
   served as ONE script, so the assembled text is what the browser must parse.
   The per-file loop above cannot see the fragments (they are one function
   scope split across files, and no fragment parses alone). */
if ($node !== '') {
    $assembled = threeu_tmpdir('threeu-js-lint') . '/threeu.js';
    file_put_contents($assembled, threeu_js());
    $jo = []; $jc = 0;
    exec($node . ' --check ' . escapeshellarg($assembled) . ' 2>&1', $jo, $jc);
    if ($jc !== 0) {
        echo "  FAIL the assembled frontend controller does not parse\n" . implode("\n", $jo) . "\n";
        $bad++;
    } else {
        $n = count(glob($ROOT . '/source/javascript/threeu/*.js') ?: []);
        echo "  ok (frontend controller parses as one script" . ($n ? ", {$n} fragments" : '') . ")\n";
    }
}

echo "== workflow action pins ==\n";
/* A third-party action named by tag runs whatever that tag points at TODAY, so
   the code executing in the job is not fixed by this repository's content. Pin
   every `uses:` to a 40-character commit SHA. A local action (./path) is part
   of this tree and needs no pin. Composite actions under .github/actions/ use
   the same `uses:` lines, so they are scanned too. */
$wfBad = 0;
$wfFiles = array_merge(
    glob($ROOT . '/.github/workflows/*.yml') ?: [],
    glob($ROOT . '/.github/actions/*/action.yml') ?: [],
    glob($ROOT . '/.github/actions/*/action.yaml') ?: []
);
foreach ($wfFiles as $wf) {
    foreach (file($wf, FILE_IGNORE_NEW_LINES) ?: [] as $ln => $line) {
        if (!preg_match('/^\s*(?:-\s*)?uses:\s*(\S+)/', (string)$line, $m)) continue;
        $ref = $m[1];
        if (str_starts_with($ref, './') || str_starts_with($ref, 'docker://')) continue;
        if (!preg_match('~^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+(?:/[^@]+)?@[0-9a-f]{40}$~', $ref)) {
            echo "  FAIL " . substr($wf, strlen($ROOT) + 1) . ':' . ($ln + 1) . ": {$ref} is not pinned to a commit SHA\n";
            $wfBad++;
        }
    }
}
if ($wfBad === 0) {
    echo "  ok (every third-party action is pinned to a commit SHA)\n";
} else {
    $bad += $wfBad;
}

echo "== placeholder style ==\n";
// ONE placeholder, ONE style, in every column: the em dash is emitted through
// a single helper as the whole cell content (so no value cell's own type — the
// .thu-mono digest cell is 12px bold, less than half the table's dash width —
// can restyle it) and its type is declared in one stylesheet rule. A bare
// `esc(NIL)` anywhere means a call site bypassed the helper: it would render
// the placeholder without the rule, i.e. exactly the inconsistency this pins.
$threeuJs = threeu_js();
$threeuCss = (string)file_get_contents($ROOT . '/source/sheets/threeu.css');
$phBad = 0;
if (!str_contains($threeuJs, 'function nilSpan()')) {
    echo "  FAIL: threeu.js has no nilSpan() — the one placeholder renderer\n"; $bad++; $phBad++;
}
if (!preg_match('/\.thu-nil\s*\{[^}]*font:/', $threeuCss)) {
    echo "  FAIL: threeu.css declares no .thu-nil type — the placeholder style\n"; $bad++; $phBad++;
}
if (preg_match('/esc\(NIL\)/', $threeuJs)) {
    echo "  FAIL: threeu.js renders NIL outside nilSpan()\n"; $bad++; $phBad++;
}
if ($phBad === 0) echo "  ok (one renderer, one style rule, no bypass)\n";

echo "== settings panel shape ==\n";
$settingsJs = $ROOT . '/source/javascript/threeu-settings.js';
$rawJs = (string)file_get_contents($settingsJs);
$shapeBad = 0;
// ...and each item type has its own release-age control
foreach (['releaseAge.pluginMinDays', 'releaseAge.imageMinDays'] as $own) {
    if (!str_contains($rawJs, 'data-path="' . $own . '"')) { echo "  FAIL: no {$own} control in the settings form\n"; $bad++; $shapeBad++; }
}
// monthly frequency offered, presets in sync with the backend map
if (!preg_match('/value="monthly"/', $rawJs)) { echo "  FAIL: no monthly frequency option\n"; $bad++; $shapeBad++; }
// ...and the schedule can be turned off entirely (the "off" value, labeled "Off", offered first)
if (!preg_match('/value="off"/', $rawJs)) { echo "  FAIL: no off frequency option\n"; $bad++; $shapeBad++; }
// ...and every preset line is rounded to a whole hour (the client map must
// equal Cron::PRESETS — a stray-minute preset is the regression this pins)
preg_match('/var PRESETS = \{(.*?)\};/', $rawJs, $presetBlock);
preg_match_all('/(hourly|daily|weekly|monthly)\s*:\s*\'([^\']+)\'/', $presetBlock[1] ?? '', $pm, PREG_SET_ORDER);
$jsPresets = [];
foreach ($pm as $m) { $jsPresets[$m[1]] = $m[2]; }
foreach (Cron::PRESETS as $preset => $expr) {
    if (($jsPresets[$preset] ?? null) !== $expr) {
        echo "  FAIL: JS {$preset} preset '" . ($jsPresets[$preset] ?? 'missing') . "' != backend '{$expr}'\n";
        $bad++; $shapeBad++;
    }
    if (!str_starts_with($expr, '0 ')) { echo "  FAIL: preset {$preset} is not on the hour: {$expr}\n"; $bad++; $shapeBad++; }
}
// The Custom field's first-switch example must be a real five-field line: the
// panel shows it to the user as the shape of a cron expression, so a broken
// example teaches a broken schedule.
preg_match('/var DEFAULT_CUSTOM = \'([^\']+)\'/', $rawJs, $exampleM);
if (!isset($exampleM[1]) || !Cron::validateExpr($exampleM[1])) {
    echo "  FAIL: the custom cron default is missing or not a valid five-field expression\n"; $bad++; $shapeBad++;
}
// The Custom fallback is the DAILY schedule, so a user who opens
// Custom never sees a line the Daily preset would not produce.
if (($exampleM[1] ?? null) !== Cron::PRESETS['daily']) {
    echo "  FAIL: the custom cron default '" . ($exampleM[1] ?? 'missing') . "' != the daily preset '"
        . Cron::PRESETS['daily'] . "'\n";
    $bad++; $shapeBad++;
}
// the delivery checkboxes render
if (!str_contains($rawJs, 'data-tu-bit="1"')) { echo "  FAIL: the delivery bitmask controls are missing\n"; $bad++; $shapeBad++; }
// section order: Schedule leads and the GitHub API section closes the panel
preg_match_all('/<legend>([^<]*)<\/legend>/', $rawJs, $legM);
$legends = $legM[1];
$expectedLegends = ['Schedule', 'Auto-updates', 'Notifications', 'Interface', 'API Tokens'];
if ($legends !== $expectedLegends) {
    echo '  FAIL: settings sections out of order: ' . implode(', ', $legends) . "\n"; $bad++; $shapeBad++;
}
// the donation stub is no longer in the panel; it lives in the page header
// (ThreeUSettings.page), pinned by DonationButtonTest.
// the unsaved-changes note tracks the difference from the loaded settings
if (!str_contains($rawJs, 'function isDirty()') || !str_contains($rawJs, 'function canonical(')) {
    echo "  FAIL: no dirty-state comparison against the loaded settings\n"; $bad++; $shapeBad++;
}
// ...and the test button reports what the notify script did
if (!str_contains($rawJs, 'function testNotificationFeedback(')) {
    echo "  FAIL: the test-notification feedback path is missing\n"; $bad++; $shapeBad++;
}
preg_match_all('/<option value="(hourly|daily|weekly|monthly|custom)"[^>]*>([^<]*)</', $rawJs, $optM);
if (count(array_unique($optM[1])) !== 5) { echo '  FAIL: expected 5 frequency options, found ' . count(array_unique($optM[1])) . "\n"; $bad++; $shapeBad++; }
// active schedule is a human phrase, not the raw cron line
if (!str_contains($rawJs, 'function describeCron')) { echo "  FAIL: no describeCron for the active-schedule phrase\n"; $bad++; $shapeBad++; }
// the optional GitHub token is a masked field (type=password)
if (!preg_match('/<input[^>]*type="password"[^>]*data-path="github\.token"/', $rawJs)) {
    echo "  FAIL: no masked github.token input in the settings panel\n"; $bad++; $shapeBad++;
}
if ($shapeBad === 0) echo "  ok (per-type release ages, monthly offered, presets rounded and in sync, custom default valid, section order, token masked, dirty state)\n";

echo "== default-settings.json sanity ==\n";
$d = threeu_json_read($ROOT . '/source/default-settings.json');
$expectKeys = ['version', 'plugins', 'containers', 'schedule', 'autoUpdate', 'notify', 'releaseAge', 'sidebar', 'github', 'dockerhub'];
if (!is_array($d)) { echo "  FAIL: unparseable\n"; $bad++; }
else {
    $missing = array_diff($expectKeys, array_keys($d));
    $extra = array_diff(array_keys($d), $expectKeys);
    if ($missing || $extra) { echo '  FAIL: keys mismatch missing=' . implode(',', $missing) . ' extra=' . implode(',', $extra) . "\n"; $bad++; }
    else echo "  ok (keys == the documented set)\n";
    $v = Config::validate($d);
    if ($v['errors']) { echo '  FAIL: defaults do not validate: ' . json_encode($v['errors']) . "\n"; $bad++; }
    else echo "  ok (defaults pass Config::validate)\n";
}

echo "== 3u.plg XML well-formedness + required attrs ==\n";
$plgPath = $ROOT . '/3u.plg';
if (!is_file($plgPath)) { echo "  FAIL: 3u.plg missing\n"; $bad++; }
else {
    $raw = (string)file_get_contents($plgPath);
    $prev = libxml_use_internal_errors(true);
    $xml = simplexml_load_string($raw);
    libxml_clear_errors(); libxml_use_internal_errors($prev);
    if ($xml === false) { echo "  FAIL: not well-formed XML\n"; $bad++; }
    else {
        $ok = true;
        foreach (['name', 'version', 'pluginURL', 'min', 'launch'] as $attr) {
            if ((string)($xml[$attr] ?? '') === '') { echo "  FAIL: missing attr {$attr}\n"; $bad++; $ok = false; }
        }
        if (!isset($xml->CHANGES)) { echo "  FAIL: missing <CHANGES>\n"; $bad++; }
        if (!str_contains($raw, 'SHA256')) { echo "  FAIL: FILE block must carry <SHA256>\n"; $bad++; }
        if (!str_contains($raw, 'Method="remove"')) { echo "  FAIL: no Method=\"remove\" INLINE\n"; $bad++; }
        if (!preg_match('/^\s*<!ENTITY\s+\w+\s+"[^"]*">/m', $raw)) { echo "  FAIL: entities must be quoted\n"; $bad++; }
        if ($ok) echo "  ok (well-formed, attrs present)\n";
    }
}

echo "== version identity (3u.plg entity vs the plugin constant) ==\n";
// One source of truth for the version: the 3u.plg <!ENTITY version>. The
// build stamps it into the packaged helpers.php, but tools/deploy.sh ships
// source/ verbatim, so the checkout constant must agree with the manifest or
// the fast loop reports a stale version while install.sh verify fails.
$helpersVerRaw = (string)file_get_contents($ROOT . '/source/include/helpers.php');
$plgVerRaw = (string)file_get_contents($plgPath);
if (!preg_match("/define\\('THREEU_VERSION', '([^']*)'\\)/", $helpersVerRaw, $hv)) {
    echo "  FAIL: source/include/helpers.php no longer defines THREEU_VERSION\n"; $bad++;
} elseif (!preg_match('/<!ENTITY\\s+version\\s+"([^"]*)">/', $plgVerRaw, $pv)) {
    echo "  FAIL: 3u.plg declares no version entity\n"; $bad++;
} elseif ($hv[1] !== $pv[1]) {
    echo "  FAIL: THREEU_VERSION '{$hv[1]}' != 3u.plg version '{$pv[1]}' — bump them together (docs/development.md, Versioning)\n"; $bad++;
} else {
    echo "  ok THREEU_VERSION == 3u.plg version ({$hv[1]})\n";
}

echo "== brand assets (Plugins-page row icon + shipped artwork) ==\n";
$brandDir = $ROOT . '/assets/icons';
// the 48 px icon in assets/icons/ ships as plugins/3u/3u.png (build/stage.sh): the
// Plugins-page row icon (3u.plg icon="3u.png") and the page logo. dynamix's
// icon() looks in images/ first, then the plugin root, where this one lands.
$payloadIcon = $brandDir . '/icon-48.png';
$plgRaw = (string)file_get_contents($plgPath);
if (!preg_match('/<PLUGIN\b[^>]*\bicon="([^"]*)"/s', $plgRaw, $im)) {
    echo "  FAIL: 3u.plg has no icon attribute\n"; $bad++;
} elseif ($im[1] !== '3u.png') {
    echo "  FAIL: icon=\"{$im[1]}\" is not the shipped 3u.png\n"; $bad++;
} elseif (!is_file($payloadIcon)) {
    echo "  FAIL: assets/icons/icon-48.png, the shipped icon, is missing\n"; $bad++;
} else {
    echo "  ok icon=\"3u.png\" <- assets/icons/icon-48.png\n";
}
$buildRaw = (string)file_get_contents($ROOT . '/build/build.sh');
if (!str_contains($buildRaw, 'usr/local/emhttp/plugins/3u/3u.png')) {
    echo "  FAIL usr/local/emhttp/plugins/3u/3u.png: not in the build manifest\n"; $bad++;
} else {
    echo "  ok the icon is in the build manifest\n";
}
// the plugin icon renders grayscale: every visible pixel has R == G == B
$n = threeu_png_visible_colour_px($payloadIcon);
if ($n > 0) { echo "  FAIL {$payloadIcon}: {$n} visible colour pixel(s)\n"; $bad++; }
elseif ($n < 0) { echo "  FAIL {$payloadIcon}: grayscale check cannot decode this PNG (code {$n})\n"; $bad++; }
else echo "  ok the icon is grayscale (R == G == B on every visible pixel)\n";
// artwork integrity: PNG signature + 16 px floor, SVG well-formed
$art = glob($brandDir . '/*.png') ?: [];
$artBad = 0;
foreach ($art as $p) {
    if ((string)file_get_contents($p, false, null, 0, 8) !== "\x89PNG\r\n\x1a\n") {
        echo "  FAIL {$p}: not a PNG\n"; $bad++; $artBad++;
        continue;
    }
    $dim = unpack('Nw/Nh', (string)file_get_contents($p, false, null, 16, 8));
    if ($dim['w'] < 16 || $dim['h'] < 16) {
        echo "  FAIL {$p}: {$dim['w']}x{$dim['h']} is below the 16 px floor\n"; $bad++; $artBad++;
    }
}
foreach (glob($brandDir . '/*.svg') ?: [] as $s) {
    if (@simplexml_load_string((string)file_get_contents($s)) === false) {
        echo "  FAIL {$s}: not well-formed XML\n"; $bad++; $artBad++;
    }
}
if ($artBad === 0) {
    echo '  ok ' . count($art) . ' PNG files and ' . count(glob($brandDir . '/*.svg') ?: [])
        . " SVG masters are intact\n";
}

echo $bad === 0 ? "\nLINT OK\n" : "\nLINT FAILURES: {$bad}\n";
exit($bad === 0 ? 0 : 1);
