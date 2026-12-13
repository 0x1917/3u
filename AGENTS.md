# AGENTS.md

Guidance for agents and developers working in this repository.

3U (Unraid Update Utility) is an Unraid plugin that finds plugin and Docker
container updates, shows release notes, and applies updates on demand or on a
schedule. It ships as a `.plg` manifest and a `.txz` package, and is public.

## Hard rules

- **No runtime dependencies.** No Composer, PHP framework, or test framework;
  code runs on Unraid 7.x's stock PHP.
- **Use the OS primitives** (`plugin update`, `update_container`,
  `dockerupdate`, the dynamix `notify` script); don't reimplement them.
- **CalVer** (`YYYY.MM.DD` plus an optional letter), bumped for every release
  with `make bump-version`, because Unraid skips a same-version reinstall.
  Deploys never change the version.
- **Don't commit build output or scratch work**: `dist/`, `tools/php-root/`,
  `tools/*.deb`, `research/`, and `reports/` are ignored.
- **Comments and docs stand alone.** Explain the reason in place. No references
  to unreachable documents, change history ("used to", "round 12"), or your
  environment (hosts, addresses, paths). Durable explanations go in `docs/`.

## Layout

| Path             | Content                                                                                                                                           |
| ---------------- | ------------------------------------------------------------------------------------------------------------------------------------------------- |
| `3u.plg`         | Manifest template; the build stamps version and SHA256                                                                                            |
| `build/build.sh` | Lint, check the exact payload list, package, stamp                                                                                                |
| `build/stage.sh` | Lays out `source/` as installed (shared with deploys)                                                                                             |
| `source/`        | The payload, installed to `/usr/local/emhttp/plugins/3u/`. JS is authored as fragments in `source/javascript/threeu/` and joined into `threeu.js` |
| `assets/`        | Icons the build stages, plus the README banner, badges, and the CA screenshots                                                                    |
| `tests/`         | Zero-dependency runner, tests, fixtures                                                                                                           |
| `tools/`         | Dev PHP provisioning and deploy scripts                                                                                                           |
| `docs/`          | User and developer docs                                                                                                                           |

| Class             | Responsibility                                              |
| ----------------- | ----------------------------------------------------------- |
| `helpers.php`     | Paths, atomic JSON, lock, fetch, logging                    |
| `Version.php`     | Parse, compare, and rank versions                           |
| `Policy.php`      | The decision table: flagged, held, auto-eligible            |
| `Config.php`      | Settings load, merge, validate, save                        |
| `Cron.php`        | Cron validation and installation                            |
| `Inventory.php`   | Plugins, containers, image data                             |
| `Changelog.php`   | Release notes and the cache                                 |
| `Registry.php`    | Registry versions, build dates, digest lookups              |
| `Check.php`       | The check pipeline and automatic phase                      |
| `Updater.php`     | Update execution and the automatic plan                     |
| `Notify.php`      | Notifications                                               |
| `GithubToken.php` | What GitHub says about the token: expiry, scopes, reminders |

## Loop

```bash
make test       # PHP tests (uses the system PHP 8.4+, else provisions one)
make lint       # lint and static checks
make test-js    # JavaScript tests (node)
make build      # package into dist/
```

All must pass before pushing. On macOS, see docs/development.md for running the
PHP tests in Docker.

## Tests

- `tests/*Test.php`: one class, public static `test*()` methods, found
  automatically. Use `T::eq()` and `T::ok()`, one assertion per behavior.
- Test pure functions directly; inject executors, fetchers, and paths for I/O
  classes.
- Fixtures in `tests/fixtures/` are sanitized: documentation-range addresses and
  public image names only.

## Gotchas

- `multiplugin update` always exits 0; use per-item `plugin update <id>`.
- In `docker.json`, `updated:"true"` means **up to date**. Availability comes
  from comparing digests.
- State lives in RAM; a clean shutdown copies it to flash
  (`source/event/stopping`) and boot restores it. Never put user data there.
- `StartCommand.php` looks up the first word of `cmd` in
  `plugins/*/scripts/`: send `3u check`, not a full path.
- With `nchan` as the last argument, the runner publishes to the `plugins`
  channel. Lines carry the `ts:level:3u: message` prefix and runs end with
  `DONE <mode>`; the frontend and tests rely on both (docs/api.md, "Output
  format").
- Template bodies can hold secrets: read only `Project`, `Repository`, `Icon`,
  and `WebUI`, and never cache or log the body.
- CA Auto Update can update the same items: warn, don't fight it.
- The payload list in `build/build.sh` is exact: add new files in the same
  commit.

## Reviews

- Back every behavior claim with a test, command, or log line.
- Before a release, search the diff and tree for internal data.
