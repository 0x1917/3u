<?php
/**
 * NotifyTest — the Unraid notify-script contract.
 *
 * The OS `-x` single ticket is a per-BOOT dedupe: the script names the ticket
 * "{event}-ticket.notify", keeps it in /tmp and returns early while it exists,
 * so one notice per event lands per boot and the rest are silent until a
 * reboot. 3U therefore sends its summaries ticketless and dedupes on the
 * notice's CONTENT (a signature in a sidecar file beside state.json): an
 * identical set is not news, a changed set is. The test button is ticketless
 * as a matter of course.
 *
 * Every command is built here with an injected executor (the class takes one),
 * so the exact shell line is asserted without a live server.
 */
final class NotifyTest {
    private const SCRIPT = '/usr/local/emhttp/plugins/dynamix/scripts/notify';

    /** Collector for the commands the class hands to its executor. */
    private static function log(): stdClass {
        $h = new stdClass();
        $h->cmds = [];
        return $h;
    }

    private static function notify(stdClass $log, int $exit = 0, ?array $settings = null, ?string $dir = null,
                                   ?array $overrides = null): Notify {
        $dir = $dir ?? threeu_tmpdir('notify');
        return new Notify($settings ?? self::settings(), self::SCRIPT,
            function (string $cmd) use ($log, $exit): int { $log->cmds[] = $cmd; return $exit; },
            ['stateFile' => $dir . '/state.json', 'stateDir' => $dir,
             'ledgerFile' => $dir . '/announced.json'] + ($overrides ?? []));
    }

    /** A row shaped as Check::autoPhase hands it over: id, name, and the
     *  upstream identity the announced ledger is keyed on. */
    private static function row(string $id, string $version, string $digest): array {
        return ['id' => $id, 'name' => $id, 'upstreamVersion' => $version, 'remoteDigest' => $digest];
    }

    private static function settings(array $override = []): array {
        return ['notify' => array_merge([
            'enabled' => true, 'bitmask' => 5,
        ], $override)];
    }

    /** The -m value of a built command: the notice body. */
    private static function detailOf(string $cmd): string {
        preg_match("/-m '([^']*)'/s", $cmd, $m);
        return str_replace('\\n', "\n", $m[1] ?? '');
    }

    /** The -e value of a built command. */
    private static function eventOf(string $cmd): string {
        preg_match("/-e '([^']*)'/", $cmd, $m);
        return $m[1] ?? '';
    }

    /** Every send() line carries event, subject, importance override and deep link. */
    private static function assertShape(string $cmd, string $subject, string $importance, string $event = 'Unraid Update Utility'): void {
        T::ok(str_starts_with($cmd, escapeshellarg(self::SCRIPT)), "command runs the notify script: $cmd");
        T::ok(str_contains($cmd, '-e ' . escapeshellarg($event)), "event is $event: $cmd");
        T::ok(str_contains($cmd, '-s ' . escapeshellarg($subject)), "subject carried: $cmd");
        T::ok(str_contains($cmd, '-i ' . escapeshellarg($importance)),
            "importance override with the configured bitmask: $cmd");
        T::ok(str_contains($cmd, "-l '/ThreeU'"), "deep link to the 3U page: $cmd");
    }

    /**
     * The settings test button must create a notification on EVERY click: its
     * command is ticketless (no -x), so the notify script's per-event archive
     * file cannot swallow the second click.
     */
    /** The suite itself must never send a real notification, even on a server. */
    public static function testTheSuiteNeverReachesTheRealNotifyScript(): void {
        $script = threeu_paths()['notifyScript'];
        T::ok($script !== self::SCRIPT, "tests run with the notify script redirected: $script");
        T::ok(!is_file($script), 'and the redirect target does not exist, as on CI');
    }

