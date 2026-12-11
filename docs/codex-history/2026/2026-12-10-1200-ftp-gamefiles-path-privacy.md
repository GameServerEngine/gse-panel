# Task
FTP login in gamefiles and no real filesystem paths for non-admin users (2.54.4).

## User Request
Game server FTP logins were made on server_homes.home_path; they must be <home_path>/gamefiles. Non-admins must never see the real path (other-server-path option, edit_home, log/console output, other places).

## Problem
FTP users could see start scripts and status files. Users could see and post real server paths.

## Root Cause
Every useradd call passed home_path directly. Path display had no shared rule for non-admins.

## Repositories Inspected
GSE-Panel only (agents not changed: ftp_mgr already takes any folder).

## Files Read
AGENTS.md, CLAUDE.md, /home/dev/projects/AGENTS.md, includes/lib_remote.php, includes/game_path_helpers.php, ftp_mgr callers, gamemanager server_monitor/mini_start/log/get_server_log/restart_server, user_games/edit_home.

## Files Changed
includes/lib_remote.php, includes/path_privacy.php (new), includes/tests/path_privacy_test.php (new), includes/database_mysqli.php, api.php, modules/user_games/{add_home,edit_home}.php, modules/reseller/assign_server.php, modules/billing/includes/provision_body.php, modules/assistant/assistant_manage.php, modules/gamemanager/{server_monitor,mini_start,log,get_server_log,restart_server}.php, modules/addonsmanager/addons_installer.php, CHANGELOG.md, VERSION, docs/*.

## Architecture Decisions
One method (ftp_add_game_login) for game server logins; ftp_admin.php unchanged. One helper file for path hiding. Non-admin path option sends home:<id>; saved raw paths still work only inside homes the user can access.

## Validation Performed
php -l on all changed files; includes/tests/path_privacy_test.php and existing path, lifecycle, launch profile and cfg tests pass. Not run: live agent, browser.

## Git Commits
None (not requested).

## Remaining Work
See docs/TODO.md: re-create existing logins, check remaining pages.
