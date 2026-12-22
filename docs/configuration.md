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
| `sidebar.enabled`          | boolean | `true`      | Show a 3U shortcut icon in the Unraid sidebar                   |
| `github.token`             | string  | `""`        | Optional GitHub token for release notes                         |
| `dockerhub.username`       | string  | `""`        | Docker Hub username the token belongs to                        |
| `dockerhub.token`          | string  | `""`        | Optional Docker Hub token for registry pulls                    |

Unknown top-level keys are kept, with a warning.

## Validation

The whole object is validated before it is written. A failed save leaves the
file unchanged and returns an error for each bad field.

| Field                                                   | Rule                                        |
| ------------------------------------------------------- | ------------------------------------------- |
| `version`                                               | `1`                                         |
| `*.ignored`                                             | Ids matching `^[A-Za-z0-9][A-Za-z0-9._-]*$` |
| `schedule.preset`                                       | One of the six presets                      |
| `schedule.cron`                                         | A valid five-field cron expression          |
| `autoUpdate.*`, `notify.enabled`, `sidebar.enabled`      | Boolean                                     |
| `notify.bitmask`                                        | Integer 0 to 7                              |
| `releaseAge.*`                                          | Integer 0 to 365                            |
| `github.token`, `dockerhub.token`, `dockerhub.username` | String (no other keys in its section)       |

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

GitHub supplies release notes and release dates. Plugin versions come from the
upstream plugin manifest and container versions from image registries. Release
notes from Codeberg need no token: Codeberg allows 2,000 requests every 10
minutes, and the GitHub token is never sent there.
Anonymous access allows 60 requests an hour, and a token 5,000 per hour per
user; every tool that uses the same token shares that budget.

What counts against the limit:
- Each request to `api.github.com` that carries the token counts as one
  request. `GET /rate_limit`, used by the token probe at the start of a check,
  costs nothing against the primary limit.
- Requests follow what 3U asks about, not how many items are listed. Containers
  from one repository share one release-list request, and an up-to-date
  container normally needs none (a tag lookup is added only when the image
  names no version).
- Cached answers cost nothing: release lists and tag maps last 24 hours. A
  check asks again for a repository whose cache expired, and for each
  repository with an update so the changelog opens from that cache.
- Plugin `.plg` downloads through `github.com` or `raw.githubusercontent.com`
  are file downloads, not API requests, and never carry the token.

A 401 (mistyped, expired or revoked token) drops the token for that run with
one warning, and release notes then read at the anonymous limit. A 403 with
rate limit headers stops reads from GitHub for the run; any other 403 is per
repository. Hitting the limit only hides release notes.

The token is sent only to `api.github.com`, as `Authorization: Bearer`, and is
never logged, notified, or stored outside `settings.json`. The field is
write-only: leave it empty to keep the saved token, type a new one to replace
it, or tick **Remove the saved token**.

## Docker Hub token

Image versions, build dates and digests come from the image registries. A
Docker Hub credential is optional. Docker Hub has three separate limits:

- **Pull limit:** 100 pulls per 6 hours for unauthenticated clients, per IPv4
  address or IPv6 /64 subnet; 200 per 6 hours for an authenticated Personal
  account; unlimited for Pro, Team and Business, subject to fair use.
  - A pull is counted per manifest GET: one for a normal image, and one per
    architecture requested for a multi-arch image.
  - Version checks, manifest HEAD requests (the digest comparisons), token
    requests and the layer downloads belonging to that pull do not count.
  - 3U reads a Docker Hub manifest only to get an image's config (an image
    with an update, or a row Unraid has no digest for); the answer is cached 7
    days per digest. Containers that share a digest or repo add no extra pull.
- **Docker Hub API limit:** requests to `hub.docker.com` (the tag pages 3U
  reads to name a digest) are limited per minute, not per hour, and return 429
  with `Retry-After`. They do not count as pulls. The tag map is cached 7 days
  per repository, not per container.
- **Abuse limit:** all Hub requests from one IPv4 address or IPv6 /64 subnet,
  in the order of thousands per minute, equal for every account.

Docker Hub signs in with a username and a token together. Both are sent only to
Docker Hub's sign-in endpoint (`auth.docker.io`), as
`Authorization: Basic <usern...n>`, and are never logged, notified, or
stored outside `settings.json`. A 401 (mistyped token, revoked token or wrong
username) drops the credential for that run with one warning, and the rest of
the run reads anonymously at the 100-per-6-hours limit. A 403 is treated as an
error, not as a bad credential. The username is an ordinary field; the token is
write-only, like the GitHub one: leave it empty to keep the saved token, type a
new one to replace it, or tick **Remove the saved token**.

`3u selftest` reports both credentials: `GitHub token` and `Docker Hub token` show
`not set`, `OK`, or `rejected`, and a rejected one fails the self test. A token
without its username reports `username required`.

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
| API token rejected | `3U: API Token Rejected` | Which service refused the saved token, e.g. `GitHub rejected the saved API token (HTTP 401)` | What runs without it, and where to save a new token |
| Installed         | `3U: Installed`         | What 3U does; sent once on first install, even with notices off | The other update tools that are on, and how to turn each off |

A scheduled run sends them in that order: updates found, automatic updates,
then failures. An API token rejected notice is sent once per broken token and
again only after that token works or a different token breaks.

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
