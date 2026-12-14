<p align="center">
  <picture>
    <source media="(prefers-color-scheme: dark)"  srcset="assets/banner/dark.png  1x, assets/banner/dark@2x.png  2x">
    <source media="(prefers-color-scheme: light)" srcset="assets/banner/light.png 1x, assets/banner/light@2x.png 2x">
    <img alt="Unraid Update Utility: scheduled updates for plugins and Docker containers." src="assets/banner/light.png" width="100%">
  </picture>
</p>

<p align="center">
  <a href="https://github.com/0x1917/3u/releases/latest"><img src="https://img.shields.io/github/v/release/0x1917/3u" alt="Version"></a>
  <a href="https://github.com/0x1917/3u/actions/workflows/build.yml"><img src="https://github.com/0x1917/3u/actions/workflows/build.yml/badge.svg" alt="Build"></a>
  <a href="https://github.com/0x1917/3u/releases"><img src="https://img.shields.io/github/downloads/0x1917/3u/total" alt="Downloads"></a>
  <a href="#install"><img src="https://img.shields.io/badge/platform-Unraid%207.0%2B-blue?logo=unraid&logoColor=white" alt="Platform"></a>
  <a href="https://github.com/0x1917/3u/blob/master/LICENSE"><img src="https://img.shields.io/github/license/0x1917/3u" alt="License"></a>
</p>

<p align="center"><a href="https://buymeacoffee.com/0x1917"><picture><source media="(prefers-color-scheme: dark)" srcset="assets/badges/bmac-dark.svg?v=2"><img src="assets/badges/bmac-light.svg?v=2" alt="Buy me a coffee" height="40"></picture></a> <a href="https://mempool.space/address/bc1phghtuhq5l9et7yd47u8lx8jpdxgshpu7kpctcjm0688mc86wj97sz8crw6"><picture><source media="(prefers-color-scheme: dark)" srcset="assets/badges/bitcoin-dark.svg?v=2"><img src="assets/badges/bitcoin-light.svg?v=2" alt="Donate Bitcoin" height="40"></picture></a></p>

# Unraid Update Utility

An Unraid plugin that keeps your plugins and Docker containers up to date. It
checks on a schedule, shows the release notes, and applies updates
automatically.

- **One page** for every plugin and container: installed version, available
  version, and how long the update has been out.
- **Release notes before you update**, including releases you skipped.
- **Update one item, a selection, or everything.**
- **Automatic updates**, per type, with an optional minimum release age.
- **Unraid notifications** for new updates, automatic updates, and failures.
- **Unraid's own tools**: updates run through `plugin update` and
  `update_container`, like the webGUI.

## Install

Requires Unraid 7.0.0 or later. Nothing else to install. The plugin is available
on [ca.unraid.net](https://ca.unraid.net), but can also be installed manually:

1. In the webGUI, go to **Plugins > Install Plugin**.
2. Install from:

   ```
   https://github.com/0x1917/3u/releases/latest/download/3u.plg
   ```

3. Open **Settings > User Utilities > 3U**, or `/ThreeU`.

## Using 3U

3U has four tabs: **3U** (the summary and console), **Containers**,
**Plugins**, and **Settings**.

- **Checks** run on the schedule (daily at 03:00 by default) or from a refresh
  button. The console under the summary shows each run.
- **Rows** show the app, Current, Upstream, Age, and a status pill.
  **Changelog** opens the release notes. A build with no version name shows its
  tag and short digest (`latest:899f6c`).
- **Update** on a row, or tick rows and use **Update selected**. Each run opens
  a dialog with its log; closing it doesn't stop the run.
- **Filter** shows every item with an update by default (except ignored ones),
  or every item, or one status.
- **Ignore** removes an item from the update list, notifications, and automatic
  updates. You can still update it by hand.

## What gets updated

An item is offered when upstream is newer and it isn't ignored. Automatic
updates also wait for the minimum release age, if set.

Containers must be managed by an Unraid template (anything from the Docker page
or Community Applications). Compose containers with an update are listed, but
you update them from their stack.

If CA Auto Update would also update items 3U updates automatically, 3U warns
you; pick one tool for them.

## Settings

| Setting                | Default      | What it does                                                                         |
| ---------------------- | ------------ | ------------------------------------------------------------------------------------ |
| Schedule               | Daily, 03:00 | When to check and auto-update: hourly, daily, weekly, monthly, or cron               |
| Automatic updates      | On           | Apply updates on the schedule, for plugins and/or containers                         |
| Exclude major versions | Off          | Automatic updates skip a new semver major version; manual updates still offer it     |
| Minimum release age    | 0 days       | Hold automatic updates until a release is this old (separate for plugins and images) |
| Notifications          | Off          | Unraid notifications by browser, email, or agents                                    |
| Docker Hub username    | None         | The account the token below belongs to                                               |
| Docker Hub token       | None         | Docker Hub limits anonymous clients to about 100 requests every 6 hours              |
| GitHub API token       | None         | Raises GitHub's release-note limit from 60 to 5,000 requests an hour                 |

Details in [docs/configuration.md](docs/configuration.md).

## Command line

```
/usr/local/emhttp/plugins/3u/scripts/3u check [--auto]
/usr/local/emhttp/plugins/3u/scripts/3u update plugin <name>.plg
/usr/local/emhttp/plugins/3u/scripts/3u update container <name>
/usr/local/emhttp/plugins/3u/scripts/3u update-all plugins|containers [--force | --only <ids>]
/usr/local/emhttp/plugins/3u/scripts/3u selftest
/usr/local/emhttp/plugins/3u/scripts/3u advise [--notify]
/usr/local/emhttp/plugins/3u/scripts/3u version
```

Exit codes:

- `0` success
- `1` usage error
- `2` busy
- `3` partial failure
- `4` Docker or network down.

Full reference: [docs/api.md](docs/api.md).

## Help

See [docs/troubleshooting.md](docs/troubleshooting.md), run `3u selftest`, or
open a [GitHub issue](https://github.com/0x1917/3u/issues).

## Development

```bash
make test        # PHP tests
make test-js     # JavaScript tests (needs node)
make lint        # lint and static checks
make build       # package into dist/
make deploy      # install on your test server over SSH
```

| Document                                           | Content                          |
| -------------------------------------------------- | -------------------------------- |
| [docs/development.md](docs/development.md)         | Building, testing, releasing     |
| [docs/deployment.md](docs/deployment.md)           | Deploying to a test server       |
| [docs/architecture.md](docs/architecture.md)       | Components, data flow, storage   |
| [docs/api.md](docs/api.md)                         | Web endpoint, CLI, output format |
| [docs/configuration.md](docs/configuration.md)     | Every setting                    |
| [docs/troubleshooting.md](docs/troubleshooting.md) | Problems and fixes               |
| [CONTRIBUTING.md](CONTRIBUTING.md)                 | How to contribute                |
| [SECURITY.md](SECURITY.md)                         | Reporting vulnerabilities        |
