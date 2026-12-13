# Configuration

Settings live in `/boot/config/plugins/3u/settings.json` and are edited from the
**Settings** tab. The defaults ship in
`/usr/local/emhttp/plugins/3u/default-settings.json` and are copied to flash on
first install. Changes take effect at the next check.

## Keys

Saved values are merged over the defaults: a value or list replaces the
default, an object merges into it.

| Key                        | Type    | Default     | Meaning                                                         |
| -------------------------- | ------- | ----------- | --------------------------------------------------------------- |
| `version`                  | integer | `1`         | Schema version                                                  |
| `plugins.ignored`          | list    | `[]`        | Plugin ids 3U never updates                                     |
| `containers.ignored`       | list    | `[]`        | Container names 3U never updates                                |
| `schedule.preset`          | string  | `daily`     | `hourly`, `daily`, `weekly`, `monthly`, or `custom`             |
| `schedule.cron`            | string  | `0 3 * * *` | The cron line; used when the preset is `custom`                 |
| `autoUpdate.plugins`       | boolean | `true`      | Auto-update plugins after a scheduled check                     |
| `autoUpdate.containers`    | boolean | `true`      | Auto-update containers after a scheduled check                  |
| `autoUpdate.skipMajor`     | boolean | `false`     | Never auto-update to a new semver major version                 |
| `notify.enabled`           | boolean | `false`     | Send notifications (all kinds)                                  |
| `notify.bitmask`           | integer | `5`         | Delivery: 1 browser, 2 email, 4 agents                          |
| `releaseAge.pluginMinDays` | integer | `0`         | Minimum plugin release age before auto-update; `0` turns it off |
| `releaseAge.imageMinDays`  | integer | `0`         | Minimum image release age before auto-update; `0` turns it off  |
| `github.token`             | string  | `""`        | Optional GitHub token for release notes                         |

Unknown top-level keys are kept, with a warning.

## Validation

The whole object is validated before it is written. A failed save leaves the
file unchanged and returns an error for each bad field.

| Field                            | Rule                                        |
| -------------------------------- | ------------------------------------------- |
| `version`                        | `1`                                         |
| `*.ignored`                      | Ids matching `^[A-Za-z0-9][A-Za-z0-9._-]*$` |
| `schedule.preset`                | One of the five presets                     |
| `schedule.cron`                  | A valid five-field cron expression          |
| `autoUpdate.*`, `notify.enabled` | Boolean                                     |
| `notify.bitmask`                 | Integer 0 to 7                              |
| `releaseAge.*`                   | Integer 0 to 365                            |
| `github.token`                   | String (no other `github` keys)             |

## Schedule

| Preset    | Cron            |
| --------- | --------------- |
| `hourly`  | `0 * * * *`     |
| `daily`   | `0 3 * * *`     |
| `weekly`  | `0 3 * * 0`     |
| `monthly` | `0 3 1 * *`     |
| `custom`  | `schedule.cron` |

Custom expressions are standard five-field cron (minute, hour, day of month,
month, day of week) with lists, ranges, steps, and month or day names:

```cron
0 4 * * 1-5        weekdays at 04:00
30 2 1 * *         the 1st of every month at 02:30
*/15 * * * *       every 15 minutes
```

The cron boxes appear only for `custom`, and the page describes the schedule in
plain English (`Every day at 06:00`). Saving rewrites
`/boot/config/plugins/3u/3u.cron`, which runs `3u check --auto`, and runs
`/usr/local/sbin/update_cron`.

## Run after Appdata Backup

Appdata Backup can update a container right after backing it up, but without
3U's minimum release age, major-version hold, or update checks. 3U on its own
schedule keeps those, but updates with no backup in front. **Run after Appdata
Backup** joins the two: 3U's check and automatic updates run after each
successful Appdata Backup run instead of on 3U's schedule, and never after a
failed one.

Turning it on in **Settings** does three things:

1. 3U's cron line no longer runs the check. **Frequency** keeps its value and
   says "Run by Appdata Backup"; at that time 3U only checks that Appdata Backup
   still runs its hook (`3u ab-hook guard`). If it no longer does, 3U goes back
   to the schedule and runs the check that was due right away.
2. Appdata Backup's **Post-run script** (`postRunScript` in
   `/boot/config/plugins/appdata.backup/config.json`) is set to 3U's hook,
   `/usr/local/emhttp/plugins/3u/scripts/ab-post-run`. Appdata Backup runs it as
   `ab-post-run post-run <destination> <true|false>`; on `true` it runs
   `3u check --auto`. It always exits 0 to Appdata Backup and logs 3U's own
   exit code to syslog (2 busy, 3 some updates failed, 4 Docker or the network
   down), so 3U's outcome is never reported as a backup problem.
3. Appdata Backup's own **Update containers after backup?** is set to **No**
   wherever it says **Yes**: its default, each container, and the same on its
   extra schedule. 3U keeps the values it changed in
   `/boot/config/plugins/3u/appdata-backup.json`.

Turning it off puts all three back: the check runs on the saved schedule again,
the post-run script is cleared while it still holds 3U's path, and each update
value comes back where it still says what 3U set. A value you changed in the
meantime stays as you set it.

3U changes Appdata Backup's settings only when it is safe to:

- **Your own post-run script** is never replaced. To run both, end your script
  with `/usr/local/emhttp/plugins/3u/scripts/ab-post-run "$@"`.
