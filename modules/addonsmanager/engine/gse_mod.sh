#!/bin/bash
# GSE mod engine: installs, updates and uninstalls one Server Content item ("mod") on a game server.
# The panel writes a job folder and starts this script on the agent (Linux, or Cygwin bash on
# Windows). Usage: bash gse_mod.sh <job folder> install|update|uninstall|game_update
#
# Job folder (made by the panel, modules/addonsmanager/server_content_mods.php):
#   mod.env           GAME_ROOT, SOURCE_TYPE (download|rsync|none), SOURCE_URL, SOURCE_SHA256,
#                     SOURCE_SUBFOLDER, TARGET, EXE, REAPPLY_AFTER_GAME_UPDATE, GSE_OS, MOD_NAME
#   keep.txt          files an update must not replace (one pattern per line, such as BepInEx/config/*)
#   remove.txt        files and folders the mod makes while the game runs, removed on uninstall
#   steps/<phase>.sh  the admin's steps for before_install, after_install, after_game_update,
#                     before_uninstall and after_uninstall, written as calls to the functions below
# Made by this script:
#   status            running, installed, uninstalled or failed: <reason>
#   log.txt           what was done, shown to the customer
#   manifest.tsv      every file the mod put in the game folder: path, checksum, 1 when it replaced a game file
#   dirs.txt          folders the mod created (removed on uninstall when empty)
#   journal.tsv       every config edit, so uninstall can undo it
#   backup/           game files the mod replaced or deleted, put back on uninstall
#   files/            the mod's own files, kept when they must be put back after a game update

JOB="$1"
ACTION="$2"
cd "$JOB" || exit 1
JOB="$(pwd)"
. "$JOB/mod.env" || exit 1
# Windows: cp -p fails on a C:/ path ("preserving permissions ... Not supported"), so use the Cygwin form.
if command -v cygpath >/dev/null 2>&1; then GAME_ROOT="$(cygpath -u "$GAME_ROOT")"; fi
TAB=$'\t'

gse_log() { echo "$(date '+%Y-%m-%d %H:%M:%S') $*" >> "$JOB/log.txt"; }
gse_fail() { gse_log "FAILED: $*"; echo "failed: $*" > "$JOB/status"; rm -rf "$JOB/lock"; exit 1; }