    public static function testTestNotificationAlwaysLands(): void {
        $log = self::log();
        $notify = self::notify($log);

        $first = $notify->test();
        $second = $notify->test();

        T::eq(2, count($log->cmds), 'two test clicks run the notify script twice');
        foreach ($log->cmds as $i => $cmd) {
            T::ok(preg_match('/\s-x(\s|$)/', $cmd) !== 1,
                'test notification sends no single-ticket flag (click ' . ($i + 1) . '): ' . $cmd);
        }
        self::assertShape($log->cmds[0], '3U: Updates Available (test)', 'normal 5');
        T::eq(['sent' => true, 'exitCode' => 0], $first, 'a clean exit reports sent');
        T::eq(['sent' => true, 'exitCode' => 0], $second, 'the repeat click is reported sent too');
    }

    /**
     * The test payload follows the updates-available template: same event, a
     * real count line in the description, the same bulleted body, and a "(test)"
     * marker on the subject so it cannot pass for a real check.
     */
    public static function testTestPayloadFollowsTheUpdatesTemplate(): void {
        $log = self::log();
        $notify = self::notify($log);
        $notify->test();
        $cmd = $log->cmds[0];

        self::assertShape($cmd, '3U: Updates Available (test)', 'normal 5');
        T::eq('2 updates available (1 plugin, 1 container)', self::descriptionOf($cmd),
            'the description carries a count line in the real format');
        T::eq("Plugins:\n- sample-plugin\n\nContainers:\n- sample-container", self::detailOf($cmd),
            'the message carries the same bulleted sections a check builds');
        T::ok(str_contains($cmd, '-s ' . escapeshellarg('3U: Updates Available (test)')),
            'the subject carries the test marker: ' . $cmd);
    }

    /** The exit code of the notify script is what the UI reports, unembellished. */
    public static function testTestNotificationReportsTheExitCode(): void {
        $bad = self::notify(self::log(), 127);
        T::eq(['sent' => false, 'exitCode' => 127], $bad->test(),
            'a missing notify script (exit 127) is reported as NOT sent');

        $ok = self::notify(self::log(), 0);
        T::eq(['sent' => true, 'exitCode' => 0], $ok->test(), 'exit 0 is reported as sent');
    }

    /**
     * Every 3U notice shares ONE event and carries NO single ticket: the OS
     * `-x` dedupes per boot (the ticket file lives in /tmp until a reboot), so
     * a scheduled check produced one notice per event per boot and silence
     * afterwards. The event is the grouping label in the notification list;
     * the dedupe is 3U's own, on the notice's content.
     */
    public static function testSummaryNoticesShareOneEventWithoutTickets(): void {
        $log = self::log();
        $notify = self::notify($log);

        $notify->updatesFound([['id' => 'p1', 'name' => 'p1'], ['id' => 'p2', 'name' => 'p2']],
                             [['id' => 'c1', 'name' => 'c1']]);
        $notify->autoUpdated([['id' => 'p1', 'name' => 'p1', 'from' => '1.0', 'to' => '1.1', 'ok' => true]]);
        $notify->failure(['plugin update failed']);

        T::eq(3, count($log->cmds), 'one command per enabled event');
        $events = [];
        foreach (['updates-found', 'auto-updated', 'failure'] as $i => $kind) {
            $cmd = $log->cmds[$i];
            T::ok(preg_match('/\s-x(\s|$)/', $cmd) !== 1,
                "$kind carries no single-ticket flag: $cmd");
            $events[$kind] = self::eventOf($cmd);
        }
        T::eq(['Unraid Update Utility'], array_values(array_unique($events)),
            'all three summaries carry the same event: ' . implode(' | ', $events));
        T::ok(str_contains($log->cmds[0], escapeshellarg('3 updates available (2 plugins, 1 container)')),
            'the count line rides the description: ' . $log->cmds[0]);
        T::ok(str_contains($log->cmds[2], '-i ' . escapeshellarg('warning 5')),
            'failure is sent as warning importance: ' . $log->cmds[2]);
    }

