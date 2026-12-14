# Troubleshooting

## First checks

```bash
/usr/local/emhttp/plugins/3u/scripts/3u selftest   # directories, network, tokens, Docker, notify script; exit 3 on failure
grep -i "3u" /var/log/syslog | tail -50            # what 3U logged
```

Syslog is the lasting record of update runs, scheduled ones included: one line
per item updated, one per failure with its reason, and a summary per run. The
console pane on the 3U page shows what 3U did; a run's dialog shows its full
log.

## The page shows no data

1. Reload. The page can open before the data arrives.
2. Check that `/usr/local/emhttp/state/plugins/3u/state.json` exists and is
   valid JSON. Empty sections mean no check has run: select **Check now**.
3. In the browser dev tools, look at the POST to `/plugins/3u/api.php`. A 403
   means the session expired; log in again. An `ok:false` answer names the
   error (see *API errors* below).

## No updates are found

- **`major` pill, not updated automatically:** **Exclude major versions** is on
  and this is a new major version. Update it by hand, or turn the setting off.
  A young major release shows `pending` beside `major`.
- **`pending` pill:** the release is younger than the minimum release age.
  Lower `releaseAge.pluginMinDays` or `releaseAge.imageMinDays`, or wait.
- **`ignored` pill:** the item is on the ignore list. Un-ignore it from its row.
- **The filter:** the default `Updates` view lists every item with an update
  except ignored ones, Compose containers included. Pick `All` to see
  everything.
- **`pinned` pill:** the container is on a fixed tag, so it only updates when
  that tag's image is rebuilt. A release line such as `:17` or `:17.0` isn't
  pinned: it moves to each new 17.x release, and the row names the exact one.

The `updated` flag in Unraid's `docker.json` means "up to date", not "update
available". 3U compares registry digests.

## An entry still shows as outdated after an update

Updates applied by 3U leave the list immediately. If a row is still there:

- **It was updated outside 3U** (the Docker page, `docker pull`): select
  **Check now**.
- **The update failed:** the console and `state.json.lastUpdate` give the
  reason.
- **Upstream published again** since the update: it's a real update.

## A row shows an error

Every error wears the same red `error` pill; the hover names the cause and the
fix. One row's error never fails the run.

| Code                               | Cause                                                                                                                         | Fix                                                                                                  |
| ---------------------------------- | ----------------------------------------------------------------------------------------------------------------------------- | ---------------------------------------------------------------------------------------------------- |
| `no-upstream`                      | The plugin's `pluginURL` didn't answer (moved, dead, or a network blip)                                                       | Check the `pluginURL` in the installed `.plg`, then **Check now**. A dead URL is the author's to fix |
| `docker`                           | Docker didn't answer                                                                                                          | Start Docker, then **Check now**                                                                     |
| `plg-parse`                        | The installed `.plg` isn't valid XML                                                                                          | Reinstall the plugin                                                                                 |
| `unmanaged`                        | The container has no Unraid template and no Compose stack, so nothing can update it                                           | Recreate it from a template or a Compose stack                                                       |
| `no-plane-entry`, `digest-missing` | Neither Unraid nor 3U could read the image's digest from its registry (registry down or throttling, or a locally built image) | Retry later; check the image's repository address                                                    |

Not errors:

| Code                     | Pill                | Meaning                                              |
| ------------------------ | ------------------- | ---------------------------------------------------- |
| `digest-plane-uncovered` | yellow `ineligible` | Compose owns the container; update it from the stack |
| `template-missing`       | pink `warning`      | A `dockerman` container whose template link was lost |
| `no-pluginURL`           | `no update source`  | The plugin publishes no update address               |

## Columns

**Status.** One pill per row, one colour per meaning. `pinned` and `ignored` sit
beside the status, not in place of it.

| Pill               | Colour | Meaning                                                                                                                |
| ------------------ | ------ | ---------------------------------------------------------------------------------------------------------------------- |
| `update available` | green  | A newer version is ready                                                                                               |
| `pending`          | orange | Younger than the minimum release age; only automatic updates wait                                                      |
| `major`            | teal   | A new semver major version; with **Exclude major versions** on, only automatic updates wait                               |
| `ineligible`       | yellow | Compose owns the container                                                                                             |
| `pinned`           | blue   | Fixed tag; Upstream shows the tag                                                                                      |
| `error`            | red    | See *A row shows an error*                                                                                             |
| `up to date`       | grey   | Nothing to install                                                                                                     |
| `ignored`          | violet | On the ignore list                                                                                                     |
| `warning`          | pink   | Not checked as normal: the registry rate-limited 3U (the version may be stale), or the container's template is missing |

**Age** is the upstream release's age, or how long 3U has seen the update when
there's no release date. `-` means there's nothing to age. The minimum release
age uses the same date.

**Upstream** is never blank. A pinned row shows its tag; a rolling tag shows its
version label or the version tag that shares its digest; an unresolvable
registry shows the digest; `-` means unknown.

## A row has no repository button

The button appears only when 3U finds a GitHub repository:

- **Plugin:** the repository its `pluginURL` points at
  (`raw.githubusercontent.com/<owner>/<repo>/…` or `github.com/<owner>/<repo>`).
  Check with `plugin pluginURL /var/log/plugins/<plugin>.plg`.
- **Container:** the image's `org.opencontainers.image.source` label, else the
  template's `<Project>`:

  ```bash
  docker inspect --format '{{ index .Config.Labels "org.opencontainers.image.source" }}' <image>
  grep '<Project>' /boot/config/plugins/dockerMan/templates-user/my-<Name>.xml
  ```