# A path inside the game folder: relative, no "..", no tab or newline.
gse_path() {
	case "$1" in
		/*|*..*|'') gse_fail "path not allowed: $1" ;;
	esac
	if [[ "$1" == *"$TAB"* || "$1" == *$'\n'* ]]; then gse_fail "path not allowed: $1"; fi
	echo "$GAME_ROOT/$1"
}
gse_sum() { sha256sum "$1" 2>/dev/null | cut -d' ' -f1; }
# Text kept in the journal: base64 on one line, so any characters are safe.
gse_pack() { printf '%s' "$1" | base64 | tr -d '\n'; }
gse_unpack() { printf '%s' "$1" | base64 -d; }
gse_journal() { printf '%s\n' "$*" >> "$JOB/journal.tsv"; }

# ---- Built-in steps. Each one records what it changed, so uninstall can undo it. ----

# Replace the first line matching the pattern (a grep -E pattern) with the value, or add the value
# at the end of the file when no line matches.
gse_set_line() {
	local file; file="$(gse_path "$1")" || exit 1; local match="$2" value="$3"
	[ -f "$file" ] || gse_fail "set_line: $1 not found"
	local num old
	num="$(grep -nE -m1 -- "$match" "$file" | cut -d: -f1)"
	if [ -n "$num" ]; then
		old="$(sed -n "${num}p" "$file")"
		[ "$old" = "$value" ] && { gse_log "set_line $1: already set"; return 0; }
		awk -v n="$num" -v v="$value" 'NR==n{print v; next} {print}' "$file" > "$file.gse_tmp" && cat "$file.gse_tmp" > "$file" && rm -f "$file.gse_tmp"
		gse_journal "set_line${TAB}$1${TAB}$(gse_pack "$old")${TAB}$(gse_pack "$value")"
	else
		printf '%s\n' "$value" >> "$file"
		gse_journal "add_line${TAB}$1${TAB}$(gse_pack "$value")"
	fi
	gse_log "set_line $1: $value"
}

# Add a line once: before or after the first line matching the pattern, or at the end ("end").
gse_add_line() {
	local file; file="$(gse_path "$1")" || exit 1; local where="$2" match="$3" value="$4"
	[ -f "$file" ] || gse_fail "add_line: $1 not found"
	if grep -qxF -- "$value" "$file"; then gse_log "add_line $1: already there"; return 0; fi
	local num=""
	[ "$where" != "end" ] && num="$(grep -nE -m1 -- "$match" "$file" | cut -d: -f1)"
	if [ -z "$num" ]; then
		printf '%s\n' "$value" >> "$file"
	else
		awk -v n="$num" -v v="$value" -v w="$where" 'NR==n && w=="before"{print v} {print} NR==n && w=="after"{print v}' "$file" > "$file.gse_tmp" && cat "$file.gse_tmp" > "$file" && rm -f "$file.gse_tmp"
	fi
	gse_journal "add_line${TAB}$1${TAB}$(gse_pack "$value")"
	gse_log "add_line $1: $value"
}

# Remove every line matching the pattern. Uninstall puts them back after the line that was above them.
gse_remove_line() {
	local file; file="$(gse_path "$1")" || exit 1; local match="$2"
	[ -f "$file" ] || gse_fail "remove_line: $1 not found"
	local num line above
	while num="$(grep -nE -m1 -- "$match" "$file" | cut -d: -f1)"; [ -n "$num" ]; do
		line="$(sed -n "${num}p" "$file")"
		above=""; [ "$num" -gt 1 ] && above="$(sed -n "$((num - 1))p" "$file")"
		sed -i "${num}d" "$file"
		gse_journal "remove_line${TAB}$1${TAB}$(gse_pack "$line")${TAB}$(gse_pack "$above")"
		gse_log "remove_line $1: $line"
	done
}

# XML files with <property name="..." value="..."/> lines (7 Days to Die and others): set the value,
# or add the property before the file's last closing tag.
gse_set_property() {
	local file; file="$(gse_path "$1")" || exit 1; local name="$2" value="$3"
	[ -f "$file" ] || gse_fail "set_property: $1 not found"
	local num old new
	num="$(grep -nE -m1 -- "<property[[:space:]]+name=\"$name\"" "$file" | cut -d: -f1)"
	if [ -n "$num" ]; then
		old="$(sed -n "${num}p" "$file")"
		new="$(printf '%s' "$old" | sed -E "s#value=\"[^\"]*\"#value=\"$(printf '%s' "$value" | sed 's/[#&\\]/\\&/g')\"#")"
		[ "$old" = "$new" ] && { gse_log "set_property $name: already $value"; return 0; }
		awk -v n="$num" -v v="$new" 'NR==n{print v; next} {print}' "$file" > "$file.gse_tmp" && cat "$file.gse_tmp" > "$file" && rm -f "$file.gse_tmp"
		gse_journal "set_line${TAB}$1${TAB}$(gse_pack "$old")${TAB}$(gse_pack "$new")"
	else
		new="  <property name=\"$name\" value=\"$value\"/>"
		num="$(grep -nE '^[[:space:]]*</[A-Za-z_][A-Za-z0-9_.-]*>[[:space:]]*$' "$file" | tail -1 | cut -d: -f1)"
		[ -n "$num" ] || gse_fail "set_property: $1 has no closing tag"
		awk -v n="$num" -v v="$new" 'NR==n{print v} {print}' "$file" > "$file.gse_tmp" && cat "$file.gse_tmp" > "$file" && rm -f "$file.gse_tmp"
		gse_journal "add_line${TAB}$1${TAB}$(gse_pack "$new")"
	fi
	gse_log "set_property $1: $name = $value"
}

# INI files: key = value inside [section] (an empty section is the top of the file).
gse_set_ini() {
	local file; file="$(gse_path "$1")" || exit 1; local section="$2" key="$3" value="$4"
	[ -f "$file" ] || touch "$file"
	local num start end old
	if [ -z "$section" ]; then
		start=0
	else
		start="$(grep -nxF -- "[$section]" "$file" | head -1 | cut -d: -f1)"
		if [ -z "$start" ]; then
			printf '[%s]\n%s = %s\n' "$section" "$key" "$value" >> "$file"
			gse_journal "add_line${TAB}$1${TAB}$(gse_pack "[$section]")"
			gse_journal "add_line${TAB}$1${TAB}$(gse_pack "$key = $value")"
			gse_log "set_ini $1 [$section] $key = $value (new section)"
			return 0
		fi
	fi
	end="$(awk -v s="$start" 'NR>s && /^\[/{print NR; exit}' "$file")"
	[ -z "$end" ] && end=$(( $(wc -l < "$file") + 1 ))
	num="$(awk -v s="$start" -v e="$end" -v k="$key" 'NR>s && NR<e { line=$0; sub(/[ \t]*[=:].*/, "", line); gsub(/^[ \t]+/, "", line); if (line==k) {print NR; exit} }' "$file")"
	if [ -n "$num" ]; then
		old="$(sed -n "${num}p" "$file")"
		awk -v n="$num" -v v="$key = $value" 'NR==n{print v; next} {print}' "$file" > "$file.gse_tmp" && cat "$file.gse_tmp" > "$file" && rm -f "$file.gse_tmp"
		gse_journal "set_line${TAB}$1${TAB}$(gse_pack "$old")${TAB}$(gse_pack "$key = $value")"
	else
		awk -v n="$((end - 1))" -v v="$key = $value" '{print} NR==n{print v}' "$file" > "$file.gse_tmp" && cat "$file.gse_tmp" > "$file" && rm -f "$file.gse_tmp"
		gse_journal "add_line${TAB}$1${TAB}$(gse_pack "$key = $value")"
	fi
	gse_log "set_ini $1 [$section] $key = $value"
}