    /**
     * A notice is a SNAPSHOT OF NET NEW updates, never a repeat of everything
     * still pending: an update 3U has already named is not news again, and a
     * notice that lands because one item appeared carries that item alone.
     * The ledger is keyed on the upstream identity, so a newer release of an
     * item already named (a bumped version, or a tag rebuilt under the same
     * version) is news.
     */
    public static function testTheNoticeNamesOnlyNetNewUpdates(): void {
        $dir = threeu_tmpdir('notify2');
        $log = self::log();
        $notify = self::notify($log, 0, null, $dir);

        T::ok($notify->updatesFound([self::row('p1', '1.0', 'd1')], []) === 0, 'the first notice is sent');
        T::eq(1, count($log->cmds), 'one command');
        T::eq("Plugins:\n- p1", self::detailOf($log->cmds[0]), 'and names the item');

        T::eq(-1, $notify->updatesFound([self::row('p1', '1.0', 'd1')], []),
            'the same update is never announced twice');
        T::eq(1, count($log->cmds), 'and runs no command');

        T::ok($notify->updatesFound([self::row('p1', '1.0', 'd1'), self::row('p2', '1.0', 'd2')], []) === 0,
            'a newly available item is news');
        T::eq("Plugins:\n- p2", self::detailOf($log->cmds[1]),
            'and the notice carries the NET NEW item only, not the one already announced');
        T::eq('1 update available (1 plugin, 0 containers)', self::descriptionOf($log->cmds[1]),
            'the count describes what the notice carries, not the pending total');

        T::ok($notify->updatesFound([self::row('p1', '1.1', 'd1b'), self::row('p2', '1.0', 'd2')], []) === 0,
            'a bumped upstream version is a different update, and news');
        T::eq("Plugins:\n- p1", self::detailOf($log->cmds[2]), 'and only that item is named');
        T::ok($notify->updatesFound([self::row('p1', '1.1', 'd1b'), self::row('p2', '1.0', 'd2b')], []) === 0,
            'a tag rebuilt under the same version is a different update, and news');

        /* the ledger survives a new instance on the same flash dir (the next
           run, or the next boot), so a schedule cannot re-announce a set */
        $log2 = self::log();
        $again = self::notify($log2, 0, null, $dir);
        T::eq(-1, $again->updatesFound([self::row('p1', '1.1', 'd1b'), self::row('p2', '1.0', 'd2b')], []),
            'a fresh instance reads the stored ledger and stays silent');
        T::eq([], $log2->cmds, 'nothing was executed by the second instance');

        /* an item that leaves the offered set leaves the ledger, so the file
           stays the size of the offered set and a returning item is news */
        T::eq(-1, $again->updatesFound([self::row('p1', '1.1', 'd1b')], []),
            'the set shrinking sends nothing');
        T::ok($again->updatesFound([self::row('p1', '1.1', 'd1b'), self::row('p2', '1.0', 'd2b')], []) === 0,
            'an item that returns after a gap is news again');
    }

    /** A failed send must leave the items NEW: the ledger advances only on a
     *  notice that landed, or the run would swallow an update it never told
     *  the reader about. */
    public static function testAFailedSendLeavesTheUpdatesNew(): void {
        $dir = threeu_tmpdir('notify4');
        $bad = self::notify(self::log(), 1, null, $dir);
        T::eq(1, $bad->updatesFound([self::row('p1', '1.0', 'd1')], []),
            'the failed send reports its own exit code');
        $good = self::notify(self::log(), 0, null, $dir);
        T::eq(0, $good->updatesFound([self::row('p1', '1.0', 'd1')], []),
            'the next run announces the same update again');
    }

