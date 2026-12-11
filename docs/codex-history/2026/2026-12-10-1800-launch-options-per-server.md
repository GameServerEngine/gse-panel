# Task
Launch options per server (2.55.0).

## User Request
Launch options belong to each server, not to the game XML: a per-server gse_launch_options.xml in the management folder, filled by Server Content mods; start list = normal executable + file entries; no Automatic; all start paths use the saved choice; remove launch_profiles from 7daystodie.xml and move to mod_library; DayZ DZSALModServer as a Windows-only mod, stock exe in dayz.xml, existing DZSAL servers keep behaviour. Do not commit or push; keep the earlier FTP/path-privacy work.

## Problem
Start options lived in the game XML (same for every server) and in the content record; api.php, restart_server.php and the Server Content restart ignored the choice completely.

## Root Cause
No per-server source of truth; only some start paths called launch_prepare.

## Repositories Inspected
GSE-Panel only (agents not read: not reachable from this session; replace/wrap modes were added in the earlier task).

## Files Read
AGENTS.md, /home/dev/projects/AGENTS.md, includes/launch_profiles.php, lib_remote.php, lifecycle_contract_helpers.php, gamemanager mini_start/home_handling_functions/restart_server, api.php, addonsmanager server_content_mods/actions/schema_mod/engine gse_mod.sh/mod_library, config_games 7daystodie.xml, dayz.xml, schema_server_config.xml, config_editor_ui, xml_tag_descriptions.

## Files Changed
includes/launch_profiles.php, includes/lifecycle_contract_helpers.php, includes/tests/launch_profiles_test.php, api.php, modules/gamemanager/{mini_start,home_handling_functions,restart_server}.php, modules/addonsmanager/{server_content_mods,server_content_actions}.php, modules/addonsmanager/schema_mod.xml, modules/config_games/{config_editor_ui,xml_tag_descriptions}.php, modules/config_games/server_configs/7daystodie.xml, CHANGELOG.md, VERSION, docs/TODO.md, docs/WORK_STATUS.md, docs/features/launch-options-per-server.md and the staged files in docs/features/launch-options-per-server/.

## Architecture Decisions
The file is the only list. launch_prepare_saved() is the one call for every non-page start. Seeding (mods in the content record, DayZ DZSAL) runs once, when the file is missing. A mod's `<standard>` overrides the normal option. Leroy-owned read-only files were not changed; edited copies are staged.

## Validation Performed
php -l on every changed PHP file; all includes/tests (22 files) pass, launch_profiles_test.php 39 checks; modules/config_games/tests/validate_server_configs.php passes; mod_library_test.php passes on the current library (staged files checked with a throwaway script). Not tested on an agent or in a browser.

## Git Commits
None (not asked).

## Remaining Work
See docs/features/launch-options-per-server.md (Blocked, Not verified, Next).