gse_chmod() {
	local file; file="$(gse_path "$1")" || exit 1
	[ -e "$file" ] || gse_fail "chmod: $1 not found"
	gse_journal "chmod${TAB}$1${TAB}$(stat -c '%a' "$file")"
	chmod "$2" "$file" || gse_fail "chmod $2 $1"
	gse_log "chmod $2 $1"
}

# Copy a file inside the game folder (from the mod's own files: "mod:<path>").
gse_copy() {
	local to; to="$(gse_path "$2")" || exit 1; local from
	case "$1" in
		mod:*) from="$JOB/stage/${1#mod:}" ;;
		*) from="$(gse_path "$1")" || exit 1 ;;
	esac
	[ -f "$from" ] || gse_fail "copy: $1 not found"
	gse_put_file "$from" "$2"
	gse_log "copy $1 -> $2"
}

gse_move() {
	local from to; from="$(gse_path "$1")" || exit 1; to="$(gse_path "$2")" || exit 1
	[ -e "$from" ] || gse_fail "move: $1 not found"
	[ -e "$to" ] && gse_fail "move: $2 already exists"
	mkdir -p "$(dirname "$to")"
	mv "$from" "$to" || gse_fail "move $1 $2"
	gse_journal "move${TAB}$1${TAB}$2"
	gse_log "move $1 -> $2"
}

# Delete a file or folder; it is kept in backup/deleted so uninstall can put it back.
gse_delete() {
	local path; path="$(gse_path "$1")" || exit 1
	[ -e "$path" ] || { gse_log "delete $1: not there"; return 0; }
	mkdir -p "$JOB/backup/deleted/$(dirname "$1")"
	rm -rf "$JOB/backup/deleted/$1"
	mv "$path" "$JOB/backup/deleted/$1" || gse_fail "delete $1"
	gse_journal "delete${TAB}$1"
	gse_log "delete $1"
}

