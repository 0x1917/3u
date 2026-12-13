#!/bin/bash
# 3U build: lint, check the payload against an exact manifest, package, stamp.
#
#   tools/php tests/run.php --lint   (step 1: lint + static checks)
#   tar the payload root source/ into 3u-<ver>-x86_64-1.txz (numeric owner 0:0)
#   stamp version + sha256 into dist/3u.plg
#
# Env/args:
#   THREEU_VERSION   version stamp (default: the 3u.plg <!ENTITY version> value,
#                    the same source CI derives it from; `make bump-version` sets it)
#   THREEU_DEV=1     warn instead of fail on missing frontend payload files
#                   (by default every payload file is required)
set -euo pipefail
cd "$(dirname "$0")/.."
ROOT="$(pwd)"
PHP="$ROOT/tools/php"

# Where the payload lands on the Unraid box. The repository payload root is
# source/; the build stages it under this path before tarring, so the package
# layout is unchanged — except for the page shells, which live in source/pages/
# in the repository but install at the plugin root (see check() below).
PAYLOAD_REL="usr/local/emhttp/plugins/3u"

# Default version: the template's own version entity, parsed exactly like the
# CI workflow derives it. A bare `make build` then stamps the released version,
# which always has a CHANGES section — "today" only does on release day.
# Setting the version is build/bump-version.sh's job (make bump-version).
VERSION="${THREEU_VERSION:-$(sed -n 's/^<!ENTITY version "\([^"]*\)">.*/\1/p' 3u.plg | head -1)}"
[ -n "$VERSION" ] || { echo 'FATAL: cannot derive THREEU_VERSION — no <!ENTITY version "..."> line in 3u.plg' >&2; exit 1; }
DEV="${THREEU_DEV:-0}"

# tools/php is a committed launcher, so check that it runs, not that it exists
if ! "$PHP" -v >/dev/null 2>&1; then
  echo "provisioning dev PHP first (tools/provision-php.sh)"
  bash tools/provision-php.sh >/dev/null
fi

echo "== lint =="
"$PHP" tests/run.php --lint

# Manifest
# Exact payload inventory. CORE files are always required; FRONTEND files
# are required unless THREEU_DEV=1. Each path is relative to
# the install root ($PAYLOAD_REL); in the repository every payload file lives
# at source/<path>, except the .page shells, which live at source/pages/<name>.
CORE=(
  usr/local/emhttp/plugins/3u/api.php
  usr/local/emhttp/plugins/3u/default-settings.json
  usr/local/emhttp/plugins/3u/include/helpers.php
  usr/local/emhttp/plugins/3u/include/Config.php
  usr/local/emhttp/plugins/3u/include/Version.php
  usr/local/emhttp/plugins/3u/include/Policy.php
  usr/local/emhttp/plugins/3u/include/Inventory.php
  usr/local/emhttp/plugins/3u/include/Check.php
  usr/local/emhttp/plugins/3u/include/Changelog.php
  usr/local/emhttp/plugins/3u/include/Registry.php
  usr/local/emhttp/plugins/3u/include/ImageVersions.php
  usr/local/emhttp/plugins/3u/include/Updater.php
  usr/local/emhttp/plugins/3u/include/Notify.php
  usr/local/emhttp/plugins/3u/include/Cron.php
  usr/local/emhttp/plugins/3u/include/AppdataBackupHook.php
  usr/local/emhttp/plugins/3u/scripts/3u
  usr/local/emhttp/plugins/3u/scripts/pull-image
  usr/local/emhttp/plugins/3u/scripts/ab-post-run
  usr/local/emhttp/plugins/3u/scripts/plugin-post-hook
  usr/local/emhttp/plugins/3u/event/stopping
)
FRONTEND=(
  usr/local/emhttp/plugins/3u/ThreeU.page
  usr/local/emhttp/plugins/3u/ThreeUContainers.page
  usr/local/emhttp/plugins/3u/ThreeUPlugins.page
  usr/local/emhttp/plugins/3u/ThreeUSettings.page
  usr/local/emhttp/plugins/3u/sheets/threeu.css
  usr/local/emhttp/plugins/3u/javascript/threeu.js
  usr/local/emhttp/plugins/3u/javascript/threeu-settings.js
  usr/local/emhttp/plugins/3u/3u.png
)
# Built payload files: the frontend controller is authored as fragments under
# source/javascript/threeu/ and assembled after staging (see the concat step
# below), so its absence under source/ is not a missing payload file.
GENERATED=(
  usr/local/emhttp/plugins/3u/javascript/threeu.js
)

missing=0
check() { # <relpath> <owner>
  local g
  for g in "${GENERATED[@]}"; do [ "$1" = "$g" ] && return 0; done
  if [ "${1##*.}" = page ]; then
    # The page shells are the one payload whose repository path differs from
    # its install path: they live in source/pages/ but install at the plugin
    # root. Unraid's webGUI finds plugin pages with a single-level
    # glob("plugins/<name>/*.page") (webGui/template.php -> build_pages()), so
    # an installed subdirectory would never be discovered.
    rel="source/pages/$(basename "$1")"
  elif [ "$1" = "$PAYLOAD_REL/3u.png" ]; then
    # the icon is kept with the other brand files and copied in at staging
    rel="assets/icons/3u-icon-48.png"
  else
    rel="source/${1#"$PAYLOAD_REL"/}"
  fi
  if [ ! -f "$rel" ]; then
    if [ "$2" = CORE ] || [ "$DEV" != 1 ]; then
      echo "MISSING [$2]: $1"; missing=1
    else
      echo "warn: frontend file not present yet (dev build): $1"
    fi
  fi
}
for f in "${CORE[@]}"; do check "$f" CORE; done
for f in "${FRONTEND[@]}"; do check "$f" FRONTEND; done
if [ "$missing" = 1 ]; then echo "payload inventory incomplete — refusing to package"; exit 1; fi

# Payload
# Stage a copy under the install root to normalize file modes without mutating
# the repo (the package listing must match the manifest exactly; numeric owner 0:0).
STAGE="$(mktemp -d)"
trap 'rm -rf "$STAGE"' EXIT
. build/stage.sh
threeu_stage source "$STAGE/$PAYLOAD_REL"
find "$STAGE" -type d -exec chmod 755 {} +
find "$STAGE" -type f -exec chmod 644 {} \;
chmod 755 "$STAGE/$PAYLOAD_REL/scripts/3u" "$STAGE/$PAYLOAD_REL/scripts/pull-image" "$STAGE/$PAYLOAD_REL/scripts/ab-post-run" "$STAGE/$PAYLOAD_REL/scripts/plugin-post-hook"
# emhttp_event runs only executable event scripts
chmod 755 "$STAGE/$PAYLOAD_REL/event/stopping"

# Stamp the plugin's own version constant with the same $VERSION the manifest
# gets (the 3u.plg <!ENTITY version> by default), so the packaged plugin
# reports the version it was installed as. The checkout copy can drift; the
# install verify gate compares `3u version` against this value.
HELPERS="$STAGE/$PAYLOAD_REL/include/helpers.php"
perl -pi -e "s/define\\('THREEU_VERSION', '[^']*'/define('THREEU_VERSION', '$VERSION'/" "$HELPERS"
grep -q "define('THREEU_VERSION', '$VERSION')" "$HELPERS" \
  || { echo 'FATAL: cannot stamp THREEU_VERSION into the packaged helpers.php' >&2; exit 1; }
echo "stamped THREEU_VERSION=$VERSION into the packaged include/helpers.php"

# prune files not in the manifest: the package holds nothing else
MANIFEST=("${CORE[@]}" "${FRONTEND[@]}")
while IFS= read -r f; do
  rel="${f#"$STAGE"/}"
  if [ ! -f "$STAGE/$rel" ] || [ -L "$f" ]; then continue; fi
  keep=0
  for m in "${MANIFEST[@]}"; do [ "$m" = "$rel" ] && keep=1 && break; done
  if [ "$keep" = 0 ]; then echo "pruning extra payload file: $rel"; rm -f "$f"; fi
done < <(find "$STAGE" -type f)
# The prune removes files only, so a payload directory that held nothing but
# pruned files (the controller's fragment tree) would ship as an empty package
# entry and land on the server as an empty directory.
find "$STAGE" -mindepth 1 -type d -empty -delete

echo "== txz =="
NAME="3u-$VERSION-x86_64-1"
mkdir -p dist
# COPYFILE_DISABLE and --no-xattrs keep macOS tar from packing ._* AppleDouble
# files and Apple extended attributes; GNU tar ignores the first, accepts the second
COPYFILE_DISABLE=1 tar --no-xattrs --numeric-owner --owner=0 --group=0 -cJf "dist/$NAME.txz" -C "$STAGE" .
echo "dist/$NAME.txz"

# macOS tar hides ._* entries from its own listing, so check the raw archive too
if xz -dc "dist/$NAME.txz" | LC_ALL=C grep -aqE '(^|/)\._[^/]|LIBARCHIVE\.xattr|SCHILY\.xattr'; then
  echo "txz carries macOS metadata (._* files or extended attributes)"; exit 1
fi

# txz listing must match the manifest exactly (no extras, no missing; dirs excluded)
LISTING=$(tar -tf "dist/$NAME.txz" | sed -e '/^\.\/$/d' -e 's#^\./##' -e '/\/$/d' | LC_ALL=C sort)
EXPECTED=$(printf '%s\n' "${MANIFEST[@]}" | LC_ALL=C sort)
if [ "$LISTING" != "$EXPECTED" ]; then
  echo "txz listing mismatch:"; diff <(echo "$EXPECTED") <(echo "$LISTING") || true
  exit 1
fi
echo "txz listing == manifest (${#MANIFEST[@]} files)"

echo "== plg stamp =="
SHA256=$(sha256sum "dist/$NAME.txz" | cut -d' ' -f1)
sed -e "s/<!ENTITY version \"[^\"]*\">/<!ENTITY version \"$VERSION\">/" \
    -e "s/<!ENTITY sha256 \"[^\"]*\">/<!ENTITY sha256 \"$SHA256\">/" \
    3u.plg > dist/3u.plg

# package self-checks
"$PHP" -r '
$raw = file_get_contents("dist/3u.plg");
$xml = @simplexml_load_string($raw);
if ($xml === false) { fwrite(STDERR, "dist/3u.plg not well-formed\n"); exit(1); }
$ver = (string)$xml["version"]; $min = (string)$xml["min"];
if (preg_match("/<!ENTITY sha256 \"([0-9a-f]{64})\">/", $raw, $m)) $sha256ent = $m[1];
foreach (["name","version","pluginURL","min","launch"] as $a) {
  if ((string)($xml[$a] ?? "") === "") { fwrite(STDERR, "missing attr $a\n"); exit(1); }
}
if ($min !== "7.0.0") { fwrite(STDERR, "min must be 7.0.0\n"); exit(1); }
foreach ($xml->FILE as $f) {
  $n = (string)$f["Name"];
  if (str_contains($n, ".txz")) {
    if (!str_contains($n, "3u-$ver-x86_64-1")) { fwrite(STDERR, "FILE Name version mismatch: $n vs $ver\n"); exit(1); }
    if ((string)$f->SHA256 !== $sha256ent) { fwrite(STDERR, "FILE SHA256 != stamped sha256 entity\n"); exit(1); }
    if (!str_contains((string)$f->URL, "3u-$ver-x86_64-1.txz")) { fwrite(STDERR, "FILE URL version mismatch\n"); exit(1); }
  }
}
$changes = (string)$xml->CHANGES;
// A same-day build (2026.11.01b) carries the release notes of its date: the
// letter marks another build that day, not a new changelog entry.
$chkey = $ver;
if (preg_match("~^([0-9]{4}[.][0-9]{2}[.][0-9]{2})[a-z]$~", $chkey, $m)) $chkey = $m[1];
if (!str_contains($changes, "###$chkey")) { fwrite(STDERR, "CHANGES lacks a section for $chkey\n"); exit(1); }
echo "plg self-check ok: version=$ver min=$min sha256=$sha256ent\n";
'
echo "== dist =="
ls -la dist/
echo "build ok: dist/$NAME.txz + dist/3u.plg (version $VERSION)"
