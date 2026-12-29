# Architecture

3U shows the available updates for one Unraid server's plugins and Docker
containers, and applies them on demand or on a schedule.

## Diagrams

|                  |                                                       |
| ---------------- | ----------------------------------------------------- |
| System overview  | ![System overview](diagrams/01-system-overview.png)   |
| Check pipeline   | ![Check pipeline](diagrams/02-check-pipeline.png)     |
| Update execution | ![Update execution](diagrams/03-update-execution.png) |
| Settings and UI  | ![Settings and UI](diagrams/04-settings-and-ui.png)   |

Each `.png` is an export of the same-named `.excalidraw` file in
`diagrams/src/`: Export image, PNG, 2×, background on, dark mode off, no
embedded scene, then compressed with `pngquant --quality=85-100` and
`oxipng -o 4 --strip all`. After editing a source, re-export the PNG under the
same name.

The [interactive architecture diagram](3u-architecture.html) shows the same
system as a standalone HTML file, with source citations on every node and
arrow and notes on the run guards, the policy split and what survives a
reboot. Open it in a browser.

## Boundaries

- 3U calls the OS primitives: `plugin checkall`, `plugin update <id>`,
  `dockerupdate`, and `update_container <name>`. It never builds a container;
  an update replays the container's Unraid template.
- It does not update Compose-managed containers or containers without a
  template.
- It reads the registry digest of the configured tag; it does not browse tag
  lists to discover versions.
- GitHub requests are anonymous and cached unless `github.token` is set.
- Docker Hub pulls are anonymous unless `dockerhub.username` and
  `dockerhub.token` are set.

## Runtime

| Item             | Value                                 |
| ---------------- | ------------------------------------- |
| OS               | Unraid 7.0.0 or later                 |
| Language         | PHP 8.x with curl, simplexml, and dom |
| Plugin files     | `/usr/local/emhttp/plugins/3u/`       |
| Persistent state | `/boot/config/plugins/3u/`            |
| RAM state        | `/usr/local/emhttp/state/plugins/3u/` |
| Dependencies     | None                                  |

## Components

| Component     | File                                                      | Responsibility                                                                 |
| ------------- | --------------------------------------------------------- | ------------------------------------------------------------------------------ |
| Data plane    | `api.php`                                                 | The POST endpoint; reads state, returns JSON                                   |
| Helpers       | `include/helpers.php`                                     | Paths, atomic JSON writes, the run lock, HTTP fetch, logging                   |
| Versions      | `include/Version.php`                                     | Parse and compare versions                                                     |
| Policy        | `include/Policy.php`                                      | The decision table for every derived row flag                                  |
| Settings      | `include/Config.php`                                      | Load, merge, validate, and save settings                                       |
| Schedule      | `include/Cron.php`                                        | Validate a cron expression, install the cron line                              |
| Inventory     | `include/Inventory.php`                                   | List plugins, containers, images, and the OS version                           |
| Release notes | `include/Changelog.php`                                   | Fetch and cache release notes; owns `cache.json`                               |
| Registry      | `include/Registry.php`                                    | Upstream versions and build dates from image registries                        |
| Check         | `include/Check.php`                                       | The check, the row projections, and the automatic phase                        |
| Updates       | `include/Updater.php`                                     | Apply one update, a set, or the automatic plan                                 |
| Notifications | `include/Notify.php`                                      | Send notices through the dynamix notify script                                 |
| Runner        | `scripts/3u`                                              | The CLI, used by the webGUI and cron                                           |
| Frontend      | `javascript/threeu/*.js`, `javascript/threeu-settings.js` | Render the data and start runs. The build joins the fragments into `threeu.js` |
| Pages         | `pages/*.page`                                            | Dynamix page headers and the empty containers the frontend fills               |
| Styles        | `sheets/threeu.css`                                       | The page design                                                                |

## Storage

Unraid runs from RAM; only the flash device survives a reboot. Flash holds what
the user configures. Everything derived stays in RAM, because it changes on
every run and flash wears with each write.

