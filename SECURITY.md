# Security policy

## Reporting

| Subject                                                                    | Report to                                                                |
| -------------------------------------------------------------------------- | ------------------------------------------------------------------------ |
| 3U: its page, API, runner, package, or workflows                           | [Private advisory](https://github.com/0x1917/3u/security/advisories/new) |
| Unraid: the plugin or Docker manager, `update_container`, the webGUI login | [Lime Technology](https://unraid.net/contact)                            |
| A plugin or image that 3U updates                                          | That project                                                             |

Unsure? Report it here and it'll be forwarded. Don't post a working exploit
publicly; anything else (a local-only crash, a scanner warning, a hardening
idea) is fine as a normal issue.

Include the 3U and Unraid versions, steps to reproduce, and what an attacker
needs and gains.

## Supported versions

Only the latest release. Fixes ship as new releases; nothing is backported.

## Security model

- **Runs as root**, like every Unraid plugin.
- **The API is behind Unraid's login** (`Secure.php`), and refuses every request
  without it.
- **Updates use Unraid's commands only.** Shell arguments are escaped, and item
  names must match `^[A-Za-z0-9._-]+$`.
- **3U trusts the publisher.** Plugins are checked against their manifest's
  SHA256 and containers against the registry digest, but a compromised
  publisher looks like a real release. The minimum release age is the
  mitigation.
- **One credential:** the optional GitHub token, in plain text in
  `settings.json` on flash, as Unraid stores plugin settings. Never shown or
  logged.
- **Network:** registries, GitHub, and plugin manifest URLs only, over HTTPS,
  with a timeout and size cap.
- **Container templates** can hold passwords; 3U reads only the project and
  repository fields and never stores or logs the template.

More in [docs/architecture.md](docs/architecture.md#security).
