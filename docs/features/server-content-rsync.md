# Feature: Server Content install by rsync

Original request (2026-12-04): content that is only a layer over a game (the LinuxGSM mod packages for Half-Life and Source) is kept on the files server and installed as Server Content, not offered as a standalone game. The ZIP download method is replaced by rsync; an archive kept on the files server is copied by rsync and unpacked in the post script.

Status: implemented and unit tested on branch `feature/unified-game-installation`; NOT deployed, no release.

## How it works
- Files server: `repository/mods/<key>/<os>/` (kept by the existing 6-hourly updater, `sources.json`, pinned packages). Tools live under `tools/`.
- Addon row: `install_method` = `rsync`, `url` = `rsync://files.vpn.isaserver.net/repository/(mods|tools)/<key>/` (no OS), `post_script` = bash run on the agent with the game files folder as its working directory.
- Panel: `modules/addonsmanager/server_content_rsync.php` (`scm_rsync_content_flow`) checks the agent capability, starts `start_rsync_install_v2` with the OS added to the source, then follows `installation_status` and records history and the manifest.
- Agents: `GSE/Installation.pm` accepts the `games`, `mods` and `tools` areas (same file in both agents). The copy never deletes.
- Seed: `scm_seed_rsync_content_catalog()` adds the four Half-Life mod layers for the `hldm` game.

## Known limits
- A mod layer is the game itself; installed over `hldm` it is only copied. Running it (`-game ns`) needs a launch change (idea, not built: a mod XML that replaces the base game's configuration while the mod is installed).
- Source Forts Classic and Zombie Master Reborn have packages on the files server but no base game XML (Source SDK Base 2013 MP) to attach them to yet.
- The legacy ZIP method remains for existing rows.

## Tests
`php modules/addonsmanager/tests/rsync_content_test.php` (27 checks); agent `tests/installation_test.pl` (221 each). `tests/server_bot_helpers_test.php` has one failure that was there before this change.