    /** The failure notice keeps its content-addressed dedupe: the same error
     *  set is not news, a changed one is. */
    /** The notify script names a ticketless record by its send second and drops a
     *  second one of the same event in that second: back-to-back notices
     *  (an auto-update, then the failure of the same run) never share a second. */
    public static function testBackToBackNoticesNeverShareASecond(): void {
        $seconds = [];
        $n = new Notify(self::settings(), self::SCRIPT, function (string $cmd) use (&$seconds): int {
            $seconds[] = time();
            return 0;
        }, ['stateDir' => threeu_tmpdir('notify-sec')]);
        $n->send('3U: Auto-update', 'Auto-updated 1 item', '', 'normal', false);
        $n->send('3U: Failure', '3U check failure: x', '', 'warning', false);
        T::eq(2, count(array_unique($seconds)), 'each notice has a second of its own');
    }

    public static function testFailureDedupesOnTheErrorSet(): void {
        $dir = threeu_tmpdir('notify5');
        $fail = self::notify(self::log(), 0, null, $dir);
        T::ok($fail->failure(['boom']) === 0, 'a new failure set notifies');
        T::eq(-1, $fail->failure(['boom']), 'the same failure set stays silent');
        T::ok($fail->failure(['boom', 'bang']) === 0, 'a changed failure set notifies');
    }

    /** A clean run in between makes the same failure news again: the dedupe
     *  stops a standing failure repeating, not a failure that came back. */
    public static function testAFailureAfterACleanRunNotifiesAgain(): void {
        $dir = threeu_tmpdir('notify5b');
        $log = self::log();
        T::eq(0, self::notify($log, 0, null, $dir)->failure(['network down']), 'the first failure notifies');
        T::eq(-1, self::notify($log, 0, null, $dir)->failure(['network down']), 'a standing failure stays silent');
        self::notify($log, 0, null, $dir)->failureCleared();
        T::eq(0, self::notify($log, 0, null, $dir)->failure(['network down']),
            'the same failure after a clean run notifies again');
        T::eq(2, count($log->cmds), 'two notices in all');
        threeu_rrmdir($dir);
    }

    /** The one switch gates every event. */
    public static function testTheUnifiedSwitchGatesEveryEvent(): void {
        $log = self::log();
        $notify = self::notify($log, 0, self::settings(['enabled' => false]));

        T::eq(-1, $notify->failure(['boom']), 'a switched-off notify.run answers -1 for a failure');
        T::eq(-1, $notify->updatesFound([['id' => 'a.plg']], [['id' => 'c1']]), 'and for updates found');
        T::eq(-1, $notify->autoUpdated(['a']), 'and for auto-updated items');
        T::eq([], $log->cmds, 'nothing was executed');
    }

    /** The bitmask in settings is the delivery override the OS receives. */
    public static function testBitmaskOverride(): void {
        $log = self::log();
        $notify = self::notify($log, 0, self::settings(['bitmask' => 0]));

        $notify->test();
        T::ok(str_contains($log->cmds[0], '-i ' . escapeshellarg('normal 0')),
            'a zero bitmask is passed through as the override: ' . $log->cmds[0]);
    }

    /** The body lists each item as a bullet, one section per type. */
    public static function testTheBodyIsBulletedAndSplitByType(): void {
        $log = self::log();
        $n = self::notify($log, 0);
        $code = $n->updatesFound(
            [['id' => 'zz1.plg', 'name' => 'Alpha'], ['id' => 'zz2.plg', 'name' => 'Beta']],
            [['id' => 'zz3', 'name' => 'charlie']]);
        T::eq(0, $code, 'the notice was sent');
        $detail = self::detailOf($log->cmds[0]);
        T::eq("Plugins:\n- Alpha\n- Beta\n\nContainers:\n- charlie", $detail,
            'two sections, one bullet per item, a blank line between them');

        $log2 = self::log();
        $n2 = self::notify($log2, 0);
        $n2->autoUpdated([
            ['ok' => true, 'type' => 'plugin', 'id' => 'zz4.plg', 'name' => 'Alpha', 'from' => '1.0', 'to' => '1.1'],
            ['ok' => true, 'type' => 'container', 'id' => 'zz5', 'name' => 'charlie', 'from' => '2.0', 'to' => '2.1'],
        ]);
        $detail2 = self::detailOf($log2->cmds[0]);
        T::eq("Plugins:\n- Alpha\n\nContainers:\n- charlie", $detail2,
            'an auto-update notice bullets each item under its own section');
    }

