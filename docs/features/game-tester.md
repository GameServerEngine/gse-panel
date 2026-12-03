# Game tester (Billing > Hardware > Game tests)

Owner: Claude. Branch: `feature/game-tester` (separate worktree, because another session had uncommitted work on `working`). Status: implemented and tested; see the checkpoint log below for deployment.

## Original request (2026-12-02/03)
A repeatable script, not Claude or Codex, that loops over every game XML, installs it on a suitable agent, starts it, records logs, resources, processes and ports, stops it, waits a minute, checks everything is gone, restarts it and checks it comes back on the same ports and processes, then uninstalls it. One report per game, so AI can read the reports and say what works, what does not and why.
Follow-up: assign the test port like the panel does, from 28000-28100; interact with the panel and database; detect simple blockers, fix them in the XML or config and test the fix; ship it in the panel and agent repos; run it from a Billing tab, one game at a time, on the selected agents per OS, then delete it.

## Scope
- `modules/billing/tools/game-tester/gse_game_test.py` (standalone tester, same file as in both agent repos) and its README.
- `modules/billing/includes/game_tests.php` (XML reading, port assignment, agent commands, queue), `admin_gametests.php` (the tab), `gametest_download.php`, `scripts/gametest_advance.php` (optional cron).
- New table `<prefix>billing_game_tests`, created by the page when missing (`CREATE TABLE IF NOT EXISTS`).
- Tab `game_tests` in `includes/billing_nav.php` (Hardware group).
- Tests: `modules/billing/tests/GameTestsTest.php`.

## Acceptance criteria
1. The tester runs without the panel: install, start, joinable check, stop, 60 s check, restart, compare, uninstall, report. Verified on game6 with Urban Terror 4.
2. The game port comes from 28000-28100 in steps of 10 and every reserved port derived from it is free; the panel passes the ports its database already assigned.
3. Simple blockers (EULA, wrong exe path, exec permission, port clash) are repaired in a copy of the XML and the repaired XML is tested again; the diff is kept.
4. The tab queues (game x agent) pairs, runs one test at a time per agent, shows progress and verdicts, shows the report, and removes the test folder from the agent.
5. The same tester file is in the panel and both agent repos.
6. The game XML names its log in `<console_log>`; a missing or wrong one is a blocker the tester reports (and repairs when exactly one `.log` file was written).
7. Each finished test keeps its report, console output and game logs in `<panel>/logs/game-tests/test<id>/`; the test page lists the files and shows them (logs scrolled to the end); the files can be downloaded.

## Design decisions
- The panel does the database work (ports in use, queue, reports). The tester has no database client and the agent gets no database credentials.
- The panel reaches the agent with the calls it already uses (`exec`, `remote_writefile`, `discover_ips`), so no agent change is needed to be tested from the panel.
- The test folder is `<agent user home>/gse-gametest-run/test<id>`; the panel deletes only paths of that exact shape.
- Steam apps that refuse anonymous logins are installed with the Steam account from Settings (user, password, Steam Guard code). The panel pushes it as a private file (mode 600) that the tester deletes right after reading; it never appears on a command line, in a report or in the database copy. Anonymous is tried first, the account only when Steam refuses. Steam Guard: a cached login on the agent (steamcmd logged in once as the agent user) is used first, the one-time code from Settings only if Steam asks.
- Auto-fix only acts on causes named in the log, only on a copy, and the re-run is the proof. The panel XML is never changed.

## Known limits / next steps
- Windows agents: the panel lists them as experimental; the tester's Windows path (psutil) is untested, and the agent needs Python 3.8+.
- Only an agent running as root gets `--allow-root`; prefer an agent user that is not root.
- Real SteamCMD games other than the tested ones are not yet run; run a batch and review `summary.md`.
- rsync/smokinguns installers and the 62 Linux XMLs with no installer or app id are skipped by design (reported as `SKIPPED_*`).

## Log (append only)
- 2026-12-03 (Claude) Live check on core: Urban Terror 4 on NYC passed from the panel's queue. Download link fixed (it pointed at the panel root instead of modules/billing/). Added the stored folder, file viewer, per-file download and the `<console_log>` blocker (tester v1.2.0).
- 2026-12-02 (Claude) Built tester v1.0.0 and ran Urban Terror 4 on game6: PASS (install via post_install 100 s, UDP 28000 joinable, ~100 MB RAM, clean stop, same ports on restart, uninstall).
- 2026-12-03 (Claude) Tester v1.1.0: panel-style port assignment, `--assigned-port`/`--avoid-ports`, `HOME_PATH` token, autofix with re-test. Panel tab, library, download endpoint, nav entry and tests added. PHP test: 52 checks pass.
- 2026-12-03 (Claude) Tester v1.3.0: Steam account login (`--steam-cred-file`, `--steam-login`), redaction, FAIL_STEAM_* verdicts; panel hands the account over. Live: Arma 3 on Dallas got as far as the Steam Guard step (Settings code rejected, no cached login on the agents). Fixed cron/CLI time zone bug that stopped test 8 as "over 120 minutes".
- 2026-12-03 (Claude) 2.43.3 watchdog: hard limit 60 min, stalled after 10 min without any file change (FAIL_TIMEOUT / FAIL_STALLED), stop also kills leftover game/steamcmd processes of the test folder. Cron line added on core (www-data, every minute) so the queue advances without the page open. Not pushed or released yet.
