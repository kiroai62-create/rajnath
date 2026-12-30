#!/usr/bin/env bash
# Builds engine/bin/arj-ephem against Swiss Ephemeris 2.10.03 (AGPL-3.0) and fetches the
# 1800–2400 CE ephemeris files. Usage: engine/build.sh [swisseph-source-dir]
# Every download is pinned to a commit and checked against a SHA-256 below; a mismatch stops the build.
set -euo pipefail
HERE="$(cd "$(dirname "$0")" && pwd)"
SRC="${1:-$HERE/swisseph}"
# Tag v2.10.03 = commit 175e1fcb…; the ephemeris files are taken from master at 7311318f… (same files as before).
SWE_COMMIT=175e1fcb3108bcd5c0d146c803f51dcf23508012
SWE_SRC_SHA256=3fc81e72be98d4de80e9bf56fa6c6d1368327ee23f99db7415341f3b60e5f466
EPHE_COMMIT=7311318f62f59e7b91d2021415d80cbcd86579e0
ephe_sha256() {
  case "$1" in
    sepl_18.se1) echo 9f057b316b1890a7f9340d0bf92db96edbab4939dbcc54762b62f6a70a059eb0 ;;
    semo_18.se1) echo 1ca07bd67c24374d77226180c20a4f9996cba013697894810518e7eb582ca4f7 ;;
    seas_18.se1) echo 911a60ed2d706049dab426c03ebc58978fbef20ffd22f9ad957daa2a721e7d89 ;;
  esac
}
# Downloads $1 to $2 and checks it against SHA-256 $3 (the file is removed if it does not match).
fetch() {
  curl -fsSL --retry 3 -o "$2.part" "$1"
  if ! echo "$3  $2.part" | sha256sum -c --status; then
    rm -f "$2.part"
    echo "checksum mismatch for $1 — refusing to use it" >&2
    exit 1
  fi
  mv "$2.part" "$2"
}
if [ ! -f "$SRC/swephexp.h" ]; then
  mkdir -p "$SRC"
  TMP=$(mktemp -d); trap 'rm -rf "$TMP"' EXIT
  fetch "https://github.com/aloistr/swisseph/archive/$SWE_COMMIT.tar.gz" "$TMP/swisseph.tar.gz" "$SWE_SRC_SHA256"
  tar xzf "$TMP/swisseph.tar.gz" -C "$SRC" --strip-components=1
fi
[ -f "$SRC/libswe.a" ] || make -s -C "$SRC" libswe.a
mkdir -p "$HERE/bin" "$HERE/ephe"
gcc -O2 -Wall -Wextra -o "$HERE/bin/arj-ephem" "$HERE/arj-ephem.c" -I"$SRC" "$SRC/libswe.a" -lm -ldl
for f in sepl_18.se1 semo_18.se1 seas_18.se1; do
  if [ -f "$HERE/ephe/$f" ]; then
    # files already present (local builds) are checked too
    echo "$(ephe_sha256 "$f")  $HERE/ephe/$f" | sha256sum -c --status || { echo "$HERE/ephe/$f does not match the pinned checksum" >&2; exit 1; }
  else
    fetch "https://raw.githubusercontent.com/aloistr/swisseph/$EPHE_COMMIT/ephe/$f" "$HERE/ephe/$f" "$(ephe_sha256 "$f")"
  fi
done
echo "built $HERE/bin/arj-ephem"