# An admin script: bash lines run in the game folder. On Windows a cmd script runs with cmd.exe.
gse_script() {
	local shell="$1" file="$2"
	gse_log "script ($shell) $file"
	if [ "$shell" = "cmd" ]; then
		( cd "$GAME_ROOT" && cmd /c "$(cygpath -w "$file")" ) >> "$JOB/log.txt" 2>&1 || gse_fail "script $file failed"
	else
		( cd "$GAME_ROOT" && bash "$file" ) >> "$JOB/log.txt" 2>&1 || gse_fail "script $file failed"
	fi
}

gse_run_phase() {
	[ -s "$JOB/steps/$1.sh" ] || return 0
	gse_log "--- $1"
	# shellcheck source=/dev/null
	. "$JOB/steps/$1.sh"
}

# ---- Files ----

# Put one file into the game folder at <rel>. A game file it replaces is backed up once.
gse_put_file() {
	local from="$1" rel="$2" to; to="$(gse_path "$2")" || exit 1
	local had=0
	if [ -e "$to" ] && ! grep -q "^$(printf '%s' "$rel" | sed 's/[][\.*^$]/\\&/g')${TAB}" "$JOB/manifest.tsv" 2>/dev/null; then
		had=1
		if [ ! -e "$JOB/backup/files/$rel" ]; then
			mkdir -p "$JOB/backup/files/$(dirname "$rel")"
			cp -p "$to" "$JOB/backup/files/$rel" || gse_fail "backup $rel"
		fi
	elif [ -e "$JOB/backup/files/$rel" ]; then
		had=1
	fi
	gse_make_dirs "$(dirname "$rel")"
	cp -p "$from" "$to.gse_new" && mv -f "$to.gse_new" "$to" || gse_fail "copy $rel"
	printf '%s\t%s\t%s\n' "$rel" "$(gse_sum "$to")" "$had" >> "$JOB/manifest.new"
}

# Create the folders of a path and remember the ones that were not there.
gse_make_dirs() {
	local rel="$1" part="" piece
	[ "$rel" = "." ] && return 0
	IFS='/' read -r -a pieces <<< "$rel"
	for piece in "${pieces[@]}"; do
		part="${part:+$part/}$piece"
		if [ ! -d "$GAME_ROOT/$part" ]; then
			mkdir "$GAME_ROOT/$part" || gse_fail "mkdir $part"
			echo "$part" >> "$JOB/dirs.txt"
		fi
	done
}

gse_keep() {
	local rel="$1" pattern
	[ -s "$JOB/keep.txt" ] || return 1
	while IFS= read -r pattern; do
		[ -z "$pattern" ] && continue
		# shellcheck disable=SC2053 # the pattern is a glob on purpose
		[[ "$rel" == $pattern ]] && return 0
	done < "$JOB/keep.txt"
	return 1
}

