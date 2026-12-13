# API and command line

The webGUI uses both interfaces. A script or a cron job can use the command
line alone.

## Web endpoint

```
POST /plugins/3u/api.php
Content-Type: application/json
```

The body is `{"action": "<name>", ...fields}`. Every answer is JSON:

```json
{ "ok": true, "data": { } }
{ "ok": false, "error": { "code": "invalid_payload", "message": "validation failed",
                          "fields": { "schedule.cron": "invalid expression" } } }
```

The endpoint includes dynamix's `Secure.php`, which checks the webGUI session
and request token. A request without a valid session gets HTTP 403.

| Code              | Meaning                                                                  |
| ----------------- | ------------------------------------------------------------------------ |
| `forbidden`       | The security guard is missing, or the session is invalid                 |
| `invalid_action`  | Unknown `action`                                                         |
| `invalid_payload` | A field failed validation; `error.fields` has the details                |
| `not_found`       | The id is not in the current state                                       |
| `cron_failed`     | `save-settings` saved the settings but could not write the cron schedule |
| `ab_hook_refused` | `set-ab-hook` left Appdata Backup unchanged; `message` says why          |

### `get-status`

Returns the state document. No input.

| Field             | Type            | Meaning                                                                                                                     |
| ----------------- | --------------- | --------------------------------------------------------------------------------------------------------------------------- |
| `lastCheck`       | string or null  | ISO 8601 time of the last completed check                                                                                   |
| `checking`        | boolean         | A check is running                                                                                                          |
| `checkingPid`     | integer or null | Its process id                                                                                                              |
| `caConflict`      | boolean         | Community Applications Auto Update also updates items 3U updates automatically                                              |
| `otherUpdaters`   | array           | Other tools that check or update what 3U handles, as `{name, action}`; `action` says how to turn it off                     |
| `settingsDigest`  | string          | Short digest of the active settings                                                                                         |
| `lastError`       | string or null  | Run-level failure: `network`, `docker`, or `partial` (a whole phase produced nothing). Item failures stay on their row      |
| `lastUpdate`      | object or null  | The last update run: `{ts, mode, attempted, updated, skipped, failures:[{id, exit, reason}]}`                               |
| `counts`          | object          | `pluginsFlagged`, `pluginsAvailable`, `pluginsHeld`, `containersFlagged`, `containersAvailable`, `containersHeld`, `pinned` |
| `plugins`         | array           | One row per installed plugin                                                                                                |
| `containers`      | array           | One row per detected container                                                                                              |
| `settingsWarning` | string or null  | A settings-file warning                                                                                                     |

#### Rows

```
plugin:    id, name, author, installedVersion, upstreamVersion, scheme, available,
           flagged, ignored, heldReason, ageDays, ageHours, actionable, autoEligible,
           category, icon, repoUrl, launchUrl, supportUrl, warning, changelog, error

container: id, name, image, tag, registry, running, manager, hasTemplate, webui, icon,
           repoUrl, registryLink, supportUrl, scheme, installedVersion, upstreamVersion,
           localDigest, remoteDigest, localDigestFull, remoteDigestFull, localCreated,
           available, flagged, ignored, heldReason, ageDays, ageHours, actionable,
           autoEligible, warning, changelog, error, rateLimited
```