    /**
     * A plugin bullet carries the row's UI title, never the dot-notation
     * manifest name the state holds. The title is the same ladder the webGUI
     * row climbs (Inventory::pluginDisplayName): the installed README's
     * heading first ("CA Mover Tuning"), else the manifest name re-spaced
     * ("Ca Mover Tuning"). Container names pass through untouched.
     */
    public static function testPluginBulletsCarryTheUiTitle(): void {
        $docroot = threeu_tmpdir('notify-titles');
        @mkdir($docroot . '/plugins/ca.mover.tuning', 0777, true);
        file_put_contents($docroot . '/plugins/ca.mover.tuning/README.md',
            "####CA Mover Tuning###\nA simple plugin to fine-tune the mover\n");

        $log = self::log();
        $n = self::notify($log, 0, null, null, ['docroot' => $docroot]);
        $n->updatesFound(
            [['id' => 'ca.mover.tuning.plg', 'name' => 'ca.mover.tuning'],
             ['id' => 'no.readme.plg', 'name' => 'no.readme']],
            [['id' => 'grafana', 'name' => 'grafana']]);
        T::eq("Plugins:\n- CA Mover Tuning\n- No Readme\n\nContainers:\n- grafana",
            self::detailOf($log->cmds[0]),
            'the bullet shows the README title, else the re-spaced manifest name, never dot notation');

        $log2 = self::log();
        $n2 = self::notify($log2, 0, null, null, ['docroot' => $docroot]);
        $n2->autoUpdated([
            ['ok' => true, 'type' => 'plugin', 'id' => 'ca.mover.tuning.plg', 'name' => 'ca.mover.tuning'],
            ['ok' => true, 'type' => 'container', 'id' => 'grafana', 'name' => 'grafana'],
        ]);
        T::eq("Plugins:\n- CA Mover Tuning\n\nContainers:\n- grafana", self::detailOf($log2->cmds[0]),
            'the auto-update notice titles its plugin bullets the same way');
        threeu_rrmdir($docroot);
    }

    /** The -d value of a built command: what the browser notification shows. */
    /**
     * The first-install notice leads with what 3U now does; other update tools
     * are an optional note under it, and only when one is on.
     */
    public static function testTheInstalledNotice(): void {
        $log = self::log();
        $n = self::notify($log, 0, ['notify' => ['enabled' => false, 'bitmask' => 5]]);
        T::eq(0, $n->installed([]), 'sent even with notify off: nobody has chosen that switch yet');
        T::ok(str_contains($log->cmds[0], '-s ' . escapeshellarg('3U: Installed')), 'the subject is about 3U');
        T::eq(Notify::INSTALLED, self::descriptionOf($log->cmds[0]), 'the description says what 3U now does');
        T::ok(!str_contains($log->cmds[0], ' -m '), 'no other tool on: no message');

        $n->installed([['name' => "Unraid's plugin update check", 'action' => 'Never check'],
                       ['name' => 'Appdata Backup', 'action' => 'Update after backup: No']]);
        T::eq(Notify::INSTALLED, self::descriptionOf($log->cmds[1]), 'the headline stays 3U');
        // the message holds apostrophes, which escapeshellarg writes as '\''
        preg_match("/ -m '(.*)' -i /s", $log->cmds[1], $m);
        $detail = str_replace("'\\''", "'", $m[1] ?? '');
        T::ok(str_starts_with($detail, "Optional: 3U covers what these do on this server, so you can turn them off:\n"
            . "- Unraid's plugin update check: Never check\n- Appdata Backup: Update after backup: No"),
            'the other tools are an optional note, one bullet each with the setting');
        T::ok(str_contains($detail, 'Why: ' . Notify::OTHERS_WHY), 'then the reason');
        T::ok(str_contains($log->cmds[1], "-i 'normal "), 'a normal notice, not a warning');
    }