| Path                                                     | Content                                                        | Lifetime                        |
| -------------------------------------------------------- | -------------------------------------------------------------- | ------------------------------- |
| `/boot/config/plugins/3u/settings.json`                  | Settings                                                       | Permanent                       |
| `/boot/config/plugins/3u/3u.cron`                        | Schedule                                                       | Permanent                       |
| `/usr/local/emhttp/state/plugins/3u/state.json`          | Last check and last update run                                 | RAM, kept across a clean reboot |
| `/usr/local/emhttp/state/plugins/3u/cache.json`          | Release-note and registry cache                                | RAM, kept across a clean reboot |
| `/usr/local/emhttp/state/plugins/3u/announced.json`      | Updates already notified                                       | RAM, kept across a clean reboot |
| `/usr/local/emhttp/state/plugins/3u/image-versions.json` | The version that names each installed container build          | RAM, kept across a clean reboot |
| `/usr/local/emhttp/state/plugins/3u/notify-sig.json`     | The last automatic-update and failure notices, to skip repeats | RAM                             |
| `/usr/local/emhttp/state/plugins/3u/cache.json.lock`     | Cache write lock                                               | RAM                             |
| `/usr/local/emhttp/state/plugins/3u/3u.lock`             | Run lock                                                       | RAM                             |

On a clean shutdown, `event/stopping` copies the four files marked "kept" to
`/boot/config/plugins/3u/`; the install script moves them back into RAM at
boot. After an unclean shutdown the next
check rebuilds them, and the next notice may repeat updates already sent.

Every JSON write goes through a temp file and a rename. A corrupt settings file
falls back to the defaults and shows a warning on the page.

## Caching

`/usr/local/emhttp/state/plugins/3u/cache.json` is one store shared by
`Changelog` and `Registry`. Each key maps to an entry with `fetchedAt` and
`ttlHours`, and freshness is checked on read, so a TTL change needs no
migration. Deleting the file is always safe.

- **Writes.** A check holds its writes in memory and writes once at the end (a
  shutdown handler covers an early exit). Every write takes `cache.json.lock`,
  re-reads the file, and writes back only its own keys, so a check and a
  Changelog click don't erase each other's entries. The newest 1,000 entries by
  `fetchedAt` are kept.
- **Reads.** `cacheGet` returns a fresh success; `cacheFresh` also returns a
  fresh cached failure, so known-bad work is skipped; `cacheEntry` returns an
  entry even when stale, for refreshes that merge into it.
- **Failures** are cached as `{error}`: 1 h for `token`, `ratelimited`,
  `forbidden`, `refused`, and `unreachable`; 6 h for GitHub's `notfound` and
  `empty`. A failure never replaces a stored success. Changing the GitHub token
  drops every cached GitHub failure.

| Key                               | Holds                                                                   | TTL         |
| --------------------------------- | ----------------------------------------------------------------------- | ----------- |
| `regcfg:<host>/<repo>:<digest>`   | Image config: version label, build date, title, ref name, source commit | 168 h       |
| `regmap:<host>/<repo>`            | Release-shaped tags and the digest each points at                       | 168 h       |
| `regdigest:<host>/<repo>:<tag>`   | Only a failed read of a tag's digest                                    | Errors only |
| `ghlist:<repo>`                   | The newest releases (10 per request, falling back to 5 or 3)            | 24 h        |
| `ghtag:<repo>:<tag>`, `gh:<repo>` | One release by tag; the latest release                                  | 24 h        |
| `ghtags:<repo>`                   | Tags and their commits, to match an image's source commit               | 24 h        |
| `ghcommit:<repo>:<tag>`           | The tagged commit's subject, for a release with an empty body           | 24 h        |
| `plg:<id>`                        | A plugin's `<CHANGES>` from its staged `.plg`                           | 24 h        |

**Answers that can move are never stored.** A tag's digest (one manifest
`HEAD`, free on Docker Hub) and a config read by tag are fetched fresh on every
run, so a new build is seen on the next check. **An up-to-date container costs
no registry read:** its installed image is the remote build, so its own labels
and build date fill the row.

**The tag map** (`regmap`) is one map per repository, so one scan answers every
container from it:

- **Every registry** is read at most 5 pages of 100 tags.
- **Docker Hub** lists each tag with its digest, newest first. 3U stops at the
  page holding the digest it wants and merges that into the stored map. A walk
  that reaches the end replaces the map.
- **Other registries** list tag names only. 3U reads the list, then asks each
  release tag for its digest; beyond 100 release tags only the newest 100 are
  asked. Tags gone from the list are dropped.
- **Only a complete read is stored.** A failure, a page cap, or a bad page
  answers the current lookup from what was read and keeps the stored map. Maps
  over 128 KiB aren't stored; the row falls back to the version label.
- If a fresh map has no tag for the digest (a rolling tag moved), the
  repository is rescanned once per run.

