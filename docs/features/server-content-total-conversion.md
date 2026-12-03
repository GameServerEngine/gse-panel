# Server Content: Total Conversion

A Total Conversion is a mod that replaces how the game starts: another game folder, its own config files, its own
replace texts. The Half-Life mods (Action Half-Life, Natural Selection, The Specialists, Vampire Slayer) are the first.
They are not games you can buy, and not installers of their own: they are Server Content for Half-Life Deathmatch.

## What a user sees

1. A server with the Half-Life base game (`hldm`) has a **Total Conversion (mod)** group in its Server Content.
2. Installing one (the server must be stopped) copies the mod files from the files server and moves the server onto
   the mod's game configuration. The server's image, settings and start command are now the mod's.
3. Mods stay installed. **Switch to this mod** and **Switch back to the base game** only change the server's game
   configuration (the server must be stopped), so changing between installed mods is immediate: the files are already
   there. The group stays available on a converted server, so another mod can be installed next to the first.
4. **Uninstall** removes the installed-content record and switches the server back to the base game if that mod was
   active. What it deletes is decided by the uninstall script of the Server Content row; the Half-Life mods have none,
   so their files stay in the game folder.

Slots, parameters and commands of the server are kept in both directions.

## What an administrator adds

For a mod `<folder>` of a base game `<base>`:

| Piece | Where | Rule |
|---|---|---|
| Game XML | `modules/config_games/server_configs/<base>_mod_<folder>.xml` | A copy of the base XML. `game_key` is `<base>_mod_<folder>`, the mod `key` is the mod's game folder, every path points to that folder. Run **Update Configurations** after adding it. |
| Mod files | files server `repository/mods/<folder>/linux/<gamefolder>/` | The rsync copy goes over the game root, so the mod's files sit inside their game folder. For a package that is the folder's contents, add `"wrap": "<gamefolder>"` to its entry in `sources.json` (the files server updater does the rest). |
| Server Content row | type **Total Conversion**, method **rsync**, game = the base game | URL `rsync://files.vpn.isaserver.net/repository/mods/<folder>/` (no OS; the panel adds `linux/` or `windows/`). |

The game key is the only link between the three. The XML game key must be unique in the panel, so the base game cannot
share its key; `<base>_mod_<folder>` says which game it belongs to and what the Server Content row's folder is.

Conversion configs are left out of: the Game Catalog and its bulk actions (never sold), the add-server and reseller game
lists, and the billing resource-profile and reference coverage checks. They are shown in Game Config and in the
administrator's change-game-type list.

## Limits

- Linux only for the Half-Life mods; the files server has no Windows build of them.
- Tools (`repository/tools/`) belong in the server's tools folder, not the game files; the agent installer can only
  write to the game files today, so a tool install is refused with a message until the agent can target that folder.
- Source Forts and Zombie Master Reborn are on the files server but have no base game yet (they need Source SDK 2013
  Multiplayer as a game XML), so they are not offered.
