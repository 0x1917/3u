#!/bin/bash
# 3U deploy helpers — target resolution, guards, and feedback.
# Sourced by tools/deploy.sh and tools/install.sh. Not executable on its own.

set -euo pipefail

DEPLOY_ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
. "$DEPLOY_ROOT/build/stage.sh"
PAYLOAD_DIR="$DEPLOY_ROOT/source"
DEFAULT_REMOTE_DIR="/usr/local/emhttp/plugins/3u"
FLASH_DIR="/boot/config/plugins/3u"

# Configuration precedence: command line > environment > .deploy.env > default.
# .deploy.env holds the test-server address, so it is git-ignored; the repository
# ships .deploy.env.example instead.
deploy_load_env_file() {
  local file="${THREEU_DEPLOY_ENV_FILE:-$DEPLOY_ROOT/.deploy.env}"
  [ -f "$file" ] || return 0
  local line key value
  while IFS= read -r line || [ -n "$line" ]; do
    line="${line%$'\r'}"
    case "$line" in ''|'#'*) continue ;; esac
    case "$line" in *=*) ;; *) continue ;; esac
    key="$(printf '%s' "${line%%=*}" | tr -d '[:space:]')"
    value="${line#*=}"
    case "$key" in ''|*[!A-Za-z0-9_]*) continue ;; esac
    # trim surrounding blanks, then one layer of quotes
    value="${value#"${value%%[![:space:]]*}"}"
    value="${value%"${value##*[![:space:]]}"}"
    case "$value" in \"*\") value="${value#\"}"; value="${value%\"}" ;; \'*\') value="${value#\'}"; value="${value%\'}" ;; esac
    if [ -z "${!key:-}" ]; then export "$key=$value"; fi
  done < "$file"
}

deploy_apply_defaults() {
  THREEU_DEPLOY_HOST="${THREEU_DEPLOY_HOST:-}"
  THREEU_DEPLOY_PORT="${THREEU_DEPLOY_PORT:-22}"
  THREEU_DEPLOY_IDENTITY="${THREEU_DEPLOY_IDENTITY:-}"
  THREEU_DEPLOY_DIR="${THREEU_DEPLOY_DIR:-$DEFAULT_REMOTE_DIR}"
  THREEU_SSH_BIN="${THREEU_SSH_BIN:-ssh}"
  deploy_build_ssh_opts
  DEPLOY_LOCAL=0
  if deploy_target_is_here; then DEPLOY_LOCAL=1; fi
}

# The names and addresses this machine answers to.
deploy_local_names() {
  printf '%s\n' localhost 127.0.0.1 ::1
  hostname 2>/dev/null || true
  hostname -s 2>/dev/null || true
  hostname -f 2>/dev/null || true
  if command -v ip >/dev/null 2>&1; then
    ip -o addr show 2>/dev/null | awk '{print $4}' | cut -d/ -f1
  elif command -v ifconfig >/dev/null 2>&1; then
    ifconfig 2>/dev/null | awk '$1=="inet" || $1=="inet6" {print $2}' | cut -d% -f1
  fi
}

# True when the target is this machine as the current user: the deploy then
# runs its commands here instead of over SSH, because a server cannot always
# SSH to itself. An explicit THREEU_SSH_BIN (a wrapper or a jump host) always
# wins, and THREEU_DEPLOY_LOCAL=0 turns the check off.
deploy_target_is_here() {
  [ "${THREEU_DEPLOY_LOCAL:-}" != 0 ] || return 1
  [ "$THREEU_SSH_BIN" = ssh ] || return 1
  [ -n "$THREEU_DEPLOY_HOST" ] || return 1
  local user host
  case "$THREEU_DEPLOY_HOST" in
    *@*) user="${THREEU_DEPLOY_HOST%@*}"; host="${THREEU_DEPLOY_HOST##*@}" ;;
    *)   user="$(id -un)"; host="$THREEU_DEPLOY_HOST" ;;
  esac
  [ "$user" = "$(id -un)" ] || return 1
  host="$(printf '%s' "$host" | tr '[:upper:]' '[:lower:]')"
  # collect first: grep -q stops at the first match, and under pipefail the
  # writers it leaves behind would turn a match into a failure
  local names
  names="$(deploy_local_names | tr '[:upper:]' '[:lower:]')"
  grep -qxF -- "$host" <<< "$names"
}