**Installed build names** live apart from the cache, in
`/usr/local/emhttp/state/plugins/3u/image-versions.json`, keyed by
`<host>/<repo>@<digest>`. A digest is one build, so a recorded name stays true
after upstream tags move. A known name, or "nothing names it" recorded within 7
days, skips the registry. A name recorded by an update outranks a registry
lookup, which outranks a source-commit match. Entries for builds no longer
installed are dropped, and the file is written only on a change.

**Rate-limit budget.** Every registry answer's `ratelimit-remaining` (or
Codeberg's `ratelimit: "<policy>";r=<left>;t=<seconds>`) is read; at 20 or
fewer, 3U stops registry reads for the rest of the run, leaving room for
Unraid's own check on the same allowance. A 429 is retried once after 2 s (at
most 3 retries per map scan). Affected rows keep their digest or stored label
and get `rateLimited`. On GitHub or Codeberg, one rate limit stops the remaining
release-note calls to that forge only. Update runs read the registry from cache only.

## Check pipeline

`3u check`:

1. Take the run lock (exit 2 if busy), hold cache writes until the end, and
   mark `checking` in `state.json`.
2. Test the network (exit 4 and a failure notice if down).
3. Run `plugin checkall`, which stages upstream manifests in `/tmp/plugins`,
   and compare each plugin's installed and upstream versions. Date each from its
   GitHub release, else its CalVer version.
4. Test Docker, run `dockerupdate`, and compare each container's local and
   remote digests. For Compose rows, and rows Unraid has no remote digest for,
   3U reads the digest from the registry itself. Read the upstream version and
   build date (from the installed image when it's up to date, else the
   registry), and name rolling builds from
   `image-versions.json` or the tag map.
5. Write `state.json`.
6. Refresh the GitHub release list of each repository with an update, once per
   repository, past its 24 h TTL.
7. Write the cache, log a summary and `DONE check`, and send a failure notice
   if needed. The lock is released when the process exits.
8. With `--auto`, run the automatic phase.

Each phase logs what it's doing, with a heartbeat every ten containers, so a
long run doesn't look hung. An item failure stays on its row and doesn't fail
the run. Exit 3 means a whole phase produced nothing; exit 4 means Docker or
the network is down.

## Versions

Versions are only compared within one scheme (semver with semver, CalVer with
CalVer). A mixed pair has no order, so no availability or age comes from it.
Availability has its own source:

- **Plugin:** installed version against the staged upstream manifest, as the
  plugin manager does.
- **Container:** local digest against remote digest. The `updated` flag in
  `docker.json` means "up to date" and is never read.

**Registries.** Versions and build dates are read from Docker Hub, ghcr.io
(and lscr.io, which fronts it), and Codeberg (`codeberg.org`), each with an
anonymous pull token. Images on any other registry keep the digest comparison
alone.

**Repository.** A container's GitHub or Codeberg repository is its image's
`org.opencontainers.image.source` label, else its template's `<Project>` (read
from the template file when `docker.json` has none). It drives release notes and
the repository button, never a version. Release notes come from that forge's
release list: `api.github.com`, or Codeberg's Forgejo API
(`codeberg.org/api/v1`), which answers the same release, tag, and commit shapes.

**Upstream version** comes from the registry, never GitHub, for the row's own
tag:

1. The tag, if it is version-shaped and names a release. A release line (`17`,
   `17.0`) names none, so it falls through to the next step.
2. A version tag pointing at the same digest. When several do, the clearest
   version wins (semver, CalVer, dotted number); floating lines like `6` and
   build stamps like `sha-6f5d2f60a01a` are skipped.
3. The image's `org.opencontainers.image.version` label, unless it describes
   the base image (an `ubuntu` title with version `26.04`).
4. Otherwise a digest token, `<tag>:<last six hex digits>`.

**Installed version.** A pinned row shows its template's tag. A rolling row
shows the version tag sharing its local digest, else its version label, else
its tag. `image-versions.json` remembers the name of each installed build, so it
keeps its version after upstream tags move on.

**Display rules.**
- When the registry publishes an `X.Y.Z` tag for a build (`6.4.4` for
  `6.4.4.10685-ls325`), both cells show that form.
- If an update would show the same text on both sides, both fall back to their
  build tags (`6.4.4.10685-ls324` → `6.4.4.10685-ls325`).
- The cell is never blank while a digest exists.

