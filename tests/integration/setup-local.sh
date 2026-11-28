#!/usr/bin/env bash
# Disposable WSL/Linux harness. Requires PHP extensions, MariaDB and unzip.
set -euo pipefail
root=/tmp/iwac-integration

# Everything fetched here runs as root (CI calls this under sudo), so each
# download is pinned by sha256 and checked before it is unpacked. The Omeka
# hash is the one ci.yml's php job checks; the Typesense ones were computed
# from the dl.typesense.org tarballs. Bump a version and its hash together.
OMEKA_ZIP_SHA256=cc27d1c7aca0209523d19aa285f4a08e29e34950dcc446951a7c1311de348e82
TYPESENSE_TARBALL_SHA256_AMD64=cd791605e7c6cc7be457794f534cd4b9f9d361781adb10e40020efc22840ebc3
TYPESENSE_TARBALL_SHA256_ARM64=a9b9d6e2927c863900306290e8532c17f66bdff34ef2ad043b24ed4ccec8a6bc

# fetch URL FILE SHA256: download with retries, refuse (and delete) a file
# whose checksum differs.
fetch() {
  curl --fail --location --retry 3 --retry-delay 2 "$1" -o "$2"
  if ! echo "$3  $2" | sha256sum -c -; then
    rm -f "$2"
    echo "checksum mismatch for $1" >&2
    exit 1
  fi
}

mkdir -p "$root/typesense/data"
if [ ! -f "$root/omeka-s/vendor/autoload.php" ]; then
  fetch https://github.com/omeka/omeka-s/releases/download/v4.2.1/omeka-s-4.2.1.zip "$root/omeka.zip" "$OMEKA_ZIP_SHA256"
  unzip -qo "$root/omeka.zip" -d "$root"
fi
if ! curl -fsS http://127.0.0.1:18108/health; then
  if [ ! -x "$root/typesense/typesense-server" ]; then
    arch=$(uname -m)
    case "$arch" in
      aarch64) arch=arm64; sha=$TYPESENSE_TARBALL_SHA256_ARM64;;
      x86_64) arch=amd64; sha=$TYPESENSE_TARBALL_SHA256_AMD64;;
      *) exit 2;;
    esac
    fetch "https://dl.typesense.org/releases/30.2/typesense-server-30.2-linux-$arch.tar.gz" "$root/typesense/server.tar.gz" "$sha"
    tar -xzf "$root/typesense/server.tar.gz" -C "$root/typesense"
  fi
  nohup "$root/typesense/typesense-server" --data-dir="$root/typesense/data" --api-key=iwac-disposable-test-key --api-address=127.0.0.1 --api-port=18108 --peering-port=18107 > "$root/typesense.log" 2>&1 < /dev/null &
fi
for attempt in $(seq 1 30); do
  if curl -fsS http://127.0.0.1:18108/health; then break; fi
  sleep 1
done
service mariadb start
mariadb -e 'CREATE DATABASE IF NOT EXISTS iwac_search_test;'
echo 'Disposable services ready; run tests/integration/contracts.php as the MariaDB socket user.'