    private static function descriptionOf(string $cmd): string {
        preg_match("/-d '([^']*)'/s", $cmd, $m);
        return $m[1] ?? '';
    }

    /**
     * The notice carries the item list ONCE. The notify script hands every
     * agent "$DESCRIPTION\n$CONTENT" and writes both fields into the archive
     * record, so a list in both printed the same names twice in one notice.
     * The subject is a fixed label, the description carries the counts, and
     * the bulleted message is the only place an item name appears.
     */
    public static function testTheItemListTravelsOnce(): void {
        $log = self::log();
        $n = self::notify($log, 0);
        $n->updatesFound(
            [['id' => 'zz1.plg', 'name' => 'Alpha'], ['id' => 'zz2.plg', 'name' => 'Beta']],
            [['id' => 'zz3', 'name' => 'charlie']]);
        T::ok(str_contains($log->cmds[0], '-s ' . escapeshellarg('3U: Updates Available')),
            'the subject is the fixed label: ' . $log->cmds[0]);
        $desc = self::descriptionOf($log->cmds[0]);
        T::eq('3 updates available (2 plugins, 1 container)', $desc,
            'the description carries the counts');
        T::ok(!str_contains($desc, 'Alpha') && !str_contains($desc, 'charlie'),
            'the description does not name the items: ' . $desc);
        T::ok(!str_contains($desc, "\n"),
            'the description is ONE line: the notify record is an INI file read line by line');
        T::eq("Plugins:\n- Alpha\n- Beta\n\nContainers:\n- charlie", self::detailOf($log->cmds[0]),
            'the message carries the whole list, as bullets');

        $log2 = self::log();
        $n2 = self::notify($log2, 0);
        $n2->autoUpdated([
            ['ok' => true, 'type' => 'plugin', 'id' => 'zz4.plg', 'name' => 'Alpha', 'from' => '1.0', 'to' => '1.1'],
            ['ok' => true, 'type' => 'container', 'id' => 'zz5', 'name' => 'charlie', 'from' => '2.0', 'to' => '2.1'],
        ]);
        T::ok(str_contains($log2->cmds[0], '-s ' . escapeshellarg('3U: Auto-update')),
            'the auto notice subject is the fixed label: ' . $log2->cmds[0]);
        T::eq('Auto-updated 2 items', self::descriptionOf($log2->cmds[0]),
            'the description carries the count');
        T::eq("Plugins:\n- Alpha\n\nContainers:\n- charlie", self::detailOf($log2->cmds[0]),
            'and the bulleted body names each item once');

        $log3 = self::log();
        $n3 = self::notify($log3, 0);
        $n3->failure(['plugin update failed']);
        T::ok(str_contains($log3->cmds[0], '-s ' . escapeshellarg('3U: Failure')),
            'the failure subject is the fixed label: ' . $log3->cmds[0]);
        T::eq('plugin update failed', self::descriptionOf($log3->cmds[0]),
            'one failure is the description');
        T::ok(!str_contains($log3->cmds[0], ' -m '), 'and no message repeats it');

        $log4 = self::log();
        self::notify($log4, 0)->failure(['plex: pull failed', 'bazarr: pull failed']);
        T::eq('2 failures', self::descriptionOf($log4->cmds[0]), 'several failures are counted');
        T::eq("- plex: pull failed\n- bazarr: pull failed", self::detailOf($log4->cmds[0]),
            'and the message names each one once');
    }