- **While a backup runs** (`/tmp/appdata.backup/running`), nothing is changed.
- **Before Appdata Backup has saved its settings once**, or when its
  `config.json` can't be read, nothing is changed.
- The write replaces the file through a temporary file beside it, keeps its
  mode and owner, and is read back.

Nothing stops silently. When Appdata Backup is removed, or its post-run script
is cleared or replaced while this is on, 3U turns it off, runs on its saved
schedule again, and sends one notification. For a day after, the 3U Settings
page says so and why. It notices at Appdata Backup's removal (a plugin manager
post-hook), on the next 3U Settings page load, at boot, and at the saved
schedule's time; at that time it also runs the check that was due. Removing 3U
turns it off first.

Without Appdata Backup, the setting says it is not available and 3U works as
before.

Containers that Appdata Backup skips or leaves out of a run are still updated by
3U after that run, as on its schedule; ignore them in 3U to hold them.

Not covered: Appdata Backup's extra schedule when it uses its own scripts and
already has its own post-run script (3U fills it only when it is empty; the page
says when it isn't); the beta edition of Appdata Backup. If Appdata Backup's
settings page is open while you turn this on, reload it before saving there, or
its form writes the old values back (3U then notices and turns itself off). If
3U's files are missing while the setting is on, for example after a failed
plugin install at boot, Appdata Backup logs an error that the post-run script
does not exist after each backup, and sends an error notification unless its
notifications are off. The backup itself still completes and is not marked
failed; reinstalling 3U picks up where it left off.

The same from a shell: `3u ab-hook on`, `3u ab-hook off`, `3u ab-hook status`.

## Ignoring items

Every plugin and container is tracked. To exclude one, use the ignore action on
its row; the same action un-ignores it. The **Ignored** view lists them. An
ignored item:

- is never flagged and never auto-updated;
- is skipped by `3u update-all` unless named with `--only` (the **Update
  selected** buttons do this, after asking);
- still shows its versions, its age, and `update available`.

## Release age

The minimum release age delays **automatic** updates only. A held update is
still listed, notified, and can be applied by hand; its row shows `pending`.

Plugins and images have separate limits. The age is the release's publish date:
the date in a plugin's CalVer version, or a container image's build date. An
update with no known date is never held.

## Major versions

With `autoUpdate.skipMajor` on (**Skip major versions** in Settings), the
automatic phase leaves a new major version for you: `1.9.4` to `2.0.0` waits,
`1.9.4` to `1.10.0` doesn't. Like the release age, it holds **automatic**
updates only: the update is still listed, notified, and can be applied by hand.
Every major version update shows the teal `major` pill, held or not, whatever
its age; only `pending` depends on the release age, and a young major release
shows both.

Only dotted semantic versions count (`v3.1.0` to `v4.0.0` included). CalVer,
bare build numbers such as `4521`, and rows whose installed version is unnamed
are never held.

## GitHub token

GitHub is used for release notes only; versions come from image registries.
Release notes from Codeberg need no token: Codeberg allows 2,000 requests every
10 minutes, and the GitHub token is never sent there.
Anonymous access allows about 60 requests an hour, and a token about 5,000. A
check makes one request per repository with an update. Hitting the limit only
hides release notes.

The token is sent only to `api.github.com`, as `Authorization: Bearer`, and is
never logged, notified, or stored outside `settings.json`. The field is
write-only: leave it empty to keep the saved token, type a new one to replace
it, or tick **Remove the saved token**.

## Automatic updates

With `autoUpdate.plugins` or `autoUpdate.containers` on, each scheduled check
applies updates that are flagged, `actionable`, and not held, plugins first.

## Notifications

`notify.enabled` gates every notice and is off on a fresh install. All notices
use the event `Unraid Update Utility`, link to `/ThreeU`, and name items without
versions.

| Notice            | Subject                 | Description                                                     | Message                                                      |
| ----------------- | ----------------------- | --------------------------------------------------------------- | ------------------------------------------------------------ |
| Updates found     | `3U: Updates Available` | Counts, e.g. `3 updates available (2 plugins, 1 container)`     | One bullet per new item, grouped into Plugins and Containers |
| Automatic updates | `3U: Auto-update`       | `Auto-updated N items`                                          | The same list                                                |
| Failure           | `3U: Failure`           | The error, or the count                                         | One bullet per error when there are several                  |
| Installed         | `3U: Installed`         | What 3U does; sent once on first install, even with notices off | The other update tools that are on, and how to turn each off |

A scheduled run sends them in that order: updates found, automatic updates,
then failures.

**No repeats.** 3U doesn't use the notify script's per-boot `-x` ticket, which
would silence every notice after the first until a reboot. Instead:
- **Updates found:** only items not announced before, tracked in
  `announced.json` by version and digest. A newer release of an item counts as
  new.
- **Automatic updates and failures:** sent only when the set of items changes.

The **Settings** test button sends a sample updates notice
(`3U: Updates Available (test)`) every time.

## Community Applications warning

3U shows a banner it won't let you dismiss when one of its auto-update
switches is on and Community Applications Auto Update is installed and enabled.
Both would update the same items. Turn one off; 3U never changes CA's settings.

## Editing from a shell

Edit `/boot/config/plugins/3u/settings.json`, then run
`/usr/local/emhttp/plugins/3u/scripts/3u cron` to apply the schedule. A broken
file falls back to the defaults with a warning on the page.
