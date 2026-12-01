#!/bin/bash
# 3U fast loop — copy the plugin payload into the test server's RAM directory.
#
#   tools/deploy.sh --help
#   make deploy-payload
#
# `make deploy` is the FULL install (build the package, upload it to flash and
# let Unraid's plugin manager install it: tools/install.sh). This script is the
# seconds-long loop for editing: it copies ONLY source/ into
# /usr/local/emhttp/plugins/3u/ and verifies the copy. The page shells copy
# from source/pages/ to the plugin root, the same mapping the package build
# applies (the webGUI discovers plugin pages with a single-level glob). It does
# not update, restart, or touch any other plugin or container, and it does not
# write to the flash device, so the manifest on flash (version, Support link)
# keeps whatever the last real install wrote.
set -euo pipefail
. "$(dirname "$0")/deploy-lib.sh"

DRY_RUN=0
RUN_SELFTEST=0
TMP=''

usage() {
  cat <<'EOF'
tools/deploy.sh — copy the 3U plugin files into a test Unraid server's RAM
directory (the fast edit loop; `make deploy` installs the package properly).

Usage: tools/deploy.sh [options]

  --host user@host   SSH target (or THREEU_DEPLOY_HOST, or .deploy.env)
  --port N           SSH port (default 22)
  --identity FILE    private key for the SSH connection
  --dir PATH         remote plugin directory (default /usr/local/emhttp/plugins/3u;
                     must be an absolute path ending in /plugins/3u)
  --selftest         run the plugin self test on the server after the copy
  --dry-run          list the files and the target, change nothing
  -h, --help         show this help

Configuration is read from the environment first, then from .deploy.env in the
repository root (git-ignored; see .deploy.env.example). Command line last.

Run 'make deploy-payload' for the same command. Use 'make deploy' when the
manifest, the version, or the payload file list changed: it rebuilds the
package and re-installs it through Unraid's plugin manager. See
docs/deployment.md.

Exit codes: 0 ok, 2 configuration, 3 connection, 4 copy, 5 verification,
6 self test.
EOF
}

deploy_load_env_file

while [ $# -gt 0 ]; do
  case "$1" in
    --host)      [ $# -ge 2 ] || deploy_fail 2 "--host needs user@host"; THREEU_DEPLOY_HOST="$2"; shift 2 ;;
    --host=*)    THREEU_DEPLOY_HOST="${1#*=}"; shift ;;
    --port)      [ $# -ge 2 ] || deploy_fail 2 "--port needs a number"; THREEU_DEPLOY_PORT="$2"; shift 2 ;;
    --port=*)    THREEU_DEPLOY_PORT="${1#*=}"; shift ;;
    --identity)  [ $# -ge 2 ] || deploy_fail 2 "--identity needs a path"; THREEU_DEPLOY_IDENTITY="$2"; shift 2 ;;
    --identity=*) THREEU_DEPLOY_IDENTITY="${1#*=}"; shift ;;
    --dir)       [ $# -ge 2 ] || deploy_fail 2 "--dir needs a path"; THREEU_DEPLOY_DIR="$2"; shift 2 ;;
    --dir=*)     THREEU_DEPLOY_DIR="${1#*=}"; shift ;;
    --selftest)  RUN_SELFTEST=1; shift ;;
    --dry-run)   DRY_RUN=1; shift ;;
    -h|--help)   usage; exit 0 ;;
    *)           usage >&2; deploy_fail 2 "unknown option: $1" ;;
  esac
done

deploy_apply_defaults
deploy_require_target

TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"' EXIT
STAGE="$TMP/stage"
deploy_stage "$STAGE"

# a read loop, not mapfile: macOS ships bash 3.2, which has no mapfile
FILES=()
while IFS= read -r f; do FILES+=("$f"); done < <(deploy_payload_files "$STAGE")
[ "${#FILES[@]}" -gt 0 ] || deploy_fail 2 "no payload files under $PAYLOAD_DIR"

