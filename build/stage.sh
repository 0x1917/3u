#!/bin/bash
# Lay out source/ the way the plugin installs: the page shells move from
# pages/ to the plugin root (Unraid finds pages with a one-level glob), the
# fragments in javascript/threeu/ are joined, in filename order, into
# javascript/threeu.js, and the 48 px icon from assets/icons/ lands as 3u.png (the
# Plugins-page row icon and the page logo). Sourced by build/build.sh and
# tools/deploy-lib.sh.

threeu_stage() { # <source-dir> <out-dir>
  local src="$1" out="$2" tmpjs
  mkdir -p "$out"
  cp -a "$src/." "$out/"
  if [ -d "$out/pages" ]; then
    mv "$out"/pages/*.page "$out"/
    rmdir "$out/pages"
  fi
  rm -rf "$out/javascript/threeu"
  if [ -d "$src/javascript/threeu" ]; then
    tmpjs="$(mktemp)"
    cat "$src/javascript/threeu"/*.js > "$tmpjs"
    mv "$tmpjs" "$out/javascript/threeu.js"
  fi
  cp "$src/../assets/icons/3u-icon-48.png" "$out/3u.png"
}
