# Development

## Tools

| Tool                   | Use                                                                   |
| ---------------------- | --------------------------------------------------------------------- |
| PHP 8.x CLI            | Tests and the build                                                   |
| bash, tar              | The build                                                             |
| make, ssh, tar, md5sum | Deploying ([deployment.md](deployment.md))                            |
| node                   | JavaScript tests (`make test-js`); lint skips its JS check without it |
| docker                 | Running the PHP tests on a non-Linux host                             |

There's no test framework or Composer dependency.

## Local PHP

`make test` and `make lint` run `tools/php`, which uses a PHP 8.4 that
`tools/provision-php.sh` unpacks from Debian packages into `tools/php-root/`
(git-ignored, no root needed). `make` runs it when needed.

That PHP only runs on **Linux x86_64**, and `build/build.sh` needs GNU `sed`
and `sha256sum`. On macOS, run the tests in the PHP image with `tools/php`
replaced by a shim:

```bash
printf '#!/bin/sh\nexec php "$@"\n' > /tmp/php-shim && chmod +x /tmp/php-shim
docker run --rm -v "$PWD":/w -v /tmp/php-shim:/w/tools/php:ro -w /w php:8.4-cli php tests/run.php
docker run --rm -v "$PWD":/w -v /tmp/php-shim:/w/tools/php:ro -w /w php:8.4-cli php tests/run.php --lint
```

The image has no node, so run `make test-js` on the host.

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
`javascript/threeu.js`, and `assets/icons/3u-icon-48.png` ships as `3u.png`, the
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

- **Every install needs a new version.** Unraid skips a package whose version is
  already installed, so `make deploy` bumps the letter each run and writes it to
  both files; commit them. `ARGS=--no-bump` or `ARGS="--version X"` skips that.
- **Letters, not numbers.** Unraid compares versions as strings, so
  `2026.10.13.10` would sort before `.9`.
- **No hyphens.** Package tools split file names on hyphens, so
  `2026.11.01-v1` would install as a second package.

`build/bump-version.sh` computes the next version.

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

1. Set the version in `3u.plg` and `helpers.php`, and add a `###<date>` section
   at the top of `<CHANGES>` (the build requires one).
2. Push to `master`.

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
