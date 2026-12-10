# Mod library

Ready mod definitions for the Server Content install method "mod" (schema: `../schema_mod.xml`).
An admin pastes one into a new Server Content item for the game, or changes it to fit another game
(the target folder of Metamod differs per Source game, for example). Every file here is checked by
`../tests/mod_library_test.php` against the schema, and each download was opened on 2026-12-10 to check
its folders and pin its checksum (Carbon's production build changes in place, so it has none). Mods whose authors do not allow hosting them (Undead Legacy) are not here:
customers upload those themselves, and the game's launch profiles still start them.

| File | Game | What the definition does |
| --- | --- | --- |
| bepinex5_unity.xml | Unity games (7 Days to Die shown) | Official BepInEx 5; Linux: sets executable_name and makes run_bepinex.sh executable, starts through it; Windows: winhttp.dll loads it |
| oxide_rust.xml | Rust | Oxide replaces game DLLs; they are put back after every Rust update |
| carbon_rust.xml | Rust | Carbon; Linux starts with its environment file, Windows with winhttp.dll |
| metamod_cs2.xml | Counter-Strike 2 | Metamod 2.0 into game/csgo; adds the gameinfo.gi line, again after every game update |
| sourcemod_css.xml | Counter-Strike: Source | SourceMod 1.12 into cstrike; keeps the customer's config on update |
| bepinexpack_valheim.xml | Valheim | Thunderstore BepInExPack; takes the files from the archive's BepInExPack_Valheim folder |
| essentialsx_paper.xml | Minecraft (Paper) | EssentialsX jar into plugins |