# Download or copy the source into stage/, unpacked.
gse_fetch() {
	rm -rf "$JOB/stage" "$JOB/download"
	mkdir -p "$JOB/stage" "$JOB/download"
	[ "$SOURCE_TYPE" = "none" ] && return 0
	if [ "$SOURCE_TYPE" = "rsync" ]; then
		gse_log "rsync $SOURCE_URL"
		rsync -a "$SOURCE_URL/" "$JOB/stage/" >> "$JOB/log.txt" 2>&1 || gse_fail "rsync $SOURCE_URL"
		return 0
	fi
	local name="${SOURCE_URL%%\?*}"; name="${name##*/}"; [ -z "$name" ] && name="download"
	local file="$JOB/download/$name"
	gse_log "download $SOURCE_URL"
	if command -v curl >/dev/null 2>&1; then
		curl -fsSL --retry 2 -o "$file" "$SOURCE_URL" || gse_fail "download $SOURCE_URL"
	else
		wget -q -O "$file" "$SOURCE_URL" || gse_fail "download $SOURCE_URL"
	fi
	if [ -n "$SOURCE_SHA256" ] && [ "$(gse_sum "$file")" != "$SOURCE_SHA256" ]; then
		gse_fail "checksum of $name does not match"
	fi
	case "$name" in
		*.zip) unzip -q -o "$file" -d "$JOB/stage" || gse_fail "unzip $name" ;;
		*.tar.gz|*.tgz) tar -xzf "$file" -C "$JOB/stage" || gse_fail "untar $name" ;;
		*.tar.xz) tar -xJf "$file" -C "$JOB/stage" || gse_fail "untar $name" ;;
		*.tar.bz2) tar -xjf "$file" -C "$JOB/stage" || gse_fail "untar $name" ;;
		*.tar) tar -xf "$file" -C "$JOB/stage" || gse_fail "untar $name" ;;
		*.7z|*.rar) 7z x -y -o"$JOB/stage" "$file" >/dev/null || gse_fail "unpack $name (7z)" ;;
		*) cp "$file" "$JOB/stage/$name" || gse_fail "copy $name" ;;
	esac
	rm -rf "$JOB/download"
}

# Copy the unpacked files (or the archive's SOURCE_SUBFOLDER) to TARGET in the game folder.
gse_put_all() {
	local base="$JOB/stage"
	[ -n "$SOURCE_SUBFOLDER" ] && base="$JOB/stage/$SOURCE_SUBFOLDER"
	[ -d "$base" ] || gse_fail "the archive has no folder $SOURCE_SUBFOLDER"
	local target="${TARGET:-.}" rel dest
	: > "$JOB/manifest.new"
	while IFS= read -r -d '' file; do
		rel="${file#$base/}"
		dest="$rel"; [ "$target" != "." ] && dest="$target/$rel"
		if [ "$1" = "update" ] && [ -e "$GAME_ROOT/$dest" ] && gse_keep "$dest"; then
			gse_log "kept $dest"
			grep "^$(printf '%s' "$dest" | sed 's/[][\.*^$]/\\&/g')${TAB}" "$JOB/manifest.tsv" >> "$JOB/manifest.new" 2>/dev/null
			continue
		fi
		gse_put_file "$file" "$dest"
	done < <(find "$base" -type f -print0 | sort -z)
	gse_log "files: $(wc -l < "$JOB/manifest.new")"
}

# The steps may change the mod's own files (run_bepinex.sh): the list keeps their checksums as the
# steps left them, so uninstall still knows them as the mod's and an update can tell them apart.
gse_refresh_manifest() {
	local rel sum had
	[ -s "$JOB/manifest.tsv" ] || return 0
	: > "$JOB/manifest.new"
	while IFS="$TAB" read -r rel sum had; do
		[ -e "$GAME_ROOT/$rel" ] && sum="$(gse_sum "$GAME_ROOT/$rel")"
		printf '%s\t%s\t%s\n' "$rel" "$sum" "$had" >> "$JOB/manifest.new"
	done < "$JOB/manifest.tsv"
	mv "$JOB/manifest.new" "$JOB/manifest.tsv"
}

# ---- Undo (uninstall, and before an update re-applies the edits) ----

