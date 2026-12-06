# Game prerequisites manifest

`install/game-prereqs.json` is the master list of what a host needs for the games to install and start: Linux apt packages (32-bit libraries for SteamCMD and Source servers) and Windows runtimes (Visual C++ 2010/2013, DirectX June 2010 for the older Arma games).

Each entry has an `id`, the OS, `applies_to` (all games, or a list of game keys), a `check` (dpkg, foreign_arch, registry, files, manual), an `install` method (apt, deb, stage_and_run, game_xml) and `evidence` (how the need was proven). Add an entry whenever a game fails for a missing file.

Every host must be able to run any game, whether or not one is installed yet, so the installers install the whole list, not just what an installed game needs. `deb` is for packages the OS release no longer carries (Ubuntu 24.04 dropped `libncurses5`/`libtinfo5`): each file has a pinned `sha256` and nothing is installed if one does not match. The files are shipped in the Linux agent's own repository, in `prereq/linux/` (the release archive is a plain `git archive`, so they travel with every install and a host needs no access to our files server), and the public archive `url` is only the fallback. To add a file: put it in the agent repo's `prereq/linux/`, and its `file`, `url` and `sha256` in the master manifest; `tests/game_prereqs_test.pl` checks the shipped file against the pinned sha256. Windows runtimes are not shipped (the DirectX package alone is about 100 MB, over GitHub's per-file limit): they are downloaded from Microsoft with a pinned sha256. A Windows `stage_and_run` entry with a `url` downloads its installer (https only, pinned `sha256` required) when it is not already in the prereq folder.

Flow: edit the master, run `install/sync-game-prereqs.sh` (copies it to `gse-agent-linux` and `gse-agent-windows`), release the agents. On a host:

- Linux: `perl check_game_prereqs.pl [--game csgo] [--json]`, `sudo perl check_game_prereqs.pl --install`. `install_agent_prereqs.sh` runs `--install` for a new Linux host; the Windows installer runs `Check-GamePrereqs.ps1 -Install` before it registers the service. The agent runs as an unprivileged user and cannot install packages itself, so an existing host gets new entries by running that command as root (done for game4, game5 and game6 on 2026-12-07; game3 checked).
- Windows: `.\Check-GamePrereqs.ps1 [-Game arma2oa] [-Json] [-Install -StageDir C:\GSE\prereq]`.

Both print the host OS and say when that OS version is not in `tested_on`, so a host on a different version gets verified instead of assumed. Exit code 2 means a required item is missing.

Open items are listed in the manifest under `to_confirm` (full Epoch Windows list, Redis for Arma 3 Epoch, Windows versions tested, Windows installers staged on the files server). The panel does not yet show check results per agent.
