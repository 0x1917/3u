#!/bin/bash
# Prepare a release: stamp the next version into 3u.plg and helpers.php, and add
# a CHANGES entry for it. Nothing is committed, built, or deployed; commit the
# result and push it to master, and CI tags and publishes the release.
#
#   build/prepare-release.sh [--dry-run] [--version VERSION]
#
# The version is today's date, or the next letter if today already has a
# release (build/bump-version.sh). The entry lists the subject of every commit
# since the last release, under a ###<date> heading. A second release the same
# day adds its lines to that day's section, because the build and the release
# notes read one section per date.
set -euo pipefail
cd "$(dirname "$0")/.."

PLG=3u.plg
HELPERS=source/include/helpers.php
DRY_RUN=0
PIN=''

fail() { printf 'prepare-release: %s\n' "$*" >&2; exit 2; }

while [ $# -gt 0 ]; do
  case "$1" in
    --dry-run)   DRY_RUN=1; shift ;;
    --version)   [ $# -ge 2 ] || fail "--version needs a value"; PIN="$2"; shift 2 ;;
    --version=*) PIN="${1#*=}"; shift ;;
    -h|--help)   sed -n '2,12p' "$0" | sed 's/^# \{0,1\}//'; exit 0 ;;
    *)           fail "unknown option: $1" ;;
  esac
done

CUR="$(sed -n 's/^<!ENTITY version "\([^"]*\)">.*/\1/p' "$PLG" | head -1)"
[ -n "$CUR" ] || fail "no <!ENTITY version \"...\"> line in $PLG"

# An untagged version is a release that is prepared but not published yet.
# Preparing again would skip a version and repeat the notes.
git rev-parse -q --verify "refs/tags/$CUR" >/dev/null \
  || fail "$CUR has no release tag, so it is already prepared. Push it to master to publish it, or run 'git fetch --tags' if the tag is missing locally."

NOTES="$(git log --no-merges --format='- %s' "$CUR..HEAD")"
[ -n "$NOTES" ] || fail "nothing is committed since $CUR"
# 3u.plg is XML: a commit subject may hold & or <
NOTES="$(printf '%s\n' "$NOTES" | sed -e 's/&/\&amp;/g' -e 's/</\&lt;/g' -e 's/>/\&gt;/g')"

if [ -n "$PIN" ]; then
  [[ "$PIN" =~ ^[0-9]{4}\.[0-9]{2}\.[0-9]{2}[a-z]?$ ]] || fail "'$PIN' is not YYYY.MM.DD or YYYY.MM.DDx"
  # Unraid offers an update only when the new version sorts after the old one
  [ "$(printf '%s\n%s\n' "$CUR" "$PIN" | LC_ALL=C sort | tail -1)" = "$PIN" ] && [ "$PIN" != "$CUR" ] \
    || fail "$PIN does not sort after $CUR, so Unraid would never offer it"
  NEXT="$PIN"
else
  NEXT="$(bash build/bump-version.sh "$CUR")" || exit 2
fi
DAY="${NEXT:0:10}"

if [ "$DRY_RUN" = 1 ]; then
  printf 'would prepare %s (from %s); nothing changed\n\n###%s\n%s\n' "$NEXT" "$CUR" "$DAY" "$NOTES"
  exit 0
fi

perl -pi -e "s/<!ENTITY version \"[^\"]*\">/<!ENTITY version \"$NEXT\">/" "$PLG"
perl -pi -e "s/define\\('THREEU_VERSION', '[^']*'\\)/define('THREEU_VERSION', '$NEXT')/" "$HELPERS"
DAY="$DAY" NOTES="$NOTES" perl -0pi -e '
  my ($d, $n) = ($ENV{DAY}, $ENV{NOTES});
  s/^###\Q$d\E\n/###$d\n$n\n/m or s/(<CHANGES>\n)/$1###$d\n$n\n/ or die "no <CHANGES> in 3u.plg\n";
' "$PLG"

grep -q "<!ENTITY version \"$NEXT\">" "$PLG" || fail "could not write $NEXT into $PLG"
grep -q "define('THREEU_VERSION', '$NEXT')" "$HELPERS" || fail "could not write $NEXT into $HELPERS"

printf 'prepared %s (from %s) in %s and %s\n\n###%s\n%s\n\n' "$NEXT" "$CUR" "$PLG" "$HELPERS" "$DAY" "$NOTES"
printf 'Edit the notes in %s if you like, then commit and push to master to publish:\n' "$PLG"
printf '  git commit -am "Release %s" && git push origin HEAD:master\n' "$NEXT"
