# Development

## Tools

| Tool                   | Use                                                                   |
| ---------------------- | --------------------------------------------------------------------- |
| PHP 8.4+ CLI           | Tests and the build; needs the `simplexml`, `dom`, and `curl` modules |
| bash, tar, xz, perl    | The build                                                             |
| make, ssh, tar, md5sum | Deploying ([deployment.md](deployment.md))                            |
| node                   | JavaScript tests (`make test-js`); lint skips its JS check without it |

There's no test framework or Composer dependency.

## Local PHP

`make test`, `make lint`, `make build`, and `make deploy` run `tools/php`,
which picks a PHP in this order:

1. **The machine's own `php`**, when it's 8.4 or newer and has `simplexml`,
   `dom`, and `curl`. On macOS, `brew install php` provides it. Unraid's
   built-in PHP qualifies too.
2. **A Debian PHP 8.4** that `tools/provision-php.sh` unpacks into
   `tools/php-root/` (git-ignored, no root needed). `make` does this when step
   1 finds nothing. It needs Linux x86_64 and `dpkg`, which is what CI uses.

The build and deploy scripts run on macOS and Linux alike, and
`tests/PortableShellTest.php` keeps them that way.

## Tests and lint

```bash
tools/php tests/run.php          # unit tests
tools/php tests/run.php --lint   # lint and static checks
```

Lint runs `php -l` on the payload and tests, checks every `.page` file, runs
`node --check` on the JavaScript, checks the default settings against the
validator, and checks the `3u.plg` manifest.

A test is a `tests/<Area>Test.php` class with public static `test*()` methods,
found automatically. Use `T::eq()` and `T::ok()`:

```php
<?php
final class MyAreaTest {
    public static function testSomething(): void {
        T::eq(2, 1 + 1, 'addition works');
    }
}
```

Classes take an executor, a fetcher, or path overrides in their constructor so
tests never touch a live server. Fixtures go in `tests/fixtures/`; use public
image names and `192.0.2.0/24` addresses, never data from a real server.

## Building

```bash
bash build/build.sh    # or: make build
```

`source/` holds the payload as installed under `/usr/local/emhttp/plugins/3u/`,
with three exceptions handled by `build/stage.sh`: pages in `source/pages/`
install at the plugin root (Unraid only finds pages one level deep), the
JavaScript fragments in `source/javascript/threeu/` are joined into
`javascript/threeu.js`, and `assets/icons/icon-48.png` ships as `3u.png`, the
Plugins-page icon and the page logo.

The build lints, checks `source/` against the exact file list in
`build/build.sh`, stages and packages `dist/3u-<version>-x86_64-1.txz`, checks
the package against the list, and stamps the version and SHA256 into
`dist/3u.plg`.

| Variable         | Default              | Use                                                     |
| ---------------- | -------------------- | ------------------------------------------------------- |
| `THREEU_VERSION` | the `3u.plg` version | Version to stamp                                        |
| `THREEU_DEV`     | `0`                  | `1` warns instead of failing on a missing frontend file |

Add a new payload file to `build/build.sh` in the same commit. A missing file
fails the build; an unlisted one is dropped from the package.

## Brand assets

`assets/` holds the project artwork. Only the 48 px icon is packaged.

| Path                        | What it is                                                        |
| --------------------------- | ----------------------------------------------------------------- |
| `assets/icons/icon.svg`     | The master mark; every raster is an export of it                  |
| `assets/icons/icon-48.png`  | Staged as `3u.png`, the Plugins-page icon and the page logo       |
| `assets/icons/icon-256.png` | The Community Applications icon referenced from `3u.xml`          |
| `assets/banner/`            | The README header: `dark.png` and `light.png`, plus `@2x` exports |
| `assets/badges/`            | The donation badges, dark and light, as SVG                       |
| `assets/screenshots/`       | The Community Applications screenshots referenced from `3u.xml`   |

## JavaScript fragments