If neither exists, there's no button, by design. 3U doesn't guess a repository
from the image name (`linuxserver/sonarr` lives at `linuxserver/docker-sonarr`),
since a wrong guess would show another project's release notes. Containers made
with Unraid's Add Container form have no `<Project>`; add the project's GitHub
or Codeberg URL there.

## A container can't be updated

3U only updates containers managed by an Unraid template. Compose containers
are updated from their stack.

Before `update_container`, 3U pulls the image itself (`scripts/pull-image`),
because `update_container` hides a refused pull. A refused pull is reported with
Docker's message (`pull failed: …`), and a container still on its old image
afterwards is reported as `still on the same image after update_container`.

## Exit codes

| Exit | Message        | Fix                                                                                                                                                   |
| ---- | -------------- | ----------------------------------------------------------------------------------------------------------------------------------------------------- |
| 2    | busy           | Another run holds the lock (a long `plugin checkall` or pull). Wait for it. The lock is released when the process ends, and a reboot clears `3u.lock` |
| 4    | `network down` | 3U uses Unraid's connectivity helper, else fetches a small GitHub URL. Test the server's connection; `3u selftest` must show `network up` OK          |
| 4    | `docker down`  | Start Docker in **Settings**, then **Check now**. Plugins were still checked                                                                          |

## Rate limits

**GitHub** (release notes only; versions come from registries). Anonymous
clients get 60 requests an hour; a token in **Settings** raises that to 5,000.
Limits are cached for an hour and clear by themselves.

**Codeberg** (release notes, and versions for images on `codeberg.org`). It
allows 2,000 requests every 10 minutes with no token, and the window resets by
itself.

**Registry** (the pink `warning` pill whose hover mentions a rate limit). Docker Hub throttles per public
address, and Unraid's own update check shares that budget. A Docker Hub token
in **Settings → API Tokens** raises the pull budget. The next check
clears the pill. To see the remaining budget (a `HEAD` doesn't count against
it):

```bash
TOK=$(curl -s "https://auth.docker.io/token?service=registry.docker.io&scope=repository:ratelimitpreview/test:pull" \
  | sed -n 's/.*"token":"\([^"]*\)".*/\1/p')
curl -sI -H "Authorization: Bearer $TOK" \
  https://registry-1.docker.io/v2/ratelimitpreview/test/manifests/latest | grep -i ratelimit
```

## The schedule doesn't run

First check that **Frequency** isn't **Off**: that preset installs no cron line
on purpose, so the plugin never runs a scheduled check.

1. `/boot/config/plugins/3u/3u.cron` should hold one line: the cron
   expression, the runner path, and `check --auto`.
2. `3u cron` rewrites it from the settings; `/usr/local/sbin/update_cron`
   reloads the system cron table.
3. `schedule.preset: custom` needs a valid `schedule.cron`.

## Notifications don't arrive

1. `notify.enabled` gates every notice and is off on a fresh install.
2. `notify.bitmask` needs 2 (email) or 4 (agents) on top of 1 (browser).
3. Send the test notice from **Settings**, then check Unraid's notification
   list and syslog.

## Settings are ignored

`settings-defaults-used` means `settings.json` isn't valid JSON, so the defaults
are in use. Fix or delete `/boot/config/plugins/3u/settings.json`, save from
**Settings**, and run `3u cron`. An unknown-key message is only a warning.

## State is gone after a reboot

Derived state lives in RAM and is copied to flash on a clean shutdown. After a
crash or power cut it's rebuilt by the next check; select **Check now** to
rebuild it sooner.

## The page warns about other update tools

While Unraid's own plugin or Docker update check, Community Applications'
update check (run on every Apps tab visit), Fix Common Problems' "Check if
Docker containers have updates?", Auto Update Applications Plugin, or Appdata Backup's "Update
containers after backup" is on, the 3U page lists each one and how to turn it off. Each
line goes away once that setting is off.

## 3U and Auto Update Applications Plugin both update the same items

3U warns when Auto Update Applications Plugin is scheduled to update something
3U also updates automatically, so the item would be updated twice. Turn off one
of them for those items, or ignore them in 3U.

## A run stops partway

A reboot ends every run. A finished run's last line is `…:3u: DONE <mode>`.

To pause automatic updates during manual work, turn off the auto-update switches
in **Settings**. Scheduled checks keep running.

## Build errors

| Message                  | Fix                                                             |
| ------------------------ | --------------------------------------------------------------- |
| `MISSING [CORE]: <path>` | Restore the file, or add it to the manifest in `build/build.sh` |
| `txz listing mismatch`   | Make the manifest in `build/build.sh` match the payload         |
| No `plg self-check ok`   | Read the message above it                                       |

## API errors

| Code              | Fix                                                                                                   |
| ----------------- | ----------------------------------------------------------------------------------------------------- |
| `forbidden`       | Reinstall the plugin (the security guard is missing) or log in again                                  |
| `invalid_action`  | Use a documented action                                                                               |
| `invalid_payload` | See `error.fields`                                                                                    |
| `not_found`       | **Check now**                                                                                         |
| `cron_failed`     | Settings saved, but the schedule wasn't installed: check that `/boot` is writable, then run `3u cron` |

## Reporting a problem

Open an issue with the Unraid version, `3u version`, the failed run's console
output, and the relevant syslog lines. Remove anything you don't want public.
