#!/bin/bash
# Provision a no-root PHP 8.4 CLI under tools/php-root/ for development on a
# Linux x86_64 host (no php package installed, no composer). The packages come
# from the Debian pool; the script handles pool version drift by re-listing the
# pool directory and pinning the newest trixie (deb13u<n>) build. Every shared
# library PHP links that a host may lack ships here too: Ubuntu 26.04 carries
# only libxml2.so.16, while Debian's PHP needs libxml2.so.2.
set -euo pipefail
cd "$(dirname "$0")"

# The packages are Linux x86_64 binaries, unpacked with dpkg. Anywhere else,
# install PHP 8.4+ instead; tools/php uses it before this copy.
if [ "$(uname -s)-$(uname -m)" != "Linux-x86_64" ] || ! command -v dpkg >/dev/null 2>&1; then
  echo "provision-php: needs Linux x86_64 with dpkg. Install PHP 8.4 or newer with" >&2
  echo "  the simplexml, dom, and curl extensions instead (macOS: brew install php)." >&2
  exit 1
fi

BASE="http://deb.debian.org/debian/pool/main"
mkdir -p php-root

# Resolve the newest trixie build of a package in its pool directory (Debian
# drops a superseded build, so a pin goes stale), falling back to the pinned
# version below when listing fails.
resolve() { # <poolpath> <pkgname> <pinned-file>
  local pool="$1" pkg="$2" pinned="$3" latest
  latest=$(curl -sL --max-time 30 "$BASE/$pool/" \
    | grep -o "href=\"[^\"]*amd64\.deb\"" | cut -d'"' -f2 \
    | grep -E "^${pkg}_[0-9].*[~+]deb13u[0-9]+_" | LC_ALL=C sort -V | tail -1 || true)
  if [ -n "$latest" ]; then echo "$pool/$latest"; else echo "$pool/$pinned"; fi
}

fetch() { # <poolpath+file>
  local deb; deb="$(basename "$1")"
  if [ -s "$deb" ] && [ -d php-root ]; then
    echo "have  $deb"
  else
    echo "fetch $1"
    curl -sL --fail -O "$BASE/$1"
  fi
  dpkg -x "$deb" php-root/
}

fetch "$(resolve 'p/php8.4' 'php8.4-cli' 'php8.4-cli_8.4.26-1~deb13u1_amd64.deb')"
fetch "$(resolve 'p/php8.4' 'php8.4-common' 'php8.4-common_8.4.26-1~deb13u1_amd64.deb')"
fetch "$(resolve 'p/php8.4' 'php8.4-xml' 'php8.4-xml_8.4.26-1~deb13u1_amd64.deb')"
fetch "$(resolve 'p/php8.4' 'php8.4-curl' 'php8.4-curl_8.4.26-1~deb13u1_amd64.deb')"
fetch "$(resolve 'libs/libsodium' 'libsodium23' 'libsodium23_1.0.18-1+deb13u1_amd64.deb')"
fetch "$(resolve 'a/argon2' 'libargon2-1' 'libargon2-1_0~20190702+dfsg-6_amd64.deb')"
fetch "$(resolve 'libx/libxml2' 'libxml2' 'libxml2_2.12.7+dfsg+really2.9.14-2.1+deb13u3_amd64.deb')"

# Check the unpacked copy itself: tools/php would prefer a system PHP.
P="php-root/usr/bin/php8.4"
run() { LD_LIBRARY_PATH="php-root/usr/lib/x86_64-linux-gnu" "$P" -d extension_dir="php-root/usr/lib/php/20240924" \
  -d extension=simplexml -d extension=dom -d extension=curl "$@"; }
run -v
run -r 'foreach (["simplexml","dom","curl","json","date","pcre"] as $e) { $x = extension_loaded($e) ? "ok" : "MISSING"; echo str_pad($e, 12), $x, PHP_EOL; }'
echo "provisioned: tools/php-root"
