#!/bin/bash
# Provision a no-root PHP 8.4 CLI under tools/php-root/ for development on a
# Linux x86_64 host (no php package installed, no composer). The packages come
# from the Debian pool; the script handles pool version drift by re-listing the
# pool directory and pinning the newest trixie (deb13u<n>) build. Every shared
# library PHP links that a host may lack ships here too: Ubuntu 26.04 carries
# only libxml2.so.16, while Debian's PHP needs libxml2.so.2.
set -euo pipefail
cd "$(dirname "$0")"

BASE="http://deb.debian.org/debian/pool/main"
mkdir -p php-root

# Resolve the newest trixie build of a package in its pool directory (Debian
# drops a superseded build, so a pin goes stale), falling back to the pinned
# version below when listing fails.
resolve() { # <poolpath> <pkgname> <pinned-file>
  local pool="$1" pkg="$2" pinned="$3" latest
  latest=$(curl -sL --max-time 30 "$BASE/$pool/" \
    | grep -o "href=\"[^\"]*amd64\.deb\"" | cut -d'"' -f2 \
    | grep -E "^${pkg}_[0-9].*[~+]deb13u[0-9]+_" | sort -V | tail -1 || true)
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

# tools/php wrapper
cat > php <<'EOF'
#!/bin/bash
ROOT="$(cd "$(dirname "$0")" && pwd)/php-root"
LD_LIBRARY_PATH="$ROOT/usr/lib/x86_64-linux-gnu" \
  exec "$ROOT/usr/bin/php8.4" \
    -d extension_dir="$ROOT/usr/lib/php/20240924" \
    -d extension=simplexml -d extension=dom -d extension=curl "$@"
EOF
chmod +x php

./php -v
./php -r 'foreach (["simplexml","dom","curl","json","date","pcre"] as $e) { $x = extension_loaded($e) ? "ok" : "MISSING"; echo str_pad($e, 12), $x, PHP_EOL; }'
echo "provisioned: tools/php"