**Pinned** means the running image's tag names a version. A channel word
(`latest`, `stable`) makes it rolling, and so does a release line (`17`,
`17.0`), which moves to each new release in it: such a row shows the exact
release each digest carries (`17.0.2`).

**Release age** for a container is the image's build date. For a plugin it's
the publish date of the GitHub release for that version, when the `pluginURL`
names a GitHub repository; else the date a CalVer version spells. Without
either, it counts from when 3U first saw the update.

**Release notes** come from the plugin's `<CHANGES>` or the container's GitHub
releases. Templates are never a source, and there's no commit-diff fallback.

## Policy

`Policy::evaluate()` is the one decision table, used by the webGUI,
notifications, and the automatic updater. The frontend never computes policy.

```
flagged      = available AND not ignored
autoEligible = flagged AND actionable AND no hold AND auto-update on
```

| Flag         | Meaning                                                                                                                                                                                                      |
| ------------ | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ |
| `available`  | Upstream differs from installed                                                                                                                                                                              |
| `ignored`    | On its scope's ignore list (everything else is tracked)                                                                                                                                                      |
| `heldReason` | `age`: younger than the minimum release age; `major`: a semver major bump while `autoUpdate.skipMajor` is on. Only the automatic phase waits; the update is still flagged, notified, and manually applicable |
| `actionable` | 3U can apply it: every plugin, and containers with a dockerMan template                                                                                                                                      |

## Update execution

Plugins first, then containers, one OS call each: `plugin update <name>.plg`
and `update_container <name>`. (`multiplugin` isn't used because it always
exits 0.) A run reports what succeeded and what failed, never just what it
attempted.

**Plugins.** `state.json` is a check-time snapshot, so a row can be stale if the
plugin was updated elsewhere. Before calling the OS, 3U compares the installed
(`/var/log/plugins/<id>`) and staged (`/tmp/plugins/<id>`) manifests; equal
means skip, not failure. The OS's own `Not reinstalling same version` answer
also counts as a skip.

**Containers.** After a successful update, the row leaves the update list:
`available` goes false, `localDigest` becomes the installed `remoteDigest`, and
`installedVersion` is re-read from the new image's label. `releaseTs` stays, so
the age column keeps counting from the installed release. Failed rows keep their
update.

Both reconciliations read local files only, with no network or `dockerupdate`.
Updates made outside 3U show up at the next check.

A failure logs the child's last output line as its reason, writes one syslog
line, and is stored in `state.json.lastUpdate`:

```json
{"ts": "…", "mode": "update-all", "attempted": ["a.plg"], "updated": [],
 "skipped": [], "failures": [{"id": "a.plg", "exit": 1, "reason": "…"}]}
```

## GUI request path

1. Reads go to `/plugins/3u/api.php` as POST + JSON. `get-status` drops rows
   whose plugin or container was removed since the last check, using an
   existence probe (a varlog glob, one `docker ps -a` list call), never a
   check; a probe that cannot answer keeps every row.
2. Buttons POST `3u <subcommand> nchan` to the webGUI's `StartCommand.php`,
   which looks the bare script name up in `plugins/*/scripts/`.
3. The runner publishes its lines to the nchan `plugins` channel, and every 3U
   line is also appended to `console.log` in the state dir (saved to flash at
   shutdown). The page also listens to `docker` for the container manager's log.
   The console keeps only lines carrying 3U's prefix (see
   [api.md](api.md#output-format)); a new tab opens on the stored tail, and the
   scheduled cron run passes `nchan` too so its lines reach an open pane. The
   run dialog shows the full log.
4. Every run ends with `DONE <mode>`.

Layer-progress messages on `docker` drive a live block in the run dialog: one
row per layer, repainted at most four times a second.

## Security

- `api.php` includes dynamix's `Secure.php` (session and token check) and
  refuses every request if it's missing.
- Every shell argument goes through `escapeshellarg`; ids must match
  `^[A-Za-z0-9._-]+$`.
- The only stored credentials are the optional GitHub token and the Docker Hub
  username + token pair.
- HTTP: 10 s timeout, HTTPS-only GitHub, no automatic redirects, 1 MB cap
  (4 MB for GitHub release lists). Registry blob redirects are followed
  manually, without the token.
- From a dockerMan template, 3U reads only `Project` and `Repository`, and never
  caches or logs the body (it can hold secrets).
- 3U writes only to its plugin directory, its flash and RAM state directories,
  and `/tmp/plugins`.

Exit codes are listed in [api.md](api.md#command-line).
