# Mod library

Ready mod definitions for the Server Content install method "mod" (schema: `../schema_mod.xml`).
An admin pastes one into a new Server Content item for the game, or changes it to fit another game
(the target folder of Metamod differs per Source game, for example). Every file here is checked by
`../tests/mod_library_test.php` against the schema, and each download was opened on 2026-12-10 to check
its folders and pin its checksum (Carbon's production build changes in place, so it has none).

| File | Game | What the definition does |
| --- | --- | --- |
| bepinex5_unity.xml | Unity games (7 Days to Die shown) | Official BepInEx 5; Linux: sets executable_name and makes run_bepinex.sh executable, starts through it (the libdl line is its pre_start); Windows: winhttp.dll loads it, and the normal start gets `--doorstop-enabled false` while it is installed |
| dzsalmodserver_dayz.xml | DayZ (Windows only) | Copies DZSALModServer.exe (one file, not an archive) and adds the start option that runs it with the normal executable's parameters |
| oxide_rust.xml | Rust | Oxide replaces game DLLs; they are put back after every Rust update |
| carbon_rust.xml | Rust | Carbon; Linux starts with its environment file, Windows with winhttp.dll |
| metamod_cs2.xml | Counter-Strike 2 | Metamod 2.0 into game/csgo; adds the gameinfo.gi line, again after every game update |
| sourcemod_css.xml | Counter-Strike: Source | SourceMod 1.12 into cstrike; keeps the customer's config on update |
| bepinexpack_valheim.xml | Valheim | Thunderstore BepInExPack; takes the files from the archive's BepInExPack_Valheim folder |
| essentialsx_paper.xml | Minecraft (Paper) | EssentialsX jar into plugins |

## Start options

Each server has a file `gse_launch_options.xml` in its management folder (the server's `home_path`, next
to the start scripts, not in the game files). It lists the extra start options; the start page offers the
normal game executable first, then these. A mod's `<profile>` is added to the file when the mod is installed
and taken out when it is uninstalled. A `<standard args="..."/>` in a mod changes the normal option
(key `standard`) the same way. The file is the only list: a start option that is not in it cannot be started.

## Mods an admin uploads by hand

Mods that may not be hosted here (Undead Legacy, for example) are not installed by the panel, so nothing adds
their start option. When the pack needs a different start, the admin puts the entry in the server's
`gse_launch_options.xml` (create the file when it is missing). Example for an Undead Legacy pack on a Linux
7 Days to Die server that has no `run_bepinex.sh` (the start goes through doorstop):

```xml
<launch_options>
  <profile key="bepinex_pack" name="With BepInEx mods (uploaded pack)" mode="normal"
           requires="BepInEx/core/BepInEx.Preloader.dll doorstop_libs/libdoorstop_x64.so">
    <pre_start>
gse_mono=7DaysToDieServer_Data/MonoBleedingEdge/etc/mono/config
grep -q 'dll="dl"' "$gse_mono" || sed -i 's#&lt;/configuration&gt;#&lt;dllmap dll="dl" target="libdl.so.2"/&gt;\n&lt;/configuration&gt;#' "$gse_mono"
    </pre_start>
    <environment_variables>
export DOORSTOP_ENABLED=1
export DOORSTOP_TARGET_ASSEMBLY="$PWD/BepInEx/core/BepInEx.Preloader.dll"
export LD_LIBRARY_PATH="$PWD/doorstop_libs:."
export LD_PRELOAD=libdoorstop_x64.so
    </environment_variables>
  </profile>
</launch_options>
```

`key` is lowercase letters, digits and `_`; `mode` is `normal`, `wrap`, `environment` or `replace`; `file` and the
names in `requires` are paths inside the game folder (letters, digits, `.`, `-`, `_`, `/`). An entry that breaks
these rules is ignored. The customer then picks it under "Start with" on the start page, and that choice is used by
restarts, scheduled restarts and the API. The option is only offered when every file in `requires` exists.
On Windows the pack's `winhttp.dll` loads BepInEx on a normal start, so no entry is needed there.
