# Game prerequisites manifest

`install/game-prereqs.json` is the master list of what a host needs for the games to install and start: Linux apt packages (32-bit libraries for SteamCMD and Source servers) and Windows runtimes (Visual C++ 2010/2013, DirectX June 2010 for the older Arma games).

Each entry has an `id`, the OS, `applies_to` (all games, or a list of game keys), a `check` (dpkg, foreign_arch, registry, files, manual), an `install` method (apt, stage_and_run, game_xml) and `evidence` (how the need was proven). Add an entry whenever a game fails for a missing file.

Flow: edit the master, run `install/sync-game-prereqs.sh` (copies it to `gse-agent-linux` and `gse-agent-windows`), release the agents. On a host:

- Linux: `perl check_game_prereqs.pl [--game csgo] [--json]`, `sudo perl check_game_prereqs.pl --install`.
- Windows: `.\Check-GamePrereqs.ps1 [-Game arma2oa] [-Json] [-Install -StageDir C:\GSE\prereq]`.

Both print the host OS and say when that OS version is not in `tested_on`, so a host on a different version gets verified instead of assumed. Exit code 2 means a required item is missing.

Open items are listed in the manifest under `to_confirm` (full Epoch Windows list, Redis for Arma 3 Epoch, Windows versions tested, Windows installers staged on the files server). The panel does not yet show check results per agent.
