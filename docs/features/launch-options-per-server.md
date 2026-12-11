# Launch options per server (2.55.0)

Owner: Claude. Branch: working. Baseline commit: 31a92af1 (plus the uncommitted FTP/path-privacy work, kept).

## Request
Launch options belong to each server, not to the game XML. A per-server file in the management folder lists the
extra start options (same `<profile>` format); mods add and remove their entry; the start list is the normal
executable plus the file's entries; no "Automatic"; every start path uses the saved choice. Remove
`<launch_profiles>` from 7daystodie.xml and move it to mod_library. DayZ: DZSALModServer as a Windows-only
mod library item, stock executable in dayz.xml, existing DZSAL servers keep their behaviour.

## Acceptance
- File `<home_path>/gse_launch_options.xml` is the only list; read and written with remote_readfile/remote_writefile; path built from server_homes.home_path only.
- Saved `auto`/empty/unknown choice = normal executable. Only entries of the file start; invalid key/mode/file ignored; locked-parameter checks kept.
- Start page, restart page, exec_operation (cron, billing), api.php start and restart, Server Content restart all call launch_prepare / launch_prepare_saved and pass "mode|file" and the locked list to the agent; lifecycle payload carries `launch`.

## Done (2026-12-10, Claude) - implemented, php -l and all includes/tests pass; not deployed, not tested on an agent
- includes/launch_profiles.php rewritten around the file: launch_options_load/edit/seed, launch_profiles_for_home (normal option first; a "standard" entry in the file replaces it), launch_profile_choose (default = normal), launch_prepare (saved choice when none given), launch_prepare_saved (restart paths: also the locked extra parameter check), launch_apply_to_start.
- Server Content mods: scm_mod_update_launch_options after install/uninstall; schema_mod.xml gets `<standard args=""/>`; the content record column launch_profile_xml is no longer written and is only read to make the file for servers that have none.
- DayZ: a server with no file, game_key dayz and DZSALModServer.exe in the game folder gets entry `dzsal` (replace mode) and, when it has saved start settings and no choice, the saved choice `dzsal`.
- 7daystodie.xml: launch_profiles removed; config editor tag list and tag descriptions cleaned.
- lifecycle_start_payload(): new last parameter `$launch`; `executable` is the replaced file in replace mode.
- Engine check: gse_mod.sh already copies a download that is not an archive (`*) cp`), so the DayZ item needs no engine change; uninstall removes it through the manifest.

## Files

dayz.xml, schema_server_config.xml and the mod_library files are in place (2026-12-10); mod_library_test.php and validate_server_configs.php pass.

## Not verified
- No agent run: replace/wrap modes on a real Windows/Linux agent, readfile/writefile on home_path.
- DZSALModServer.exe sha256 not in the definition (/tmp/dzsal not readable from this session).
- No browser check of the start page.

## Next
Create the DZSAL Server Content item; deploy; create the options file for hand-uploaded packs; test on real agents.