`javascript/threeu.js` is generated. Edit the numbered fragments in
`source/javascript/threeu/`, which are one function scope split across files:
`00-head.js` opens it and `70-init.js` closes it. A new fragment is picked up by
filename order. Deploys and tests use the same joined text.

## Versioning

Versions are CalVer, `YYYY.MM.DD`, with a letter for later builds the same day
(`2026.11.01a`, `b`, … `z`). The single source is the `version` entity in
`3u.plg`; `THREEU_VERSION` in `source/include/helpers.php` must match it, or
lint fails.

- **Every release needs a new version.** Unraid skips a package whose version
  is already installed, so a release under an old version never reaches users.
  `make bump-version` sets the next one. Deploys keep the version and
  reinstall the package instead.
- **Letters, not numbers.** Unraid compares versions as strings, so
  `2026.10.13.10` would sort before `.9`.
- **No hyphens.** Package tools split file names on hyphens, so
  `2026.11.01-v1` would install as a second package.

## Releasing

Releases are automatic. Two workflows run:

- **`build.yml`** runs on every push and pull request, on any branch: lint,
  tests, and the package build. A `master` push or manual run whose `3u.plg`
  version has no tag yet is marked for release. If the payload changed but the
  version didn't, it warns instead.
- **`publish.yml`** runs after each successful `build` on `master`. It takes
  that run's package, checks its hash against the stamped `3u.plg`, tags the
  commit with the version, and creates the GitHub release with `3u.plg` and the
  `.txz` attached. The notes are that version's `CHANGES` section.

To release:

1. Run `make bump-version`. It sets the next version in `3u.plg` and
   `helpers.php`, adds a `###<date>` section to `<CHANGES>` listing the
   commits since the last release, and commits both files as
   `Release <version>`. `ARGS=--dry-run` previews it, and
   `ARGS="--version X"` picks the version.
2. Push to `master`. To change the notes first, edit `3u.plg` and amend the
   commit.

It refuses to run twice for one release: a version without a tag is already
prepared.

A manual run (**Actions > build > Run workflow**) publishes the same way. Clear
its **publish** box to build without releasing.

`pluginURL` points at `releases/latest/download/3u.plg`, and the package URL at
`releases/download/<version>/`. To publish a past build again, run `publish`
by hand with its build run ID.

## Community Applications

| File             | What it is                                                                     |
| ---------------- | ------------------------------------------------------------------------------ |
| `ca_profile.xml` | The repository profile: `<CommunityApplications>` with a non-empty `<Profile>` |
| `3u.xml`         | The plugin entry: `<Plugin>`, with the same `PluginURL` and author as `3u.plg` |

`3u.xml` also carries the Community Applications screenshots: one
`<Screenshot>` per image, each a raw URL. The files live in
`assets/screenshots/`; CA shows them in the app popup and caches them until
its feed refreshes.

The submission scan reads every XML file in the repository, so test fixtures
are `.txt`, and no XML file may carry placeholder text. `CaTemplateTest`
enforces both.

## Testing on a server

```bash
make deploy           # build, upload, install, verify
make deploy-payload   # copy changed files into RAM only
```

See [deployment.md](deployment.md). By hand: copy `dist/3u.plg` and the `.txz`
to `/boot/config/plugins/3u/`, run
`/usr/local/emhttp/plugins/dynamix.plugin.manager/scripts/plugin install /boot/config/plugins/3u/3u.plg forced`,
then `3u selftest`.

## Conventions

- One responsibility per class; the class and file names match.
- Keep logic in pure methods the tests can call directly.
- Inject paths (defaulting to `threeu_paths()`), executors, and fetchers.
- `escapeshellarg` every shell argument; ids must match `^[A-Za-z0-9._-]+$`.
- Log through `threeu_log()`, which writes the standard line prefix (see
  [api.md](api.md#output-format)).
- Write files with `threeu_json_write()` or `threeu_atomic_write()`.
- No policy logic in the frontend, and escape everything put into the DOM.
