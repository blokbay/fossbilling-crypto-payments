#!/bin/sh
# Builds the installable ZIP: the contents of Blokbay/ at the root, as the FOSSBilling extension directory expects.
set -e
cd "$(dirname "$0")"
VERSION=$(php -r 'echo json_decode(file_get_contents("Blokbay/manifest.json"), true)["version"];')
cp README.md LICENSE Blokbay/
mkdir -p dist
rm -f "dist/blokbay-fossbilling-$VERSION.zip"
(cd Blokbay && TZ=UTC find . -type f -exec touch -t 202612010000 {} + && find . -type f | LC_ALL=C sort | zip -X -q "../dist/blokbay-fossbilling-$VERSION.zip" -@)
shasum -a 256 "dist/blokbay-fossbilling-$VERSION.zip"
