#!/bin/bash
# Tests for the mod engine (engine/gse_mod.sh) with a pretend game folder and local archives:
# install, update with kept files, game update, uninstall back to the original game, config edits,
# a mod that overwrites game files (Oxide), an archive with a top folder (Valheim pack) and refusals.
ENGINE="$(cd "$(dirname "$0")/.." && pwd)/engine/gse_mod.sh"
T="$(mktemp -d)"
trap 'rm -rf "$T"' EXIT
fail=0
check() { if eval "$2"; then echo "ok $1"; else echo "FAIL $1"; fail=$((fail + 1)); fi; }
listing() { (cd "$1" && find . -type f -exec sha256sum {} + | sort); }

# The pretend game.
G="$T/home/gamefiles"
mkdir -p "$G/Game_Data/Managed" "$G/Saves"
echo "game dll" > "$G/Game_Data/Managed/Assembly-CSharp.dll"
echo "game exe" > "$G/server.x86_64"
printf '<?xml version="1.0"?>\n<ServerSettings>\n  <property name="ServerPort" value="2000"/>\n  <property name="EACEnabled" value="true"/>\n</ServerSettings>\n' > "$G/serverconfig.xml"
printf '[General]\nname = test\n' > "$G/game.ini"
printf 'line one\nremove me\nline three\n' > "$G/notes.txt"
echo "world" > "$G/Saves/world.dat"
echo "old file" > "$G/delete_me.txt"
BASE="$(listing "$G")"

# Mod version 1: a loader with a config, a script, a file that replaces a game DLL.
mkdir -p "$T/src1/Pack/BepInEx/config" "$T/src1/Pack/Game_Data/Managed"
echo "loader 1" > "$T/src1/Pack/loader.dll"
echo "default cfg" > "$T/src1/Pack/BepInEx/config/BepInEx.cfg"
echo "patched dll 1" > "$T/src1/Pack/Game_Data/Managed/Assembly-CSharp.dll"
printf '#!/bin/sh\nexecutable_name=""\n' > "$T/src1/Pack/run.sh"
echo "old only" > "$T/src1/Pack/v1_only.txt"
echo "readme" > "$T/src1/README.md"
(cd "$T/src1" && zip -qr "$T/mod1.zip" .)
# Version 2: v1_only.txt is gone, the loader and the config changed.
cp -r "$T/src1" "$T/src2"; rm "$T/src2/Pack/v1_only.txt"
echo "loader 2" > "$T/src2/Pack/loader.dll"; echo "new default cfg" > "$T/src2/Pack/BepInEx/config/BepInEx.cfg"
(cd "$T/src2" && zip -qr "$T/mod2.zip" .)

J="$T/home/content/7"
mkjob() {
	rm -rf "$J/steps"; mkdir -p "$J/steps"
	cp "$ENGINE" "$J/gse_mod.sh"
	cat > "$J/mod.env" <<ENV
GAME_ROOT='$G'
SOURCE_TYPE='download'
SOURCE_URL='file://$1'
SOURCE_SHA256='${2:-}'
SOURCE_SUBFOLDER='Pack'
TARGET='.'
REAPPLY_AFTER_GAME_UPDATE='1'
EXE='server.x86_64'
GSE_OS='linux'
MOD_NAME='test mod'
ENV
	printf 'BepInEx/config/*\n' > "$J/keep.txt"
	printf 'BepInEx\n' > "$J/remove.txt"
	cat > "$J/steps/after_install.sh" <<'STEPS'
gse_set_line 'run.sh' '^executable_name=' 'executable_name="server.x86_64"'
gse_chmod 'run.sh' '755'
gse_set_property 'serverconfig.xml' 'EACEnabled' 'false'
gse_set_property 'serverconfig.xml' 'ModSetting' '42'
gse_set_ini 'game.ini' 'General' 'mods' 'on'
gse_set_ini 'game.ini' 'Mod' 'level' '3'
gse_add_line 'notes.txt' 'after' '^line one$' 'added by mod'
gse_remove_line 'notes.txt' '^remove me$'
gse_delete 'delete_me.txt'
STEPS
	printf 'gse_add_line %s %s %s %s\n' "'notes.txt'" "'end'" "''" "'after game update'" > "$J/steps/after_game_update.sh"
}
run() { bash "$J/gse_mod.sh" "$J" "$1"; }