| Field                         | Meaning                                                                                                                                                 |
| ----------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `id`                          | Plugin: its own name (the `.plg` file and its `plugins/` directory)                                                                                     |
| `name`                        | Plugin: the first heading of its `README.md`, else the manifest name in words (`appdata.backup` → `Appdata Backup`)                                     |
| `author`                      | Plugin: the manifest's `author`, or null                                                                                                                |
| `upstreamVersion`             | See *Versions* below                                                                                                                                    |
| `available`                   | Upstream is newer                                                                                                                                       |
| `flagged`                     | The update is on offer: `available` and not `ignored`                                                                                                   |
| `ignored`                     | On its scope's ignore list. The row keeps `available` and its versions                                                                                  |
| `majorBump`                   | The update is a new semver major version (wears the `major` chip beside its status pill, held or not)                                                  |
| `heldReason`                  | `age`: the automatic phase waits for the minimum release age; `major`: a semver major bump while `autoUpdate.skipMajor` is on. Does not clear `flagged` |
| `autoEligible`                | The automatic phase would apply this update                                                                                                             |
| `actionable`                  | The row has an update path                                                                                                                              |
| `ageDays`, `ageHours`         | Age of the upstream release; with no publish date, how long 3U has seen the update. Null when undated and nothing is pending                            |
| `icon`                        | Ready to render. Plugin: `/plugins/<name>/images/<file>` (else `/plugins/<name>/<file>`), a glyph name, or null. Container: the `docker.json` path      |
| `repoUrl`                     | Plugin: the GitHub repository of its `pluginURL`. Container: the image's `org.opencontainers.image.source`, else the template's `<Project>`             |
| `launchUrl`                   | Plugin: the manifest's `launch` as a rooted path, or null                                                                                               |
| `registryLink`                | Container: see *Registry links* below                                                                                                                   |
| `localDigest`, `remoteDigest` | The digest's last six hex digits; the `*Full` fields hold the whole hash                                                                                |
| `rateLimited`                 | Container: the registry answered 429 during the check, so the version may be stale (a `warning` pill)                                                   |
| `changelog.empty`             | Nothing to show, by cause: `notfound` or `noreleases`                                                                                                   |
| `error`, `warning`            | See *Row codes* below                                                                                                                                   |

**Versions.** `upstreamVersion` is upstream's version, verbatim. For a plugin
it comes from the staged upstream manifest. For a container it is the
registry's answer for the row's own tag: the tag if it is version-shaped, else a
version tag with the same digest, else the image's
`org.opencontainers.image.version` label. If none resolves, it is a digest
token, `<tag>:<last six hex digits>` (`latest:423752`). It is null only for the
`no-plane-entry` and `digest-missing` errors. `installedVersion` and
`upstreamVersion` can use different schemes; 3U shows them side by side
without comparing them.

**Row codes.** `error` means 3U could not get upstream information for the
row; `warning` means it could not verify the row, for an expected reason.

| Code                               | Kind    | Meaning                                                                                    |
| ---------------------------------- | ------- | ------------------------------------------------------------------------------------------ |
| `no-plane-entry`, `digest-missing` | error   | Container: neither Unraid's update check nor a direct registry lookup gave a remote digest |
| `unmanaged`                        | error   | Container: no Compose stack, template, or `dockerman` label, so no update path             |
| `digest-plane-uncovered`           | warning | Compose container whose digests can't be read (a local build, an unserved registry)        |
| `template-missing`                 | warning | `dockerman` container whose template link is lost; not `actionable`                        |
| `no-pluginURL`                     | warning | Plugin with no `pluginURL`                                                                 |

**Registry links.** `registryLink` is `{host, url, glyph, title}`, or null when
the image names no repository path.

| Image                         | `url`                                                                                                                          | `glyph`    |
| ----------------------------- | ------------------------------------------------------------------------------------------------------------------------------ | ---------- |
| `docker.io`                   | `hub.docker.com/r/<owner>/<repo>`; official images `hub.docker.com/_/<name>`                                                   | `docker`   |
| `ghcr.io/<owner>/<name>`      | `github.com/<owner>/<repo>/pkgs/container/<name>`, where `<repo>` is the source repository if `<owner>` owns it, else `<name>` | `cubes`    |
| `lscr.io/linuxserver/<name>`  | `github.com/linuxserver/docker-<name>/pkgs/container/<name>`                                                                   | `cubes`    |
| `codeberg.org/<owner>/<name>` | `codeberg.org/<owner>/-/packages/container/<name>` (redirects to the newest version)                                           | `codeberg` |
| anything else                 | `https://<host>/<owner>/<name>`                                                                                                | `cube`     |