    /**
     * A notice names its items and carries NO version text: the reader acts on
     * "which container", and the from→to pair is clutter in a toast. The
     * versions stay on the row in the UI. Applies to both notices and to every
     * field of the call (subject, description, message).
     */
    public static function testNoticesCarryItemNamesAndNoVersionText(): void {
        $log = self::log();
        $n = self::notify($log, 0);
        $n->updatesFound([['id' => 'zz1.plg', 'name' => 'Alpha']], [['id' => 'zz3', 'name' => 'charlie']]);
        $n->autoUpdated([
            ['ok' => true, 'type' => 'plugin', 'id' => 'zz4.plg', 'name' => 'Alpha', 'from' => '2026.10.01', 'to' => '2026.11.01'],
            ['ok' => true, 'type' => 'container', 'id' => 'zz5', 'name' => 'charlie', 'from' => '2.0', 'to' => '2.1'],
        ]);
        T::eq(2, count($log->cmds), 'both notices were built');
        foreach ($log->cmds as $i => $cmd) {
            $label = $i === 0 ? 'updates-found' : 'auto-updated';
            T::ok(!str_contains($cmd, "\u{2192}"), "$label carries no arrow: $cmd");
            foreach (['1.0', '1.1', '2.0', '2.1', '2026.10.01', '2026.11.01'] as $v) {
                T::ok(!str_contains($cmd, $v), "$label carries no version text ($v): $cmd");
            }
            T::ok(str_contains($cmd, 'Alpha') && str_contains($cmd, 'charlie'),
                "$label names every item: $cmd");
        }
    }

    /**
     * The auto-updated dedupe signature tracks each item's target release (the
     * same rule updatesFound applies): the same item updated to a NEW release
     * is news, while a rerun reporting the same release again stays silent.
     * The release only keys the signature; the text never names it.
     */
    public static function testAutoUpdatedDedupesOnTheRelease(): void {
        $dir = threeu_tmpdir('notify3');
        $log = self::log();
        $n = self::notify($log, 0, null, $dir);

        T::eq(0, $n->autoUpdated([['ok' => true, 'type' => 'container', 'id' => 'c1', 'name' => 'charlie', 'from' => '1.0', 'to' => '1.1']]),
            'the first auto notice is sent');
        T::eq(-1, $n->autoUpdated([['ok' => true, 'type' => 'container', 'id' => 'c1', 'name' => 'charlie', 'from' => '1.0', 'to' => '1.1']]),
            'the same release reported again stays silent');
        T::eq(0, $n->autoUpdated([['ok' => true, 'type' => 'container', 'id' => 'c1', 'name' => 'charlie', 'from' => '1.1', 'to' => '1.2']]),
            'the same item updated to a newer release notifies again');
        T::eq(0, $n->autoUpdated([['ok' => true, 'type' => 'container', 'id' => 'c1', 'name' => 'charlie', 'to' => '1.2', 'digest' => 'sha256:b']]),
            'a rebuild under the same label (new digest) notifies again');
        T::eq(3, count($log->cmds), 'one command per notice sent');
        T::ok(!str_contains($log->cmds[1], '1.2') && !str_contains($log->cmds[2], 'sha256'),
            'the notice text names neither the release nor the digest');
        T::eq(0, $n->autoUpdated([
            ['ok' => true, 'type' => 'container', 'id' => 'c1', 'name' => 'charlie', 'from' => '1.1', 'to' => '1.2'],
            ['ok' => true, 'type' => 'container', 'id' => 'c2', 'name' => 'delta', 'from' => '1.0', 'to' => '1.1'],
        ]), 'a changed item set notifies again');
    }

    /** A container-only set opens the body with the containers: no empty heading. */
    public static function testTheBodyOmitsAnEmptySection(): void {
        $log = self::log();
        $n = self::notify($log, 0);
        $n->updatesFound([], [['id' => 'zz3', 'name' => 'charlie']]);
        T::eq("Containers:\n- charlie", self::detailOf($log->cmds[0]),
            'no "Plugins:" heading when no plugin is in the set');
        T::ok(!str_contains(self::descriptionOf($log->cmds[0]), 'charlie'),
            'and the item name appears in the message only');
    }