# SSH options: never prompt for a password (the servers use key auth only) and
# never hang on a dead host.
deploy_build_ssh_opts() {
  SSH_OPTS=(-o BatchMode=yes -o ConnectTimeout=10)
  if [ "$THREEU_DEPLOY_PORT" != "22" ]; then SSH_OPTS+=(-p "$THREEU_DEPLOY_PORT"); fi
  if [ -n "$THREEU_DEPLOY_IDENTITY" ]; then SSH_OPTS+=(-i "$THREEU_DEPLOY_IDENTITY"); fi
  return 0
}

# The remote command is always the last argument, so a wrapper can be dropped
# in for tests (THREEU_SSH_BIN). A target that is this machine runs it here.
deploy_ssh() {
  if [ "${DEPLOY_LOCAL:-0}" = 1 ]; then
    bash -c "$*"
  else
    "$THREEU_SSH_BIN" "${SSH_OPTS[@]}" "$THREEU_DEPLOY_HOST" "$@"
  fi
}

deploy_say()  { printf '%s\n' "$*"; }
deploy_step() { printf '\n== %s ==\n' "$*"; }
deploy_fail() { local code="$1"; shift; printf 'deploy: ERROR: %s\n' "$*" >&2; exit "$code"; }

# Only the 3U plugin directory may be written. An absolute, quote-free path
# that ends in /plugins/3u keeps the guard simple and the remote quoting safe.
deploy_remote_dir_ok() {
  case "$1" in /*/plugins/3u) ;; *) return 1 ;; esac
  case "$1" in *[!A-Za-z0-9._/-]*) return 1 ;; esac
  case "$1" in *..*) return 1 ;; esac
  return 0
}

# Stage the payload as the server receives it (build/stage.sh). The copy and
# the verification both read this one stage, so the bytes sent are the bytes
# hashed.
deploy_stage() { # <target-dir>
  threeu_stage "$PAYLOAD_DIR" "$1"
}

# Paths of the staged files, sorted, relative to the plugin directory.
deploy_payload_files() { # <stage-dir>
  ( cd "$1" && find . -type f | sed 's#^\./##' | LC_ALL=C sort )
}

# md5 lines of the staged files, in the format `md5sum -c` reads.
deploy_payload_md5() { # <stage-dir>
  ( cd "$1" && find . -type f | sed 's#^\./##' | LC_ALL=C sort | xargs md5sum )
}

deploy_require_target() {
  if [ -z "$THREEU_DEPLOY_HOST" ]; then
    deploy_fail 2 "no deploy target. Set THREEU_DEPLOY_HOST=root@<test-server>, or put it in .deploy.env (copy .deploy.env.example)."
  fi
  [ -d "$PAYLOAD_DIR" ] || deploy_fail 2 "payload directory is missing: $PAYLOAD_DIR"
  if ! deploy_remote_dir_ok "$THREEU_DEPLOY_DIR"; then
    deploy_fail 2 "refusing target directory '$THREEU_DEPLOY_DIR' — it must be an absolute path that ends in /plugins/3u (this deploy writes nowhere else)."
  fi
}

deploy_connect() {
  deploy_step "connect $THREEU_DEPLOY_HOST"
  if [ "${DEPLOY_LOCAL:-0}" = 1 ]; then
    deploy_say "ok — $THREEU_DEPLOY_HOST is this machine: running here, without SSH"
    return 0
  fi
  local st=0
  deploy_ssh true || st=$?
  if [ "$st" -ne 0 ]; then
    deploy_fail 3 "cannot reach $THREEU_DEPLOY_HOST over SSH (ssh exit $st). Check the host, the network, and that the SSH key is authorized; this deploy uses key auth and never prompts."
  fi
  deploy_say "ok — SSH session works"
}
