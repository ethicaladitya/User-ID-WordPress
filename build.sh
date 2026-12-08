#!/usr/bin/env bash
# Build the wordpress.org zip: build/user-id.zip (top folder user-id/), only what ships.
set -euo pipefail
cd "$(dirname "$0")"
rm -rf build && mkdir -p build/user-id
cp -R LICENSE readme.txt user-id.php includes assets build/user-id/
(cd build && zip -qr user-id.zip user-id)
echo "build/user-id.zip ($(unzip -l build/user-id.zip | tail -1 | awk '{print $2}') files)"