deploy_say "3U deploy"
deploy_say "  source : $PAYLOAD_DIR"
deploy_say "  target : $THREEU_DEPLOY_HOST:$THREEU_DEPLOY_DIR"
deploy_say "  files  : ${#FILES[@]}"

if [ "$DRY_RUN" = 1 ]; then
  deploy_step "dry run (nothing is copied)"
  printf '  %s\n' "${FILES[@]}"
  deploy_say ""
  deploy_say "dry run ok: ${#FILES[@]} files would be copied to $THREEU_DEPLOY_HOST:$THREEU_DEPLOY_DIR"
  exit 0
fi

deploy_connect

deploy_step "plugin state"
st=0
deploy_ssh "test -f $THREEU_DEPLOY_DIR/api.php && echo installed || echo absent" > "$TMP/state" || st=$?
if [ "$st" -ne 0 ]; then
  deploy_fail 3 "cannot inspect $THREEU_DEPLOY_DIR on $THREEU_DEPLOY_HOST (ssh exit $st)"
fi
if grep -q installed "$TMP/state"; then
  deploy_say "ok — 3U is installed on the server"
else
  deploy_say "warn: 3U is not installed on $THREEU_DEPLOY_HOST yet."
  deploy_say "      The files will be copied, but the Plugins page entry needs"
  deploy_say "      a full install: make deploy"
fi

deploy_step "copy ${#FILES[@]} files"
# The stage was built above by deploy_stage(): source/ with the page shells
# lifted to the install root and the frontend controller assembled, the same
# mapping build/build.sh applies to the package. The server is written only by
# the tar below.
# COPYFILE_DISABLE and --no-xattrs: no macOS ._* files or attributes on the server.
st=0
( cd "$STAGE" && COPYFILE_DISABLE=1 tar --no-xattrs -czf - . ) | deploy_ssh "mkdir -p $THREEU_DEPLOY_DIR && tar -C $THREEU_DEPLOY_DIR -xzf -" || st=$?
if [ "$st" -ne 0 ]; then
  deploy_fail 4 "copy failed (tar/ssh exit $st). Nothing was changed on the server beyond a partial copy; fix the error and run 'make deploy' again."
fi
deploy_say "ok — files copied"

deploy_step "verify"
st=0
deploy_payload_md5 "$STAGE" > "$TMP/sums"
deploy_ssh "cd $THREEU_DEPLOY_DIR && md5sum -c -" < "$TMP/sums" > "$TMP/verify" 2>&1 || st=$?
if [ "$st" -ne 0 ]; then
  grep -E 'FAILED|cannot|No such' "$TMP/verify" | head -20 >&2 || true
  deploy_fail 5 "verification failed (md5sum exit $st) — the files on $THREEU_DEPLOY_HOST do not match the checkout. Nothing else was touched; check the disk space on the server and run 'make deploy' again."
fi
ok_count="$(grep -c ': OK$' "$TMP/verify" || true)"
[ "$ok_count" = "${#FILES[@]}" ] || deploy_fail 5 "verified $ok_count of ${#FILES[@]} files on $THREEU_DEPLOY_HOST"
deploy_say "ok — $ok_count files match the checkout"

if [ "$RUN_SELFTEST" = 1 ]; then
  deploy_step "self test"
  st=0
  deploy_ssh "php $THREEU_DEPLOY_DIR/scripts/3u selftest" || st=$?
  [ "$st" -eq 0 ] || deploy_fail 6 "the plugin self test failed on $THREEU_DEPLOY_HOST (exit $st)"
fi

deploy_step "done"
deploy_say "deployed ${#FILES[@]} files to $THREEU_DEPLOY_HOST:$THREEU_DEPLOY_DIR"
deploy_say "reload /ThreeU in the webGUI to see the change (Ctrl-Shift-R bypasses the browser cache)."