mkjob "$T/mod1.zip"
run install
check "install finishes" '[ "$(cat "$J/status")" = installed ]'
check "files come from the archive folder Pack only" '[ -f "$G/loader.dll" ] && [ ! -e "$G/README.md" ] && [ ! -e "$G/Pack" ]'
check "the replaced game file is backed up" '[ "$(cat "$J/backup/files/Game_Data/Managed/Assembly-CSharp.dll")" = "game dll" ]'
check "set_line set the executable" 'grep -qx "executable_name=\"server.x86_64\"" "$G/run.sh"'
check "chmod made run.sh executable" '[ -x "$G/run.sh" ]'
check "set_property changed EACEnabled" 'grep -q "name=\"EACEnabled\" value=\"false\"" "$G/serverconfig.xml"'
check "set_property added a new property before the closing tag" '[ "$(tail -2 "$G/serverconfig.xml" | head -1)" = "  <property name=\"ModSetting\" value=\"42\"/>" ]'
check "set_ini added keys and a section" 'grep -qx "mods = on" "$G/game.ini" && grep -qx "\[Mod\]" "$G/game.ini"'
check "add_line and remove_line" '[ "$(cat "$G/notes.txt")" = "$(printf "line one\nadded by mod\nline three")" ]'
check "delete moved the file to the backup" '[ ! -e "$G/delete_me.txt" ] && [ -e "$J/backup/deleted/delete_me.txt" ]'

# The customer edits the config, then the mod is updated.
echo "customer cfg" > "$G/BepInEx/config/BepInEx.cfg"
mkjob "$T/mod2.zip"
run update
check "update finishes" '[ "$(cat "$J/status")" = installed ]'
check "update brings the new loader" '[ "$(cat "$G/loader.dll")" = "loader 2" ]'
check "update keeps the customer config" '[ "$(cat "$G/BepInEx/config/BepInEx.cfg")" = "customer cfg" ]'
check "update removes a file the new version dropped" '[ ! -e "$G/v1_only.txt" ]'
check "edits are not doubled by the update" '[ "$(grep -c "added by mod" "$G/notes.txt")" = 1 ] && [ "$(grep -c "ModSetting" "$G/serverconfig.xml")" = 1 ]'

# A game update puts the original DLL back; the mod's game_update puts the mod's one back.
echo "game dll v2" > "$G/Game_Data/Managed/Assembly-CSharp.dll"
run game_update
check "game update: the mod file is put back" '[ "$(cat "$G/Game_Data/Managed/Assembly-CSharp.dll")" = "patched dll 1" ]'
check "game update: the new game file is the backup now" '[ "$(cat "$J/backup/files/Game_Data/Managed/Assembly-CSharp.dll")" = "game dll v2" ]'
check "game update steps ran" 'grep -qx "after game update" "$G/notes.txt"'

# Uninstall: back to the game as it was (with the game update's DLL, which is the game's own now).
run uninstall
check "uninstall finishes" '[ "$(cat "$J/status")" = uninstalled ]'
sed -i '/after game update/d' "$G/notes.txt"   # the game-update step is an admin step with no undo
echo "game dll" > "$T/expected_dll"
check "the game DLL from the game update is restored" '[ "$(cat "$G/Game_Data/Managed/Assembly-CSharp.dll")" = "game dll v2" ]'
echo "game dll" > "$G/Game_Data/Managed/Assembly-CSharp.dll"
check "after uninstall the game folder is exactly as before" '[ "$(listing "$G")" = "$BASE" ]'

# Refusals.
mkjob "$T/mod1.zip" "0000000000000000000000000000000000000000000000000000000000000000"
run install
check "a wrong checksum stops the install" '[[ "$(cat "$J/status")" == failed:*checksum* ]] && [ ! -e "$G/loader.dll" ]'
mkjob "$T/mod1.zip"
echo "gse_set_line '../outside.txt' 'x' 'y'" > "$J/steps/after_install.sh"
run install
check "a path outside the game folder is refused" '[[ "$(cat "$J/status")" == failed:*not\ allowed* ]] && [ ! -e "$T/home/outside.txt" ]'
check "the lock is released after a failure" '[ ! -e "$J/lock" ]'

exit $fail
