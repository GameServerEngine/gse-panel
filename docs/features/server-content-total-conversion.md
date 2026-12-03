# Server Content: Total Conversion

A Total Conversion is a mod that replaces how the game starts: another game folder, its own config files, its own
replace texts. The Half-Life mods (Action Half-Life, Natural Selection, The Specialists, Vampire Slayer) are the first.
They are not games you can buy, and not installers of their own: they are Server Content for Half-Life Deathmatch.

## What a user sees

1. A server with the Half-Life base game (`hldm`) has a **Total Conversion (mod)** group in its Server Content.
2. Installing one runs the content row's install steps, copies the mod files from the files server and moves the server onto
   the mod's game configuration. The server's image, settings and start command are now the mod's.
3. **Uninstall** moves the server back to the base game, runs the uninstall script of the Server Content row (if the
   administrator wrote one) and removes the installed-content record. What gets deleted is decided by that script; the
   Half-Life mods have none, so their files stay in the game folder and installing a mod again is only the quick rsync
   check plus the XML change.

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

## Database tables (DayZ Epoch)

If the content's files-server folder has `sql/install.list` (file names, one per line, run in that order), the panel
imports them into the game server's own linked MySQL database after the files are copied. It runs only while that
database has no tables, so reinstalling never touches existing data. The server must have a database linked to it
(MySQL module). `cfg/hiveext.ini` gets the database host, port, name, user and password from replace texts
(`db_host`, `db_port`, `db_name`, `db_user`, `db_pass`) at every start.
