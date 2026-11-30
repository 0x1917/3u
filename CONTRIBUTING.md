# Contributing

## Where things go

| Subject                                                  | Where                                                                |
| -------------------------------------------------------- | -------------------------------------------------------------------- |
| 3U itself                                                | [Issues](https://github.com/0x1917/3u/issues) and pull requests here |
| Reading a status or error                                | [docs/troubleshooting.md](docs/troubleshooting.md) first             |
| Unraid's plugin manager, Docker manager, or update check | [Unraid forums](https://forums.unraid.net/)                          |
| Bugs in a container's app or another plugin              | That project's tracker                                               |
| Security vulnerabilities                                 | Privately, per [SECURITY.md](SECURITY.md)                            |

Unsure? Open it here and it'll be moved.

## Before a pull request

CI runs these; a failing PR won't be reviewed:

```sh
make lint      # lint, page headers, manifest, default settings, workflow pins
make test      # PHP tests
make test-js   # JavaScript tests (needs node)
```

No network or Unraid server needed. On macOS or Windows, see
[docs/development.md](docs/development.md#local-php). To try a change on a real
server, use a test server ([docs/deployment.md](docs/deployment.md)).

## Rules the tests enforce

- Updates go through Unraid's `plugin update` and `update_container`, never
  3U's own pulls or installs.
- Every shell argument is escaped; item names match `^[A-Za-z0-9._-]+$`.
- `api.php` refuses everything without Unraid's `Secure.php` guard.
- Only settings and the schedule are written to flash; derived state stays in
  RAM.
- Versions are dates with an optional letter (`2026.11.20a`), because Unraid
  compares them as strings.
- Third-party GitHub Actions are pinned to a commit SHA.

## Changes

- Follow [the conventions](docs/development.md#conventions).
- New logic gets a test; a fix gets the test that would have caught it.
- Comments explain *why*.
- Update any doc your change makes wrong.
- One concern per PR; explain why in the description; don't reformat unrelated
  files.
- Don't bump the version, edit `CHANGES`, or tag; the maintainer releases.

## License

[AGPL-3.0](LICENSE). By opening a pull request you license your contribution
under the same terms. There's no CLA.