gse_undo_journal() {
	[ -s "$JOB/journal.tsv" ] || return 0
	local kind a b c file num
	tac "$JOB/journal.tsv" | while IFS="$TAB" read -r kind a b c; do
		file="$GAME_ROOT/$a"
		# A file that is gone (a mod file removed just before) has nothing to undo.
		[ -e "$file" ] || [ "$kind" = "delete" ] || [ "$kind" = "move" ] || continue
		case "$kind" in
			set_line)
				num="$(grep -nxF -m1 -- "$(gse_unpack "$c")" "$file" 2>/dev/null | cut -d: -f1)"
				if [ -n "$num" ]; then
					awk -v n="$num" -v v="$(gse_unpack "$b")" 'NR==n{print v; next} {print}' "$file" > "$file.gse_tmp" && cat "$file.gse_tmp" > "$file" && rm -f "$file.gse_tmp"
					gse_log "undo set_line $a"
				else
					gse_log "undo set_line $a: line was changed since, left as is"
				fi ;;
			add_line)
				num="$(grep -nxF -m1 -- "$(gse_unpack "$b")" "$file" 2>/dev/null | cut -d: -f1)"
				[ -n "$num" ] && sed -i "${num}d" "$file" && gse_log "undo add_line $a" ;;
			remove_line)
				num=""; [ -n "$c" ] && num="$(grep -nxF -m1 -- "$(gse_unpack "$c")" "$file" 2>/dev/null | cut -d: -f1)"
				if [ -n "$num" ]; then
					awk -v n="$num" -v v="$(gse_unpack "$b")" '{print} NR==n{print v}' "$file" > "$file.gse_tmp" && cat "$file.gse_tmp" > "$file" && rm -f "$file.gse_tmp"
				else
					gse_unpack "$b" >> "$file"; echo >> "$file"
				fi
				gse_log "undo remove_line $a" ;;
			chmod) [ -e "$file" ] && chmod "$b" "$file" && gse_log "undo chmod $a" ;;
			move) [ -e "$GAME_ROOT/$b" ] && [ ! -e "$file" ] && mv "$GAME_ROOT/$b" "$file" && gse_log "undo move $b -> $a" ;;
			delete)
				if [ -e "$JOB/backup/deleted/$a" ] && [ ! -e "$file" ]; then
					mkdir -p "$(dirname "$file")"; mv "$JOB/backup/deleted/$a" "$file" && gse_log "undo delete $a"
				fi ;;
		esac
	done
	: > "$JOB/journal.tsv"
}

# Remove the mod's files that are still as the mod left them, and put back the game files they replaced.
gse_remove_files() {
	local rel sum had file kept=0
	[ -s "$JOB/manifest.tsv" ] || return 0
	while IFS="$TAB" read -r rel sum had; do
		file="$GAME_ROOT/$rel"
		if [ -e "$file" ] && [ "$(gse_sum "$file")" != "$sum" ] && [ "$had" != "1" ]; then
			gse_log "kept $rel: changed since it was installed"
			kept=$((kept + 1))
			continue
		fi
		if [ -e "$JOB/backup/files/$rel" ]; then
			cp -p "$JOB/backup/files/$rel" "$file" && gse_log "restored $rel"
		else
			rm -f "$file"
		fi
	done < "$JOB/manifest.tsv"
	if [ -s "$JOB/dirs.txt" ]; then
		sort -r "$JOB/dirs.txt" | while IFS= read -r rel; do rmdir "$GAME_ROOT/$rel" 2>/dev/null; done
	fi
	gse_log "files removed; $kept changed by the customer were kept"
}

# Files and folders the mod made while the game ran (remove.txt patterns, such as BepInEx).
gse_remove_made() {
	local pattern path
	[ -s "$JOB/remove.txt" ] || return 0
	shopt -s nullglob dotglob
	while IFS= read -r pattern; do
		[ -z "$pattern" ] && continue
		gse_path "$pattern" >/dev/null || exit 1
		for path in "$GAME_ROOT"/$pattern; do
			rm -rf "$path" && gse_log "removed ${path#"$GAME_ROOT"/}"
		done
	done < "$JOB/remove.txt"
	shopt -u nullglob dotglob
}

# ---- Actions ----

mkdir "$JOB/lock" 2>/dev/null || { echo "busy"; exit 1; }
echo "running" > "$JOB/status"
gse_log "=== $ACTION $MOD_NAME on $GSE_OS"
[ -d "$GAME_ROOT" ] || gse_fail "game folder $GAME_ROOT not found"
export GAME_ROOT EXE GSE_OS

