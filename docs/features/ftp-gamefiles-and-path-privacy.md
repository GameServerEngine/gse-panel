# FTP login in gamefiles, and no real paths for non-admins

Owner: Claude. Branch: working. Baseline commit: 31a92af1. Version 2.54.4.

## Request
1. Game server FTP logins were created on server_homes.home_path (start scripts, status files). They must use <home_path>/gamefiles.
2. Non-admin users must never see the server's real filesystem path (other-server path option, edit page, read-only logs, other pages).

## Done (2026-12-10, Claude) - implemented, php -l and includes/tests/path_privacy_test.php pass; not deployed, not tested on a live agent
- RemoteLibrary::ftp_add_game_login() makes <home_path>/gamefiles (mkdir -p) and calls ftp_mgr("useradd"). Used by add_home, edit_home (4 places), reseller assign_server, billing provision_body (2), api.php (2), assistant_manage. ftp_admin.php left alone (admin types the path; it never creates a game server login).
- getFtpAccountsText used a backslash; it is now a forward slash.
- includes/path_privacy.php: strip home_path (and /gamefiles) from text, tokens "home:<id>" for the other-server-path option, check that a posted path belongs to a home the user may access.
- server_monitor.php: non-admins see the server name and send "home:<id>". mini_start.php turns that back into the path; an old saved path is kept only if it is inside a home the user can access, otherwise the field is dropped.
- log.php, get_server_log.php, restart_server.php: log text is stripped for non-admins. The file editor is not touched.
- edit_home.php: home_path form and the change_home handler already sit inside the admin-only branch; nothing to change.
- mini_start.php (start page "Game home" row) and addons_installer.php (Directory row) now show game_root to admins only.

## Not done / next
- Existing game server logins stay on the old folder until the login is re-created (change FTP login, password reset when the login is missing, or disable/enable FTP). No migration was written.
- Check on a real agent (Linux and Windows) that the login lands in gamefiles.
- Other pages still show home_path; see docs/TODO.md.
