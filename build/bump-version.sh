#!/bin/bash
# Prepare a release: stamp the next version into 3u.plg and helpers.php, and add
# a CHANGES entry for it, and commit the two files as "Release <version>".
# Nothing is pushed, built, or deployed; push the commit to master, and CI tags
# and publishes the release. To change the notes, edit 3u.plg and amend.
#
#   build/bump-version.sh [--dry-run] [--version VERSION]
#
# The entry lists the subject of every commit since the last release, under a
# ###<date> heading. A second release the same day adds its lines to that day's
# section, because the build and the release notes read one section per date.
#
# The version is CalVer of the release day:
#
#   2026.11.04b  -> 2026.11.12   (released 2026-11-12)
#   2026.11.12   -> 2026.11.12a  (second release that day)
#   2026.11.12a  -> 2026.11.12b
#
# The first release of a day is the bare date; later ones add a letter, a to z.
# This is the LimeTech convention (`plugin` usage text: "2014.02.18a"), and it
# is the only suffix that sorts: Unraid compares plugin versions as strings
# (strcmp), so a numeric counter breaks at ten (2026.11.12.10 sorts before
# 2026.11.12.9) and the plugin manager would never offer that release.
#
# The version must also stay acceptable to Slackware package tools, which
# derive the package NAME by splitting the filename tag-version-arch-build on
# hyphens. A version carrying a hyphen (`2026.11.01-v1`) makes upgradepkg read
# the package as `3u-2026.11.01` version `v1`, and it installs as a SECOND
# package beside the real one. A letter keeps the name intact.
#
# THREEU_RELEASE_DATE (YYYY.MM.DD) overrides today's date; the tests pin it.
set -euo pipefail
cd "$(dirname "$0")/.."

PLG=3u.plg
HELPERS=source/include/helpers.php
DRY_RUN=0
PIN=''

fail() { printf 'bump-version: %s\n' "$*" >&2; exit 2; }

while [ $# -gt 0 ]; do
  case "$1" in
    --dry-run)   DRY_RUN=1; shift ;;
    --version)   [ $# -ge 2 ] || fail "--version needs a value"; PIN="$2"; shift 2 ;;
    --version=*) PIN="${1#*=}"; shift ;;
    -h|--help)   sed -n '2,10p' "$0" | sed 's/^# \{0,1\}//'; exit 0 ;;
    *)           fail "unknown option: $1" ;;
  esac
done

SHAPE='^[0-9]{4}\.[0-9]{2}\.[0-9]{2}[a-z]?$'

CUR="$(sed -n 's/^<!ENTITY version "\([^"]*\)">.*/\1/p' "$PLG" | head -1)"
[ -n "$CUR" ] || fail "no <!ENTITY version \"...\"> line in $PLG"
[[ "$CUR" =~ $SHAPE ]] || fail "the $PLG version '$CUR' is not YYYY.MM.DD or YYYY.MM.DDx"

# An untagged version is a release that is prepared but not published yet.
# Bumping again would skip a version and repeat the notes.
git rev-parse -q --verify "refs/tags/$CUR" >/dev/null \
  || fail "$CUR has no release tag, so it is already prepared. Push it to master to publish it, or run 'git fetch --tags' if the tag is missing locally."

# The release commit takes these two files whole, so they must hold nothing else
git diff --quiet HEAD -- "$PLG" "$HELPERS" \
  || fail "$PLG or $HELPERS has uncommitted changes; commit or discard them first"

NOTES="$(git log --no-merges --format='- %s' "$CUR..HEAD")"
[ -n "$NOTES" ] || fail "nothing is committed since $CUR"
# 3u.plg is XML: a commit subject may hold & or <
NOTES="$(printf '%s\n' "$NOTES" | sed -e 's/&/\&amp;/g' -e 's/</\&lt;/g' -e 's/>/\&gt;/g')"

if [ -n "$PIN" ]; then
  [[ "$PIN" =~ $SHAPE ]] || fail "'$PIN' is not YYYY.MM.DD or YYYY.MM.DDx"
  NEXT="$PIN"
else
  today="${THREEU_RELEASE_DATE:-$(date +%Y.%m.%d)}"
  [[ "$today" =~ ^[0-9]{4}\.[0-9]{2}\.[0-9]{2}$ ]] || fail "release date '$today' is not YYYY.MM.DD"
  datepart="${CUR:0:10}"
  letter="${CUR:10}"
  if [ "$datepart" != "$today" ]; then
    NEXT="$today"
  elif [ -z "$letter" ]; then
    NEXT="${today}a"
  elif [ "$letter" = z ]; then
    fail "$CUR is the last letter of $today; pass --version"
  else
    NEXT="$today$(printf '%s' "$letter" | tr 'a-y' 'b-z')"
  fi
fi
# Unraid offers an update only when the new version sorts after the old one
[ "$NEXT" != "$CUR" ] && [ "$(printf '%s\n%s\n' "$CUR" "$NEXT" | LC_ALL=C sort | tail -1)" = "$NEXT" ] \
  || fail "$NEXT does not sort after $CUR, so Unraid would never offer it"
DAY="${NEXT:0:10}"

if [ "$DRY_RUN" = 1 ]; then
  printf 'would bump %s -> %s; nothing changed\n\n###%s\n%s\n' "$CUR" "$NEXT" "$DAY" "$NOTES"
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

git commit -q -m "Release $NEXT" -- "$PLG" "$HELPERS" || fail "could not commit the release"

printf 'committed Release %s (from %s)\n\n###%s\n%s\n\n' "$NEXT" "$CUR" "$DAY" "$NOTES"
printf 'Push it to master to publish:\n  git push origin HEAD:master\n'
printf 'To change the notes first, edit %s and run: git commit --amend --no-edit %s\n' "$PLG" "$PLG"
