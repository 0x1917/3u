#!/bin/bash
# 3U install — build the package and install the plugin on a test Unraid
# server with the operating system's own plugin manager.
#
#   tools/install.sh --help
#   make deploy
#
# Installs 3U and nothing else: no other plugin is installed, updated, or
# restarted, and no container is touched. Run it once per test server (and again
# after a change to the manifest or the payload file list); use
# tools/deploy.sh for the fast loop.
set -euo pipefail
. "$(dirname "$0")/deploy-lib.sh"

DRY_RUN=0
RUN_SELFTEST=0
BUMP=1
VERSION_ARG=''

usage() {
  cat <<'EOF'
tools/install.sh — build 3U and install it on a test Unraid server.

Usage: tools/install.sh [options]

  --host user@host   SSH target (or THREEU_DEPLOY_HOST, or .deploy.env)
  --port N           SSH port (default 22)
  --identity FILE    private key for the SSH connection
  --version VERSION  package version (default: the 3u.plg version entity)
  --selftest         run the plugin self test on the server after the install
  --no-bump          keep the current version (a re-deploy of an unchanged batch)
  --dry-run          print the plan, change nothing
  -h, --help         show this help

Configuration is read from the environment first, then from .deploy.env in the
repository root (git-ignored; see .deploy.env.example). Command line last.

Exit codes: 0 ok, 2 configuration, 3 connection, 4 upload, 6 install,
7 verification.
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
    --version)   [ $# -ge 2 ] || deploy_fail 2 "--version needs a value"; VERSION_ARG="$2"; shift 2 ;;
    --version=*) VERSION_ARG="${1#*=}"; shift ;;
    --selftest)  RUN_SELFTEST=1; shift ;;
    --no-bump)   BUMP=0; shift ;;
    --dry-run)   DRY_RUN=1; shift ;;
    -h|--help)   usage; exit 0 ;;
    *)           usage >&2; deploy_fail 2 "unknown option: $1" ;;
  esac
done

deploy_apply_defaults
deploy_require_target

