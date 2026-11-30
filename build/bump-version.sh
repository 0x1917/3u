#!/bin/bash
# Next build version for 3U: CalVer of the day the package is BUILT.
#
#   build/bump-version.sh 2026.11.04b                  -> 2026.11.12   (built 2026-11-12)
#   build/bump-version.sh 2026.11.12                   -> 2026.11.12a  (second build that day)
#   build/bump-version.sh 2026.11.12a 2026.11.12       -> 2026.11.12b
#
# The date is the BUILD day, never a carried-over one. The first build of a day
# is the bare date; later builds that day add a letter, a to z. This is the
# LimeTech convention (`plugin` usage text: "2014.02.18a"), and it is the only
# suffix that sorts: Unraid compares plugin versions as strings (strcmp), so a
# numeric counter breaks at ten (2026.11.12.10 sorts before 2026.11.12.9) and
# the plugin manager would never offer that build. A letter after the date
# sorts after the bare date.
#
# $2 overrides the date (YYYY.MM.DD). The test suite uses it to pin "today"; a
# real build never passes it and takes the host's own date.
#
# The version must stay acceptable to Slackware package tools, which derive the
# package NAME by splitting the filename tag-version-arch-build on hyphens. A
# version carrying a hyphen (`2026.11.01-v1`) makes upgradepkg read the package
# as `3u-2026.11.01` version `v1`: it installs as a SECOND package beside the
# real one (verified on the test server: "would not be upgraded (no installed
# package named 3u-2026.11.01)"). A letter keeps the name intact.
set -u

version="${1:-}"
today="${2:-$(date +%Y.%m.%d)}"

case "$version" in
  [0-9][0-9][0-9][0-9].[0-9][0-9].[0-9][0-9])
    datepart="$version"; letter='' ;;
  [0-9][0-9][0-9][0-9].[0-9][0-9].[0-9][0-9][a-z])
    datepart="${version%?}"; letter="${version#"$datepart"}" ;;
  *) echo "bump-version: '$version' is not YYYY.MM.DD or YYYY.MM.DDx" >&2; exit 2 ;;
esac

case "$today" in
  [0-9][0-9][0-9][0-9].[0-9][0-9].[0-9][0-9]) ;;
  *) echo "bump-version: build date '$today' is not YYYY.MM.DD" >&2; exit 2 ;;
esac

if [ "$datepart" != "$today" ]; then
  printf '%s\n' "$today"
elif [ -z "$letter" ]; then
  printf '%sa\n' "$today"
elif [ "$letter" = z ]; then
  echo "bump-version: '$version' is the last build letter of $today; pass --version" >&2; exit 2
else
  printf '%s%s\n' "$today" "$(echo "$letter" | tr 'a-y' 'b-z')"
fi