case "$ACTION" in
	install|update)
		gse_fetch
		gse_run_phase before_install
		# Files of the old version that the new one no longer has are removed now, while the list still
		# knows them as the mod left them (before the edits are undone).
		if [ -s "$JOB/manifest.tsv" ]; then
			base="$JOB/stage"; [ -n "$SOURCE_SUBFOLDER" ] && base="$JOB/stage/$SOURCE_SUBFOLDER"
			: > "$JOB/manifest.old"
			while IFS="$TAB" read -r rel sum had; do
				src="$base/$rel"; [ "${TARGET:-.}" != "." ] && src="$base/${rel#"$TARGET"/}"
				[ -f "$src" ] || printf '%s\t%s\t%s\n' "$rel" "$sum" "$had" >> "$JOB/manifest.old"
			done < "$JOB/manifest.tsv"
			if [ -s "$JOB/manifest.old" ]; then
				cp "$JOB/manifest.tsv" "$JOB/manifest.keep"; mv "$JOB/manifest.old" "$JOB/manifest.tsv"
				gse_remove_files
				mv "$JOB/manifest.keep" "$JOB/manifest.tsv"
			fi
			rm -f "$JOB/manifest.old"
		fi
		gse_undo_journal
		gse_put_all "$ACTION"
		mv "$JOB/manifest.new" "$JOB/manifest.tsv"
		gse_run_phase after_install
		gse_refresh_manifest
		if [ "$REAPPLY_AFTER_GAME_UPDATE" = "1" ]; then rm -rf "$JOB/files"; mv "$JOB/stage" "$JOB/files"; else rm -rf "$JOB/stage"; fi
		echo "installed" > "$JOB/status"
		;;
	game_update)
		# A game update can put the game's own files back over the mod's (Oxide's DLLs). Those, and mod
		# files that are gone, are put back from the kept copy; the new game files become the backups.
		if [ "$REAPPLY_AFTER_GAME_UPDATE" = "1" ] && [ -s "$JOB/manifest.tsv" ]; then
			base="$JOB/files"; [ -n "$SOURCE_SUBFOLDER" ] && base="$JOB/files/$SOURCE_SUBFOLDER"
			while IFS="$TAB" read -r rel sum had; do
				file="$GAME_ROOT/$rel"
				src="$base/$rel"; [ "${TARGET:-.}" != "." ] && src="$base/${rel#"$TARGET"/}"
				[ -f "$src" ] || continue
				if [ ! -e "$file" ]; then
					gse_make_dirs "$(dirname "$rel")"
					cp -p "$src" "$file" && gse_log "put back $rel (it was gone)"
				elif [ "$had" = "1" ] && [ "$(gse_sum "$file")" != "$sum" ]; then
					mkdir -p "$JOB/backup/files/$(dirname "$rel")"
					cp -p "$file" "$JOB/backup/files/$rel"
					cp -p "$src" "$file" && gse_log "put back $rel after the game update"
				fi
			done < "$JOB/manifest.tsv"
		fi
		gse_run_phase after_game_update
		gse_refresh_manifest
		echo "installed" > "$JOB/status"
		;;
	uninstall)
		# Content put in before GSE kept a record (the old download install) has nothing to undo.
		[ -s "$JOB/manifest.tsv" ] || [ -s "$JOB/journal.tsv" ] || \
			gse_fail "GSE has no record of what this mod installed. Use Update once so GSE records its files, then Uninstall"
		gse_run_phase before_uninstall
		# Files first, while the list still knows them as the mod left them; then the edits of game files.
		gse_remove_files
		gse_undo_journal
		gse_remove_made
		gse_run_phase after_uninstall
		rm -rf "$JOB/files" "$JOB/stage" "$JOB/backup"
		: > "$JOB/manifest.tsv"; : > "$JOB/dirs.txt"
		echo "uninstalled" > "$JOB/status"
		;;
	*) gse_fail "unknown action $ACTION" ;;
esac
gse_log "=== done: $(cat "$JOB/status")"
rmdir "$JOB/lock"
exit 0