# Every deploy is a NEW version. Unraid's installer skips a package whose
# version is already installed ("Skipping package 3u-X (already installed)"),
# so reusing one version made every later deploy a silent no-op: the plg landed,
# the payload did not. A later build of the same day appends a letter (2026.11.01 ->
# 2026.11.01a -> b) and is written back to 3u.plg, the version of record.
# --version pins an exact value and skips the bump; --no-bump re-deploys as is.
if [ "$BUMP" = 1 ] && [ -z "$VERSION_ARG" ]; then
  CUR="$(sed -n 's/^<!ENTITY version "\([^"]*\)">.*/\1/p' "$DEPLOY_ROOT/3u.plg" | head -1)"
  NEXT="$(bash "$DEPLOY_ROOT/build/bump-version.sh" "$CUR")" || \
    deploy_fail 2 "cannot bump version '$CUR' — see build/bump-version.sh"
  if [ "$DRY_RUN" = 0 ]; then
    # perl -pi, not sed -i: sed's in-place flag differs between GNU and macOS
    perl -pi -e "s/<!ENTITY version \"[^\"]*\">/<!ENTITY version \"$NEXT\">/" "$DEPLOY_ROOT/3u.plg"
    # THREEU_VERSION is the constant the build lints against the plg entity, so
    # the bump has to move both or the build stops on "bump them together".
    perl -pi -e "s/define\\('THREEU_VERSION', '[^']*'\\)/define('THREEU_VERSION', '$NEXT')/" \
      "$DEPLOY_ROOT/source/include/helpers.php"
    deploy_say "version bumped $CUR -> $NEXT (3u.plg + helpers.php; commit them with the batch)"
  fi
fi

# Same default as build/build.sh: the 3u.plg version entity, so a bare
# `make deploy` builds and verifies the released version.
VERSION="${VERSION_ARG:-$(sed -n 's/^<!ENTITY version "\([^\"]*\)">.*/\1/p' "$DEPLOY_ROOT/3u.plg" | head -1)}"
[ -n "$VERSION" ] || deploy_fail 2 "cannot derive the version — no <!ENTITY version \"...\"> line in $DEPLOY_ROOT/3u.plg (pass --version)"
# a dry run writes nothing, so report the version it WOULD install
if [ "$DRY_RUN" = 1 ] && [ -n "${NEXT:-}" ]; then VERSION="$NEXT"; fi
TXZ="dist/3u-$VERSION-x86_64-1.txz"
PLG="dist/3u.plg"

deploy_say "3U install"
deploy_say "  target  : $THREEU_DEPLOY_HOST"
deploy_say "  version : $VERSION"
deploy_say "  package : $TXZ"

if [ "$DRY_RUN" = 1 ]; then
  deploy_step "dry run (nothing is built, uploaded, or installed)"
  deploy_say "  build  : bash build/build.sh"
  deploy_say "  upload : $PLG and $TXZ to $FLASH_DIR"
  deploy_say "  install: plugin install $FLASH_DIR/3u.plg forced"
  deploy_say "  verify : php $THREEU_DEPLOY_DIR/scripts/3u version"
  deploy_say "           the installed payload, file by file, against source/"
  [ "$RUN_SELFTEST" = 1 ] && deploy_say "           php $THREEU_DEPLOY_DIR/scripts/3u selftest"
  exit 0
fi

deploy_step "package"
if [ -n "$VERSION_ARG" ]; then export THREEU_VERSION="$VERSION_ARG"; fi
bash "$DEPLOY_ROOT/build/build.sh"
[ -f "$TXZ" ] || deploy_fail 2 "the build did not produce $TXZ"

TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"' EXIT

deploy_connect

deploy_step "upload release files"
st=0
( cd "$DEPLOY_ROOT/dist" && COPYFILE_DISABLE=1 tar --no-xattrs -czf - 3u.plg "3u-$VERSION-x86_64-1.txz" ) \
  | deploy_ssh "mkdir -p $FLASH_DIR && tar -C $FLASH_DIR -xzf -" || st=$?
if [ "$st" -ne 0 ]; then
  deploy_fail 4 "upload to $THREEU_DEPLOY_HOST:$FLASH_DIR failed (exit $st)"
fi
st=0
( cd "$DEPLOY_ROOT/dist" && md5sum 3u.plg "3u-$VERSION-x86_64-1.txz" ) > "$TMP/sums"
deploy_ssh "cd $FLASH_DIR && md5sum -c -" < "$TMP/sums" > "$TMP/verify" 2>&1 || st=$?
if [ "$st" -ne 0 ]; then
  grep -E 'FAILED|cannot|No such' "$TMP/verify" | head -20 >&2 || true
  deploy_fail 4 "the uploaded files do not match dist/ on $THREEU_DEPLOY_HOST (exit $st)"
fi
deploy_say "ok — manifest and package uploaded and verified"

deploy_step "install (3U only)"
st=0
deploy_ssh "/usr/local/emhttp/plugins/dynamix.plugin.manager/scripts/plugin install $FLASH_DIR/3u.plg forced" 2>&1 | tee "$TMP/install" || st=$?
if [ "$st" -ne 0 ]; then
  grep -Ei 'error|not installed|failed|invalid|cannot' "$TMP/install" | head -20 >&2 || true
  deploy_fail 6 "the plugin manager refused the install on $THREEU_DEPLOY_HOST (exit $st). Read the output above; a failed package URL leaves the plugin absent."
fi
if grep -Eiq 'not installed|install failed|invalid' "$TMP/install"; then
  grep -Ei 'not installed|install failed|invalid' "$TMP/install" | head -20 >&2 || true
  deploy_fail 6 "the plugin manager reported a failure on $THREEU_DEPLOY_HOST"
fi
deploy_say "ok — the plugin manager reported no error"

# A bumped version upgrades by itself. The installer still skips a package of
# the version already installed (--no-bump, --version, or a re-run of the same
# batch), and `forced` does not help there: it re-runs the plg, not the txz.
if grep -q 'Skipping package' "$TMP/install"; then
  deploy_step "refresh the payload (the installer skipped this version)"
  st=0
  deploy_ssh "upgradepkg --reinstall $FLASH_DIR/3u-$VERSION-x86_64-1.txz" 2>&1 | tee "$TMP/reinstall" || st=$?
  if [ "$st" -ne 0 ]; then
    grep -Ei 'error|failed|cannot|No such' "$TMP/reinstall" | head -20 >&2 || true
    deploy_fail 6 "reinstalling the package on $THREEU_DEPLOY_HOST failed (exit $st)"
  fi
  deploy_say "ok — payload reinstalled from the uploaded package"
else
  deploy_say "ok — the installer upgraded the package to $VERSION"
fi

deploy_step "verify"
st=0
deploy_ssh "php $THREEU_DEPLOY_DIR/scripts/3u version" > "$TMP/version" 2>&1 || st=$?
if [ "$st" -ne 0 ]; then
  cat "$TMP/version" >&2
  deploy_fail 7 "the installed plugin does not run on $THREEU_DEPLOY_HOST (exit $st). The plugin may not be installed; check the plugin manager output above."
fi
if ! grep -q "$VERSION" "$TMP/version"; then
  cat "$TMP/version" >&2
  deploy_fail 7 "the server reports a different version than $VERSION. Unraid skips a reinstall of the same version, so this is a manifest that never landed; check the plugin manager output above."
fi
deploy_say "ok — the server runs 3U $VERSION"

# The package is built from source/, so this also proves the checkout is what
# the server now runs: an install that silently kept an old file shows here.
deploy_step "verify the installed payload"
st=0
deploy_stage "$TMP/stage"
deploy_payload_md5 "$TMP/stage" > "$TMP/payload"
deploy_ssh "cd $THREEU_DEPLOY_DIR && md5sum -c -" < "$TMP/payload" > "$TMP/payload.out" 2>&1 || st=$?
if [ "$st" -ne 0 ]; then
  grep -E 'FAILED|cannot|No such' "$TMP/payload.out" | head -20 >&2 || true
  deploy_fail 7 "the installed files do not match source/ on $THREEU_DEPLOY_HOST (exit $st)"
fi
payload_count="$(grep -c ': OK$' "$TMP/payload.out" || true)"
deploy_say "ok — $payload_count files match the checkout"

if [ "$RUN_SELFTEST" = 1 ]; then
  deploy_step "self test"
  st=0
  deploy_ssh "php $THREEU_DEPLOY_DIR/scripts/3u selftest" || st=$?
  [ "$st" -eq 0 ] || deploy_fail 6 "the plugin self test failed on $THREEU_DEPLOY_HOST (exit $st)"
fi

deploy_step "done"
deploy_say "installed 3U $VERSION on $THREEU_DEPLOY_HOST"
deploy_say "open /ThreeU in the webGUI. For later edits: edit a file under source/ and run 'make deploy'."
