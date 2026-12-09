#!/usr/bin/env bash
# Copies the master install/game-prereqs.json into the agent repos so each agent installs from, and checks against, the same list.
set -euo pipefail
here="$(cd "$(dirname "$0")" && pwd)"
root="${GSE_PROJECTS:-/home/dev/projects}"
for dest in "$root/gse-agent-linux/game-prereqs.json" "$root/gse-agent-windows/game-prereqs.json"; do
	[ -d "$(dirname "$dest")" ] || { echo "skip (no repo): $dest"; continue; }
	cp "$here/game-prereqs.json" "$dest" && echo "copied -> $dest"
done
