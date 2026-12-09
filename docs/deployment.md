# Deploying to a test server

| Command               | What it does                                                                                                                                  |
| --------------------- | --------------------------------------------------------------------------------------------------------------------------------------------- |
| `make deploy`         | Builds the package, uploads it to flash, installs it with Unraid's plugin manager, and verifies the version and every file                    |
| `make deploy-payload` | Copies `source/` into the plugin's RAM directory and verifies it. Seconds; nothing on flash changes                                           |
| `make deploy-preview` | Shows what `make deploy` would do, changing nothing                                                                                           |

Use `make deploy` the first time, and whenever the manifest, the file list, or
anything on the Plugins page changes. Use `make deploy-payload` while editing,
then reload `/ThreeU` (Ctrl-Shift-R).

Neither touches other plugins or containers, or restarts anything.
`deploy-payload` doesn't delete files removed from the checkout; the next
`make deploy` does.

## Setup

You need SSH **key** access to the server (the scripts never prompt), plus
`bash`, `tar`, `ssh`, `md5sum`, and `make` locally. The deploy runs lint, so it
also needs the dev PHP ([development.md](development.md#local-php)).

Set the target in the environment or in `.deploy.env` (git-ignored; copy
`.deploy.env.example`). Flags beat the environment, which beats the file.

```bash
export THREEU_DEPLOY_HOST=root@<test-server>
```

| Setting                  | Default                        | Use                                         |
| ------------------------ | ------------------------------ | ------------------------------------------- |
| `THREEU_DEPLOY_HOST`     | required                       | `user@host`                                 |
| `THREEU_DEPLOY_PORT`     | `22`                           | SSH port                                    |
| `THREEU_DEPLOY_IDENTITY` | none                           | Private key path                            |
| `THREEU_DEPLOY_DIR`      | `/usr/local/emhttp/plugins/3u` | Plugin directory; must end in `/plugins/3u` |
| `THREEU_SSH_BIN`         | `ssh`                          | SSH command, for a wrapper or jump host     |
| `THREEU_DEPLOY_ENV_FILE` | `<repo>/.deploy.env`           | Alternative config file                     |
| `THREEU_DEPLOY_LOCAL`    | auto                           | `0` always uses SSH, even for this machine  |

Run on the server itself, the same target works without SSH: when the host is
this machine (its hostname or one of its addresses) and the user matches, the
commands run here. An explicit `THREEU_SSH_BIN` turns this off.

## Options

Pass options through `ARGS`:

```bash
make deploy ARGS="--version 2026.11.01d"      # install a specific version
make deploy-payload ARGS=--selftest           # run the self test afterwards
```

If the installer skips a version that's already installed, `make deploy` runs
`upgradepkg --reinstall`, so redeploying the same version still updates the
files. Both commands verify every file on the server with `md5sum -c`.

## Exit codes

| Exit | Meaning                                                          |
| ---- | ---------------------------------------------------------------- |
| 0    | Done and verified                                                |
| 2    | Configuration: no target, unknown option, or a refused directory |
| 3    | SSH failed, or the plugin directory is unreadable                |
| 4    | Copy or upload failed, or the upload doesn't match `dist/`       |
| 5    | A copied file doesn't match the checkout                         |
| 6    | The plugin manager refused the install, or the self test failed  |
| 7    | The installed plugin doesn't run or reports a different version  |

## Troubleshooting

| Symptom                         | Fix                                                                   |
| ------------------------------- | --------------------------------------------------------------------- |
| `no deploy target`              | Set `THREEU_DEPLOY_HOST` or create `.deploy.env`                      |
| `cannot reach ...`              | Check the address, then try `ssh <user@host> true`                    |
| `Permission denied (publickey)` | Add your key to `/boot/config/ssh/root/authorized_keys` on the server |
| `refusing target directory`     | Use a `--dir` ending in `/plugins/3u`                                 |
| `verification failed`           | Check the server's free space and rerun                               |
| Old data on the page            | Reload with Ctrl-Shift-R                                              |
| No 3U entry on the Plugins page | Run `make deploy` (`deploy-payload` doesn't install)                  |
| Empty tab after deploying       | See [troubleshooting.md](troubleshooting.md)                          |

## Files

| Path                  | Role                                                   |
| --------------------- | ------------------------------------------------------ |
| `tools/install.sh`    | `make deploy` and `make deploy-preview`                |
| `tools/deploy.sh`     | `make deploy-payload`                                  |
| `tools/deploy-lib.sh` | Shared settings, SSH, and checks                       |
| `build/stage.sh`      | Lays out `source/` as installed; shared with the build |
| `.deploy.env.example` | Template for `.deploy.env`                             |
