#!/bin/sh
# Rebuild gamedig.bundle.mjs from a GameDig release. Needs node + npm and network (dev machine only; the panel never runs this).
# Usage: protocol/gamedig/build.sh [version]     (default: the version in VERSION)
set -e
here=$(cd "$(dirname "$0")" && pwd)
ver=${1:-$(sed -n 's/^gamedig \([0-9.]*\).*/\1/p' "$here/VERSION")}
tmp=$(mktemp -d)
cd "$tmp"
npm init -y >/dev/null
npm i "gamedig@$ver" esbuild >/dev/null
npx esbuild node_modules/gamedig/lib/index.js --bundle --platform=node --format=esm --outfile="$here/gamedig.bundle.mjs" \
	--banner:js="import {createRequire as __cr} from 'module'; const require=__cr(import.meta.url);"
cp node_modules/gamedig/LICENSE "$here/LICENSE"
echo "gamedig $ver (MIT), bundled with esbuild. Rebuild with protocol/gamedig/build.sh" > "$here/VERSION"
rm -rf "$tmp"
echo "built gamedig $ver"
