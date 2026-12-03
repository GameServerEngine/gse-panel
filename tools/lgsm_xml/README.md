# LinuxGSM game XML tools

LinuxGSM (https://linuxgsm.com, repo `GameServerManagers/LinuxGSM`) is the source of truth
for how Linux game servers are installed and started. These tools turn its game configs
into GSE game XML files and check the result the way the panel reads it.

| File | What it does |
| --- | --- |
| `game_list.py` | Which LinuxGSM games we already have (`EXISTING`) and which are new (`NEW`, with our game_key). |
| `install_steps.py` | Install work LinuxGSM does in its modules: non-Steam downloads, fixes, environment lines, start-line additions. |
| `extra_games.py` | Games other hosts sell that LinuxGSM does not cover (hand-written, Windows). |
| `generate.py` | Writes an XML for every game in `NEW` and `extra_games.py`. Never overwrites a file. |
| `steam_info.py` | Looks up Steam app info (name, OS, launch executable) for the Windows blocks. |
| `ports_survey.py` | Lists the ports every LinuxGSM game uses and whether our XML keeps them inside the 100-port block (reserved port plus a rule that writes it into the config). Writes `<prefix>.json` and `<prefix>.md`. |
| `audit_install.py` | Installation audit of every XML and platform (SteamCMD, rsync, manual, legacy, invalid, missing package or platform) against a saved repository listing; writes `docs/audits/unified-install-catalog.json` and the dated `.md` summary. |
| `install_guard.py` | Safety checks used by `generate.py`, `update_existing.py` and `add_linux_blocks.py`: a refresh may not drop an installer, `rsync_source` or `rsync_protect`, turn an rsync game into SteamCMD, put a game download into an rsync `post_install`, add a SteamCMD definition without a numeric ID, or remove the hand-maintained GSE configuration. |
| `compare.py` | Prints how our existing XMLs differ from LinuxGSM (app id, executable, start options). |
| `check_xml.php` | Loads every XML with the panel's `read_server_config()` and builds the start line; fails on leftover placeholders. |
| `check_merged.php` | Proves an edit did not change what one OS sees after the panel's OS merge. |
| `update_existing.py`, `add_linux_blocks.py` | One-time fixes made on 2026-11-14 (see CHANGELOG 2.9.2). Kept as a record. |

## Add or refresh games

```bash
git clone --depth 1 https://github.com/GameServerManagers/LinuxGSM.git /tmp/LinuxGSM
# Steam ids used by the new games, one per line, then:
python3 tools/lgsm_xml/steam_info.py ids.txt /tmp/steaminfo.json
python3 tools/lgsm_xml/generate.py /tmp/LinuxGSM /tmp/steaminfo.json modules/config_games/server_configs
php tools/lgsm_xml/check_xml.php
python3 tools/lgsm_xml/compare.py /tmp/LinuxGSM modules/config_games/server_configs
```

## How a LinuxGSM start line is converted

- `${port}`, `${ip}`, `${maxplayers}`, `${servername}` become the panel values `%PORT%`, `%IP%`, `%PLAYERS%`, `%HOSTNAME%`.
- Other `${...port}` values become reserved ports, offset from the game port.
- Passwords other than the join password become `%CONTROL_PASSWORD%`.
- Folders become `%HOME_PATH%` (the game folder).
- `-flag ${setting}` and `-flag=${setting}` become settings the customer can change, with LinuxGSM's default.
- Everything else is written in with LinuxGSM's default value.

Generated files say where they came from and list anything left to do in comments at the top.

## Independent catalog-stage audit

`python3 tools/lgsm_xml/audit_catalog.py` retrieves the current supported list from https://linuxgsm.com/servers/ and compares stable identifiers to the mapping and actual XML game keys. Retrieval/parsing failures are explicit; saved mappings are never substituted for a current website list. Use `--save-reference /tmp/linuxgsm-current.json` to retain the dated source, or `--reference FILE` for an explicitly offline comparison.

A read-only installation snapshot from `timeout 120 php tools/audit_game_catalog.php` may be supplied with `--snapshot FILE`. It keeps import, administrative catalog, offers, enabled offers, storefront listing, actual purchase availability, artwork and installation/runtime evidence separate. Missing database access produces unknown values, not empty missing-game lists that imply completeness. The snapshot tool targets its own installation; do not deploy unfinished code to production just to run it.

`python3 tools/lgsm_xml/test_audit_catalog.py` tests parsing and stage separation. The dated 2026-11-30 reference accounts for 148 LinuxGSM identifiers and 152 matching XMLs. All 236 shipped XMLs pass local schema/startup-placeholder checks; these checks do not establish successful installation or runtime behavior. Refresh the LinuxGSM checkout and run the existing method comparison before real agent testing.

The importer now includes mods from all OS blocks, rather than only the default Linux view. Runtime and billing profile selection remain OS-specific. See [configuration and artwork management](../../docs/GAME_CONFIGURATION_MANAGEMENT.md).

## Installation audit (unified SteamCMD + rsync)

```bash
# One read-only listing of the file server (rsync --list-only, nothing is downloaded):
python3 tools/lgsm_xml/audit_install.py --fetch-listing /tmp/games-listing.txt
# Offline audit from a saved listing (a plain or .gz file); --lgsm adds the Steam ID cross-check:
python3 -I tools/lgsm_xml/audit_install.py --listing tests/fixtures/repository/games-listing-2026-12-03.txt.gz \
    --captured 2026-12-03 --lgsm /tmp/LinuxGSM \
    --json docs/audits/unified-install-catalog.json --markdown docs/audits/unified-install-catalog-2026-12-03.md
python3 -I tools/lgsm_xml/test_audit_install.py
```

Every XML is read the way the panel reads it (a platform block replaces the root value) and each platform gets one class:
Valid SteamCMD, Valid rsync, Manual installation, Legacy compatibility required, Invalid or incomplete installer,
Missing repository package, Missing platform support. A repository folder alone never makes a game installable: the
expected executable (`exe_location` + `exe`) must be in the listing. The proposal columns are proposals only; the tool
never edits an XML. The `.gz` listing in `tests/fixtures/repository/` is the one the 2026-12-03 audit used.

### rsync games in the generator

`install_steps.REPOSITORY_PACKAGES` lists games that are installed from the private repository (installer `rsync`, `rsync_source`,
`rsync_protect`). A game in that table is written without Steam fields and without its old download in `post_install`.
The generator still never overwrites an existing XML; `install_guard.py` stops any refresh that would damage an installation
definition. Tests: `python3 -I tools/lgsm_xml/test_install_guard.py` (the regeneration tests need a LinuxGSM checkout in `/tmp/LinuxGSM`).
