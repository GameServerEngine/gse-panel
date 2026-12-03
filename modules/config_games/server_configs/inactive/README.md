# Inactive game configurations

XML files here are NOT loaded by the panel (it only reads `*.xml` directly in `server_configs/`)
and are NOT for sale. A game is moved here when its test install failed or it cannot be sold yet
(failed start or install, not owned, unclean stop, too large to install). To bring a game back:
fix the XML, test it, then move it up one folder into `server_configs/` and run Update Configurations.

Exceptions: `ut3.xml` and `teeworlds.xml` stay in `server_configs/` because panel tests read them; they are held from sale in the store. The reason for every file is in `docs/audits/game-test-evaluation-2026-12-04.md`.