    /**
     * The subject counts agree in number: one item is "1 update", "1 plugin",
     * "1 container", "1 item", never "1 plugins". The counts lead the subject,
     * so a wrong plural is the first thing the reader sees.
     */
    public static function testSubjectsPluraliseTheCounts(): void {
        $log = self::log();
        $n = self::notify($log, 0);
        $n->updatesFound([['id' => 'zz1.plg', 'name' => 'Alpha']], [['id' => 'zz3', 'name' => 'charlie']]);
        T::ok(str_contains($log->cmds[0], escapeshellarg('2 updates available (1 plugin, 1 container)')),
            'one of each: "1 plugin, 1 container": ' . $log->cmds[0]);

        $log2 = self::log();
        $n2 = self::notify($log2, 0);
        $n2->updatesFound([], [['id' => 'zz3', 'name' => 'charlie']]);
        T::ok(str_contains($log2->cmds[0], escapeshellarg('1 update available (0 plugins, 1 container)')),
            'a single update reads "1 update": ' . $log2->cmds[0]);

        $log3 = self::log();
        $n3 = self::notify($log3, 0);
        $n3->autoUpdated([['ok' => true, 'type' => 'container', 'id' => 'zz5', 'name' => 'charlie']]);
        T::ok(str_contains($log3->cmds[0], escapeshellarg('Auto-updated 1 item')),
            'one auto-updated item reads "1 item": ' . $log3->cmds[0]);
    }

    /** A broken token is one warning notice per token state, retried after a failed send. */
    public static function testTokenBrokenNotifiesOncePerToken(): void {
        $log = self::log();
        $dir = threeu_tmpdir('notify-token');
        $fp = Notify::tokenPrint('TESTTOKEN0123');
        T::eq(12, strlen($fp), 'the token fingerprint is 12 hex digits');
        T::ok(!str_contains($fp, 'TESTTOKEN0123'), 'and never holds the token');

        $n = self::notify($log, 0, null, $dir);
        T::eq(0, $n->tokenBroken('github', $fp), 'a broken token sends');
        self::assertShape($log->cmds[0], '3U: API Token Rejected', 'warning 5');
        T::ok(str_contains($log->cmds[0], 'GitHub rejected the saved API token (HTTP 401)'), 'it names the service and the cause');
        T::ok(!str_contains($log->cmds[0], 'TESTTOKEN0123'), 'and never the token');

        $again = self::notify($log, 0, null, $dir);
        T::eq(-1, $again->tokenBroken('github', $fp), 'the same broken token does not notify again');
        T::eq(1, count($log->cmds), 'one send so far');
        T::eq(0, $again->tokenBroken('dockerhub', Notify::tokenPrint('DOCKERTOKEN')), 'Docker Hub has its own notice');
        T::ok(str_contains($log->cmds[1], 'Docker Hub rejected the saved API token (HTTP 401)'), 'naming Docker Hub');
        $again->tokenOk('github');
        T::eq(0, $again->tokenBroken('github', $fp), 'once the token works, a later break is news again');

        $log2 = self::log();
        $dir2 = threeu_tmpdir('notify-token-fail');
        $failing = self::notify($log2, 1, null, $dir2);
        T::eq(1, $failing->tokenBroken('github', $fp), 'a failed send reports its code');
        $retry = self::notify($log2, 0, null, $dir2);
        T::eq(0, $retry->tokenBroken('github', $fp), 'and the next check tries again');

        $log3 = self::log();
        $off = self::notify($log3, 0, self::settings(['enabled' => false]));
        T::eq(-1, $off->tokenBroken('github', $fp), 'disabled notifications stay silent');
        T::eq(0, count($log3->cmds), 'and run no command');
        threeu_rrmdir($dir);
        threeu_rrmdir($dir2);
    }
}
