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
| `schedule.preset`          | string  | `daily`     | `hourly`, `daily`, `weekly`, `monthly`, `custom`, or `off`      |
| `schedule.cron`            | string  | `0 3 * * *` | The cron line; used when the preset is `custom`                 |
| `autoUpdate.plugins`       | boolean | `true`      | Auto-update plugins after a scheduled check                     |
| `autoUpdate.containers`    | boolean | `true`      | Auto-update containers after a scheduled check                  |
| `autoUpdate.skipMajor`     | boolean | `false`     | Never auto-update to a new semver major version                 |
| `notify.enabled`           | boolean | `false`     | Send notifications (all kinds)                                  |
| `notify.bitmask`           | integer | `5`         | Delivery: 1 browser, 2 email, 4 agents                          |
| `releaseAge.pluginMinDays` | integer | `0`         | Minimum plugin release age before auto-update; `0` turns it off |
| `releaseAge.imageMinDays`  | integer | `0`         | Minimum image release age before auto-update; `0` turns it off  |
| `github.token`             | string  | `""`        | Optional GitHub token for release notes                         |
| `github.remindPercent`     | integer | `10`        | Remind when this share of the token's lifetime is left          |
| `dockerhub.username`       | string  | `""`        | Docker Hub username the token belongs to                        |
| `dockerhub.token`          | string  | `""`        | Optional Docker Hub token for registry pulls                    |

Unknown top-level keys are kept, with a warning.

## Validation

The whole object is validated before it is written. A failed save leaves the
file unchanged and returns an error for each bad field.

| Field                                                   | Rule                                                             |
| ------------------------------------------------------- | ---------------------------------------------------------------- |
| `version`                                               | `1`                                                              |
| `*.ignored`                                             | Ids matching `^[A-Za-z0-9][A-Za-z0-9._-]*$`                      |
| `schedule.preset`                                       | One of the six presets                                           |
| `schedule.cron`                                         | A valid five-field cron expression                               |
| `autoUpdate.*`, `notify.enabled`                        | Boolean                                                          |
| `notify.bitmask`                                        | Integer 0 to 7                                                   |
| `releaseAge.*`                                          | Integer 0 to 365                                                 |
| `github.token`, `dockerhub.token`, `dockerhub.username` | String (no other keys in its section but `github.remindPercent`) |
| `github.remindPercent`                                  | Integer 1 to 50                                                  |

## Schedule

| Preset    | Cron            |
| --------- | --------------- |
| `hourly`  | `0 * * * *`     |
| `daily`   | `0 3 * * *`     |
| `weekly`  | `0 3 * * 0`     |
| `monthly` | `0 3 1 * *`     |
| `custom`  | `schedule.cron` |
| `off`     | no cron line    |

Custom expressions are standard five-field cron (minute, hour, day of month,
month, day of week) with lists, ranges, steps, and month or day names:

```cron
0 4 * * 1-5        weekdays at 04:00
30 2 1 * *         the 1st of every month at 02:30
*/15 * * * *       every 15 minutes
```

The cron boxes appear only for `custom`, and the page describes the schedule in
plain English (`Every day at 06:00`). Choosing `off` installs no cron line at
all and hides the schedule row. Saving rewrites
`/boot/config/plugins/3u/3u.cron`, which runs `3u check --auto`, and runs
`/usr/local/sbin/update_cron`.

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

With `autoUpdate.skipMajor` on (**Exclude major versions** in Settings), the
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

The token needs no permissions: release notes are public, and every token can
read public repositories. For a fine-grained token, leave repository access and
permissions at their defaults; for a classic token, tick no scopes. `public_repo`
is not needed and grants write access to your public repositories. The link in
Settings opens GitHub's new-token page with the name, a description and a
366-day expiry filled in.

When you save a new token, 3U asks GitHub's `/rate_limit` endpoint about it at
once (that request costs no rate limit) and shows the answer under the field:
whether it works, its hourly limit, when it expires, and any classic scope 3U
does not need. The settings are saved even when GitHub cannot be reached; each
check asks again. The answer is kept in `github-token.json` beside the other
state files, which names the token only by the first 12 hex digits of its
SHA-256.

Tokens expire: 30 days unless you pick another length. Keep an expiry even on a
token with no permissions. The token is stored in plain text on the flash
device and flash backups (Unraid Connect's too) copy it; whoever holds it uses
GitHub's API as you, on your 5,000-an-hour limit; an expiry makes a forgotten
copy stop working by itself.

**GitHub token reminder** (default 10%, 1-50) reminds you once when that share
of the token's lifetime (expiry minus the time it was saved) is left, and never
later than a day before the end: about 37 days before a 366-day token ends, 3
days before a 30-day one. A share rather than a fixed number of days, because a
fixed number is too late for a year-long token and too early for a week-long
one. The reminder is an Unraid notification when notifications are on, and a
banner on the 3U page either way. A token saved before this setting existed
counts its lifetime from the first check that sees it.

When GitHub rejects the token (HTTP 401: mistyped, expired or revoked), 3U logs one
warning, goes on without the token for the rest of the run, sends one
notification (when notifications are on) and shows the banner until a new
token is saved.

The token is sent only to `api.github.com`, as `Authorization: Bearer`, and is
never logged, notified, or stored outside `settings.json`. The field is
write-only: leave it empty to keep the saved token, type a new one to replace
it, or tick **Remove the saved token**.

## Docker Hub token

Image versions and digests come from the image registries. A Docker Hub
credential is optional: Docker Hub limits unauthenticated clients to about 100
requests every 6 hours, and a signed-in one raises that. A check makes one or
two registry requests per Docker Hub image with an update; hitting the limit
leaves those rows on their stored digest for the run.

Docker Hub signs in with a username and a token together. Both are sent only to
Docker Hub's registry hosts (`auth.docker.io`, `registry-1.docker.io`), as
`Authorization: Basic <username:token>`, and are never logged, notified, or
stored outside `settings.json`. The username is an ordinary field; the token is
write-only, like the GitHub one: leave it empty to keep the saved token, type a
new one to replace it, or tick **Remove the saved token**.

`3u selftest` reports both credentials: `GitHub token` and `Docker Hub token` show
`not set`, `OK`, or `rejected`, and a rejected one fails the self test. A token
without its username reports `username required`. For the GitHub token it adds the expiry,
and a warning for each classic scope 3U does not need; a scope is never a
failure.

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

## Other active update tools warning

3U shows a banner it won't let you dismiss while another update tool is on,
naming each tool and how to disable it. Auto Update Applications Plugin is one
of them. Both would update the same items, so turn one off; 3U never changes
another plugin's settings.

## Editing from a shell

Edit `/boot/config/plugins/3u/settings.json`, then run
`/usr/local/emhttp/plugins/3u/scripts/3u cron` to apply the schedule. A broken
file falls back to the defaults with a warning on the page.