### `get-settings`

| Field           | Meaning                                                        |
| --------------- | -------------------------------------------------------------- |
| `settings`      | The active settings, with `github.token` always `""`           |
| `tokenSet`      | A GitHub token is stored. No endpoint returns the token itself |
| `defaults`      | The shipped defaults                                           |
| `cronActive`    | The active cron expression, or null                            |
| `appdataBackup` | Run after Appdata Backup: see `set-ab-hook`                    |
| `warnings`      | Settings warnings, including a corrupt file                    |

### `save-settings`

Input: `settings` and optionally `clearToken: true`.

`settings` is merged over the stored settings, validated, and written; the cron
line is reinstalled when the schedule changed. An empty `github.token` keeps the
stored token, a non-empty one replaces it, and `clearToken: true` removes it.

```json
{ "ok": true, "data": { "cronActive": "0 3 * * 0", "tokenSet": true } }
```

### `get-changelog`

Input: `type` (`plugin` or `container`) and `id`.

| Field                | Meaning                                                                                                            |
| -------------------- | ------------------------------------------------------------------------------------------------------------------ |
| `source`             | `plg-changes` (the plugin's `<CHANGES>`), `github-releases`, or `codeberg-releases`                                |
| `url`                | The release page                                                                                                   |
| `fetchedAt`          | When the notes were fetched                                                                                        |
| `text`               | The notes, or null when there is nothing to show                                                                   |
| `tag`, `publishedAt` | Releases only: the release the notes describe                                                                      |
| `previous`           | Releases only: earlier releases (`tag`, `publishedAt`, `text`), newest first. Omitted when rate-limited            |
| `fallback`, `wanted` | `"newest-release"` and the version asked for, when the row's own release wasn't found and the newest one stands in |
| `reason`             | Why `text` is null: `ratelimited` (with `tokenSet`), `forbidden`, `nonotes`, `notfound`, or `noreleases`           |
| `forge`              | With `ratelimited` or `forbidden`: the forge that refused, `GitHub` or `Codeberg`                                  |

For a container, 3U finds the recorded release by the image's revision label,
then its version label, then `upstreamVersion` and its spelling variants. GitHub
failures are also written to syslog under the tag `3u`.

### `set-ab-hook`

Input: `enable` (boolean). Turns Run after Appdata Backup on or off (see
[configuration](configuration.md#run-after-appdata-backup)): on sets Appdata
Backup's `postRunScript` to 3U's hook, sets its "Update containers after
backup?" values to `no` where they say `yes`, and swaps 3U's cron line for the
guard line; off puts back what 3U changed. `cronActive`, here and in
`get-settings`, is null while it is on.

```json
{ "ok": true, "data": { "changed": true, "message": "on", "appdataBackup": { "state": "on" }, "cronActive": null } }
```

`appdataBackup` (also in `get-settings`):

| Field        | Meaning                                                                                                                  |
| ------------ | ------------------------------------------------------------------------------------------------------------------------ |
| `state`      | `missing`, `unconfigured`, `unreadable`, `on`, `off`, `other` (the user's own script), or `lost` (see `lostReason`)      |
| `script`     | The post-run script Appdata Backup runs now, or `""`                                                                     |
| `hook`       | 3U's hook script                                                                                                         |
| `busy`       | A backup is running; nothing is written until it ends                                                                    |
| `extraOwn`   | Appdata Backup's extra schedule runs its own post-run script, so 3U doesn't run after those backups                      |
| `lostReason` | Why 3U no longer runs after Appdata Backup while the setting is on                                                       |
| `turnedOff`  | The Appdata Backup values 3U set to `no`, which come back when it is turned off                                          |
| `fellBack`   | `{reason, at}` when 3U last turned the setting off by itself (kept in RAM; cleared when turned on), or `null`            |

It refuses (`ab_hook_refused`) when Appdata Backup isn't installed, has no
readable `config.json` yet, or is running a backup, and refuses to turn on over a
post-run script that isn't 3U's.

### `notify-test`

Sends a sample "updates available" notification with the subject
`3U: Updates Available (test)`. Returns `{ "sent": true, "exitCode": 0 }`.

### `set-ignore`

Input: `type` (`plugin` or `container`), `id`, and `ignored` (boolean).

Adds or removes the id on that scope's ignore list in `settings.json`. The next
`get-status` reports the row with `ignored: true` and `flagged: false`. An id
outside `^[A-Za-z0-9._-]+$` or a non-boolean `ignored` returns
`invalid_payload`.

```json
{ "ok": true, "data": { "ignored": ["appdata.backup.plg"] } }
```

## Command line

The runner is `/usr/local/emhttp/plugins/3u/scripts/3u`.

| Command                                              | Action                                                                                                                                               |
| ---------------------------------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------- |
| `3u check`                                           | Check upstream and write the state                                                                                                                   |
| `3u check --auto`                                    | Check, then apply the automatic updates                                                                                                              |
| `3u update plugin <name>.plg`                        | Update one plugin                                                                                                                                    |
| `3u update container <name>`                         | Update one container                                                                                                                                 |
| `3u update-all plugins [--force \| --only <ids>]`    | Apply every flagged plugin update, held ones included. `--only id,id` applies just those; `--force` applies the whole list regardless of eligibility |
| `3u update-all containers [--force \| --only <ids>]` | The same for containers                                                                                                                              |
| `3u cron`                                            | Install or repair the cron line (the guard line while Run after Appdata Backup is on)                                                                |
| `3u selftest`                                        | Test the directories, the network, Docker, and the notify script                                                                                     |
| `3u ab-hook on\|off\|status`                         | Run after Appdata Backup from a shell (see `set-ab-hook`); exit 1 when refused. Its cron line runs `guard --then-check`                              |
| `3u advise [--notify]`                               | List the other update tools that are on and how to turn each off; `--notify` sends it as the `3U: Installed` notice                                  |
| `3u version`                                         | Print the version                                                                                                                                    |

With `nchan` as the last argument, output goes to the nchan `plugins` channel
instead of standard output. The webGUI uses this.

| Exit code | Meaning                                          |
| --------- | ------------------------------------------------ |
| 0         | Success                                          |
| 1         | Usage error or an invalid schedule               |
| 2         | Busy: another run holds the lock                 |
| 3         | Partial failure, or a failed update or self test |
| 4         | Docker or the network is down                    |

### Output format

Each line, built by `threeu_log_line()`:

```
YYYY-MM-DD HH:MM:SS:<level>:3u: <message>
```

`<level>` is `info`, `warn`, or `error`; the time is the server's local time.
Syslog lines (`logger -t 3u`) carry just the message.

An update run reports each item it didn't apply, then a status line, then
`DONE`:

```
…:info:3u: skipped <id>: already up to date
…:error:3u: failed <id> exit=<code>: <reason>
…:info:3u: RESULT <ok|partial|failed> <updated>/<attempted>[ failed=<n>][ (<n> already up to date)]
…:info:3u: DONE update-all: 1 of 2 updated, 1 failed. See the failure reason above, then retry that item.
```

Every run ends with `DONE <mode>[: <summary>]`, where `<mode>` is `check`,
`auto`, `update`, or `update-all`.

## Frontend fixture

Add `?threeu-api=<url>` to a 3U page to read status, release notes, and
settings from that URL instead of `api.php`. The URL must be under
`/plugins/3u/` on the same origin; anything else is ignored. A static file in
the API's envelope works:

```bash
echo '{"ok":true,"data":{"plugins":[],"containers":[]}}' \
  > /usr/local/emhttp/plugins/3u/status.sample.json
# then open /ThreeU?threeu-api=/plugins/3u/status.sample.json
```
