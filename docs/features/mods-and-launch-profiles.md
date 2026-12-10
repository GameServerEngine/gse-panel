# Mods and start options (launch profiles)

Design: https://claude.ai/artifact/Dgq83dc7gaaRSun4QYPiPW (three parts). This page is the working reference.

## 1. Start options (launch profiles)

A game's XML lists start options per OS inside `<launch_profiles>`; installed mod items can add more.
The start page shows them as **Start with** (Automatic, then each option; options whose files are
missing are greyed out), the command line GSE will use, and the parameters GSE sets itself.

```xml
<linux>
  <launch_profiles>
    <profile key="bepinex" name="With BepInEx mods" mode="wrap" file="run_bepinex.sh"
             requires="BepInEx/core/BepInEx.Preloader.dll"/>
    <profile key="standard" name="Standard game" mode="normal"/>
  </launch_profiles>
  <locked_params>-telnetport</locked_params>
</linux>
```

| mode | What the agent does |
| --- | --- |
| normal | Starts the game's own executable (profile pre_start and environment still apply) |
| wrap | Starts `file` with the game's executable and arguments after it (BepInEx run_bepinex.sh) |
| environment | Sources `file` before the normal start (Carbon's environment.sh) |
| replace | Starts `file` instead of the executable, with the same arguments |

Optional parts of a profile: `args` (added to the command line), `<cli_template>` (replaces the
game's), `<pre_start>`, `<environment_variables>`, `requires` (files that must exist).

**Automatic** picks the first option whose files exist: game XML options first, then options added by
installed mods, then the standard start. The choice is saved per server and used for restarts.

**Locked parameters**: IP and port parameters (from the game's cli params and reserved ports, plus
-ip/-port/-queryport and `<locked_params>`) are set by GSE only. The panel refuses extra parameters that
set them; the agent checks the final command line again and refuses a start where one is given twice
(-19), and refuses a launch file that is missing, outside the game folder, a link, or not allowed (-18).

Code: includes/launch_profiles.php (panel), LaunchProfile.pm (both agents), mini_start.php and
exec_operation() (start and restart), lib_remote.php (launch and locked parameters).

## 2. Mod items (Server Content install method "mod")

One XML definition per item, a part per OS (schema: modules/addonsmanager/schema_mod.xml):

```xml
<mod game_version="">
  <linux>
    <source type="download" url="..." sha256="..." subfolder="" target="." reapply_after_game_update="false"/>
    <before_install/> <after_install/> <after_game_update/> <before_uninstall/> <after_uninstall/>
    <keep_on_update>BepInEx/config/*</keep_on_update>
    <remove_on_uninstall>BepInEx</remove_on_uninstall>
    <profile key="..." name="..." mode="wrap" file="..."/>
  </linux>
  <windows>...</windows>
</mod>
```

Steps (same on both OS): set_line, add_line, remove_line, set_property (XML property files),
set_ini, chmod, copy (from `mod:` = the downloaded files), move, delete, script (bash, or cmd on
Windows). Paths are relative to the game folder; absolute paths and `..` are refused. Values may use
%GAME_ROOT% %MANAGEMENT_HOME% %EXE% %IP% %PORT% %HOME_NAME%.

The panel writes a job folder `<server folder>/content/<item id>/` and runs engine/gse_mod.sh there
(bash; Cygwin on Windows). The engine keeps:

- manifest.tsv: every file it put in, with its checksum as the steps left it;
- backup/: every game file it replaced or deleted;
- journal.tsv: every edit to a game file, so it can be undone;
- log.txt and status (running, installed, uninstalled, failed: reason).

Install, Update (keeps keep_on_update files and files the customer changed), Uninstall (removes the
mod's files, undoes the edits, puts the game's files back, removes remove_on_uninstall folders) and
game_update (after a SteamCMD, rsync or master update: puts back mod files the update overwrote, then
runs after_game_update). All need the server stopped. Older items (download_zip, post_script) run
through the same engine, so they get Update and Uninstall too; content installed before the engine
existed has no record and asks for one Update first.

Ready definitions: modules/addonsmanager/mod_library/ (each download checked and its checksum pinned).
The admin form offers them, and copies one OS part to the other.

Tests: modules/addonsmanager/tests/mod_engine_test.sh (24 checks), tests/mod_library_test.php,
includes/tests/launch_profiles_test.php, agents' tests/launch_profile_test.pl.

## 3. Shared settings and OS overrides (game XML layout)

A game XML has, in this order: `game_key`, `game_name`, the settings every OS shares, then `<os>` with
one section per OS the game supports. An OS section holds `exe` and only what differs for that OS.

```xml
<game_config>
  <game_key>7daystodie</game_key>
  <game_name>7 Days to Die</game_name>
  <protocol>lgsl</protocol>
  ...shared: ports, mods, replace_texts, custom_fields, configuration_files...
  <os>
    <windows><exe>7DaysToDieServer.exe</exe><cli_template>...</cli_template><launch_profiles>...</launch_profiles></windows>
    <linux><exe>7DaysToDieServer.x86_64</exe><cli_template>...</cli_template><post_install>...</post_install></linux>
  </os>
</game_config>
```

Rules (schema + `config_os_layout_problems()` in server_config_parser.php, run by the editor and the
Raw XML save; the panel's normal loading stays lenient):

- A tag is either shared or set in OS sections, never both. An override replaces the whole tag.
- A tag set in one OS section only is allowed: the other OS does not use it (a Linux-only post_install).
- `exe` is always per OS. `server_exec_name` no longer exists in files (the merge still produces it).
- After the merge every OS must have its `<mods>`.
- Shell scripts (pre_start, post_install, environment_variables) belong in the OS section they are written
  for: the Windows agent runs Windows ones with cmd.

Editor: the General / Install / Start tabs show the shared settings, each with **Override per OS** (copies
it into every OS section and removes the shared one); the Windows / Linux tabs show the overrides, each
with **Use one shared value** (that OS's value becomes the shared one). Shared tabs list which settings
are set per OS.

All 224 game XMLs (94 live, 130 .inactive) were rewritten with `tools/xml_shared_overrides.php`, which
proves every file loads the same for each OS before and after and refuses any file that would change.
Files without an OS section (old style, `server_exec_name` at the top) become Linux games with that exe.
Readers that look into the raw file (billing reference, gamedig) use `game_xml_merged_view()`.
