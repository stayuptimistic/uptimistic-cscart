#!/bin/sh
# Builds the zip to upload in CS-Cart's add-on manager.
set -e

cd "$(dirname "$0")/.."
mkdir -p build
rm -f build/uptimistic.zip
zip -qr build/uptimistic.zip app design var -x '*.DS_Store'
echo build/uptimistic.zip
