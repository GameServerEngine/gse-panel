================================================================
PROJECT: GSE UNIFIED STEAMCMD AND RSYNC INSTALLATION
================================================================

OBJECTIVE

Restore rsync as a fully supported, native installation method
within GameServer Engine.

Installation methods must be determined by the game's XML
definition and the operating system of the destination agent.

Neither the administrator nor the customer should select an
installation method or an rsync mirror.

SteamCMD installs Steam games.
Rsync installs games from our private file repository.
Post-install scripts configure games after successful installation.

Do not use a deliberately failed SteamCMD installation as a
mechanism for executing another installer.


================================================================
1. REPOSITORIES AND DEVELOPMENT RULES
================================================================

Repositories verified through Leroy:

Panel:
    /home/dev/projects/gse-panel

Linux agent:
    /home/dev/projects/gse-agent-linux

Windows agent:
    /home/dev/projects/gse-agent-windows

Repository HEADs during investigation:

    Panel:          277fab53
    Linux agent:    24b2f9f
    Windows agent:  87b28ab

All were on the working branch.

These references are investigation baselines. Verify current
branches and HEADs before beginning implementation.

Read AGENTS.md in all three repositories and the parent
workspace instructions.

IMPORTANT:

- The panel currently contains unrelated uncommitted billing
  and resource-allocation development changes.
- Do not overwrite, revert, stash, or commit unrelated changes.
- Work within the established repository boundaries.
- Review all three repositories as one product.
- Maintain Linux and Windows agent RPC parity.
- Share implementation code between agents wherever practical.
- Do not modify the original OGP reference repository.
- Follow existing release, versioning, and testing procedures.
- Commit each implementation phase separately.
- Do not deploy to production without explicit authorization.
- Do not modify existing customer game servers during testing.
- Use isolated, dedicated test game homes.

Update documentation, changelogs, tests, and implementation
status as work progresses.


================================================================
2. EXISTING FILE SERVER INFRASTRUCTURE
================================================================

File server:
    files.isaserver.net

Private hostname:
    files.vpn.isaserver.net

VPN address:
    10.255.0.6

Host:
    nix7

Repository root:
    /srv/rsync/repository/

Rsync module:
    repository

Rsync port:
    TCP 873

The rsync daemon has already been configured and tested.

It is:

    - Enabled at boot.
    - Bound to the private VPN address.
    - Read-only to installation clients.
    - Configured to start after WireGuard.
    - Restricted to the private VPN network.
    - Restricted to exposing games, mods, and tools.

Do not expose this repository to the public Internet.

Current directory structure:

    /srv/rsync/repository/
        games/
            <repository_game_key>/
                linux/
                windows/
        mods/
            <mod_key>/
                linux/
                windows/
        tools/
            <tool_key>/
                linux/
                windows/

Existing maintenance files:

    sources.json
    repo-update.py
    repo-sync.sh
    VERSIONS.txt
    LAST-RUN.txt
    README.md
    .logs/update.log

Existing updater timer:

    repo-sync.timer

The repository updater already downloads, extracts, versions,
and replaces upstream installation packages.

Do not create another competing repository updater.

At the time of investigation:

    45 game and service products
    58 game and service packages
     7 mod packages
     4 administration tool packages
    69 total installation packages

Approximately 125 GB of disk space remained available.

Refresh this inventory before performing XML migrations.

Use extracted installation files directly.

Do not introduce a persistent installation cache on game hosts.
Do not download compressed archives to game hosts unnecessarily.


================================================================
3. VERIFIED TEST ENVIRONMENT
================================================================

WASHINGTON DC

    Host: game4
    Operating system: Linux
    VPN IP: 10.255.0.171
    Agent service: agent_core
    Agent account: gameserver
    Rsync version: 3.2.8
    Rsync executable: /usr/bin/rsync

KANSAS CITY

    Host: game3
    Operating system: Windows
    VPN IP: 10.255.0.161
    Agent service: GSE-Agent
    Agent account: .\gameserver
    Rsync version: 3.3.0
    Windows executable:
        C:\GSE\Agent\bin\rsync.exe

    Cygwin executable:
        /usr/bin/rsync

Previous transfer tests:

    Game: Teeworlds 0.7.5

    Linux:
        662 files
        11,715,174 bytes
        Approximately 2 seconds

    Windows:
        665 files
        14,326,377 bytes
        Approximately 7.8 seconds

Both installations passed checksum verification.

Private DNS resolution was verified on both machines.
Repository write protection was verified.

Linux was tested using the actual gameserver account.

Windows was tested using Leroy's account and the bundled
agent executable. Testing under the Windows gameserver
service account is still required.

These were direct rsync tests, not panel-driven installations
or dedicated game startup tests.


================================================================
4. CURRENT INSTALLATION ARCHITECTURE
================================================================

The primary installation controller is:

    modules/gamemanager/update_actions.php

Function:

    gamemanager_trigger_update_install(
        $db,
        array $home_info,
        int $mod_id,
        array $options = array()
    ): array

Existing shared callers:

    modules/gamemanager/update_server.php

    modules/billing/includes/provision_body.php

Billing uses this controller for:

    - Newly provisioned game servers.
    - Retrying existing game server installations.

The controller currently:

    1. Determines the home and mod.
    2. Locates the game XML.
    3. Parses the XML.
    4. Resolves the game directory.
    5. Checks agent connectivity.
    6. Checks whether the game is running.
    7. Checks whether an installation is already running.
    8. Determines pre-install and post-install scripts.
    9. Handles master-server installations.
   10. Handles SteamCMD.
   11. Otherwise executes installation scripts through exec().

There is currently no native rsync branch in this controller.

Both agents retain start_rsync_install(), but the panel
RemoteLibrary class no longer contains the corresponding
RPC wrapper.

Restore this connection through the central installation
controller.

Do not create a second independent installation system.


================================================================
5. AUTHORITATIVE INSTALLATION METHODS
================================================================

Support the following installation categories:

    steamcmd
    rsync
    manual

During migration only:

    Existing legacy script-based definitions.

STEAMCMD:

    - Install or update using a valid Steam application ID.
    - Use the correct operating system.
    - Use the correct Steam login requirements.
    - Support existing mod-specific Steam installation details.
    - Preserve beta, branch, architecture, and Steam Guard support.

RSYNC:

    - Install or update using the XML-defined repository source.
    - Download directly into the customer's gamefiles directory.
    - Do not invoke SteamCMD.
    - Do not require Steam credentials or a Steam application ID.

MANUAL:

    - No automatic game payload download.
    - Clearly identify that files must be supplied separately.
    - Do not falsely report a successful installation.

LEGACY:

    Preserve existing behavior temporarily for unmigrated XMLs
    that currently rely on installation scripts.

    Legacy compatibility must be explicit in the implementation
    and logged as deprecated.

    Do not silently fall back from a failed rsync installation
    to SteamCMD or shell-script installation.

    Remove the legacy compatibility path only after all affected
    XML definitions have been reviewed and migrated.

Do not introduce an administrator or customer installation
method selector.

An ordinary Install/Update button should automatically perform
the correct installation method.


================================================================
6. XML SCHEMA
================================================================

Primary schema:

    modules/config_games/schema_server_config.xml

Relevant existing types:

    server_config_type
    os_platform_type
    mods_type

Current state:

    server_config_type uses xs:sequence.

    os_platform_type uses xs:all.

    Both already permit an installer element.

    Neither currently defines an rsync source element.

ADD THE FOLLOWING TAG:

    <rsync_source>

Type:

    nonEmptyString

Optional at schema level so existing XML definitions remain
compatible during migration.

Add the element to:

    server_config_type
    os_platform_type

At the root level, place rsync_source immediately after
installer in the existing schema sequence.

At the operating-system level, allow it alongside installer.

Perform conditional validation in the PHP installation
definition validator because the existing XSD structure
does not enforce these cross-field requirements.


----------------------------------------------------------------
6.1 STEAMCMD XML CONTRACT
----------------------------------------------------------------

Example:

    <installer>steamcmd</installer>

    <mods>
        <mod key="default">
            <name>Default</name>
            <installer_name>740</installer_name>
            <installer_login>anonymous</installer_login>
        </mod>
    </mods>

Retain the existing tags:

    installer_name
    installer_login
    betaname
    betapwd
    steam_bitness

Rules:

    installer_name must contain a valid positive numeric
    Steam application ID for the selected mod.

    installer_login must support the existing anonymous
    and authenticated Steam login behavior.

    If installer_login is absent, preserve the existing
    configured Steam account mechanism.

    Do not store Steam account passwords directly in XML.

    Preserve existing steam_user, steam_pass, steam_guard
    settings where required.

    Preserve existing application ID 90 modname handling.

    A numeric ID alone does not establish that it is the
    correct dedicated server ID. Verify against SteamCMD
    and LinuxGSM during catalog migration.

    Do not use the game key or mod key as a replacement
    for a missing Steam application ID in migrated XMLs.


----------------------------------------------------------------
6.2 RSYNC XML CONTRACT
----------------------------------------------------------------

Example:

    <game_key>urban_terror_4</game_key>
    <installer>rsync</installer>
    <game_name>Urban Terror 4</game_name>

    <os>
        <linux arch="x64">
            <exe>Quake3-UrT-Ded.x86_64</exe>
            <rsync_source>rsync://files.vpn.isaserver.net/repository/games/urban_terror_4/linux/</rsync_source>
        </linux>

        <windows arch="x64">
            <exe>Quake3-UrT-Ded.exe</exe>
            <rsync_source>rsync://files.vpn.isaserver.net/repository/games/urban_terror_4/windows/</rsync_source>
        </windows>
    </os>

This is an illustrative XML fragment, not a replacement for the
complete Urban Terror definition.

Retain existing ports, startup arguments, configuration files,
query protocol, mods, custom fields, and other game settings.

Rules:

    - rsync_source contains the complete rsync URL.
    - A trailing slash is required.
    - It identifies the contents of the source directory.
    - The source must match the selected OS.
    - No Steam application ID is required.
    - No Steam login is required.
    - No separate mirror configuration is required.

An rsync URL must never be constructed from:

    - Customer input.
    - A user-selected mirror.
    - The LGSL query name.
    - The GameQ query name.
    - An assumed conversion of the game key.
    - An unvalidated HTTP request parameter.

The repository directory name may differ from the XML game key.

Example:

    XML game_key:
        unreal_tournament

    Repository game key:
        unreal_tournament_99

Therefore, the explicit rsync_source is authoritative.


----------------------------------------------------------------
6.3 PLATFORM-SPECIFIC INSTALLERS
----------------------------------------------------------------

Allow different installers for different operating systems
when necessary.

Example:

    <os>
        <linux arch="x64">
            <exe>server_linux</exe>
            <installer>rsync</installer>
            <rsync_source>...</rsync_source>
        </linux>

        <windows arch="x64">
            <exe>server.exe</exe>
            <installer>steamcmd</installer>
            <mods>
                <mod key="default">
                    <name>Default</name>
                    <installer_name>123456</installer_name>
                    <installer_login>anonymous</installer_login>
                </mod>
            </mods>
        </windows>
    </os>

The application ID and executable names above are illustrative.

Platform-specific tags override root-level defaults using
the existing parser behavior.

When the resolved installer is SteamCMD, an inherited rsync
source must not be used.

When the resolved installer is rsync, inherited Steam fields
must not trigger SteamCMD.

Only validate and execute the active installation method.

Do not advertise a platform as automatically installable if
its corresponding repository package or Steam source is
not available.


================================================================
7. XML PARSER AND EDITOR
================================================================

Review and update:

    modules/config_games/server_config_parser.php

Existing functions:

    config_os_names()
    resolve_config_os()
    apply_os_block()
    os_for_install_row()
    read_server_config()
    config_import_mods()
    read_server_config_for_import()
    xml_get_mod()

Existing apply_os_block() behavior:

    Platform-specific children replace corresponding
    root-level children.

    The platform's exe tag becomes server_exec_name.

Retain this behavior.

CRITICAL EXISTING BUG:

    update_actions.php currently calls:

        $server_xml = read_server_config($xml_abs);

    If a game supports both platforms and no OS is supplied,
    resolve_config_os() defaults to Linux.

There were 110 dual-platform XML definitions when inspected.

Correct installation controller sequence:

    1. Resolve the destination agent.
    2. Resolve and verify the agent operating system.
    3. Load the XML for that operating system.
    4. Validate the selected installation definition.
    5. Resolve the game directory.

Use the existing:

    os_for_install_row($home_info)

and agent platform information where appropriate.

Relevant helper:

    includes/functions.php

Function:

    game_host_platform($remote)

Be aware that game_host_platform() currently treats a
non-Cygwin response as Linux.

An empty, invalid, or failed agent OS response must not
silently become Linux.

Reject unknown or contradictory platform information.

Update:

    modules/config_games/config_servers.php

Relevant functions:

    config_games_schema_order()
    config_games_validate_xml_file()
    config_games_validate_section_update()

Ensure the editor:

    - Recognizes rsync_source.
    - Preserves XML element ordering.
    - Preserves OS-specific source definitions.
    - Does not discard unfamiliar fields when saving.
    - Validates conditional installer requirements.
    - Does not expose the source as a customer setting.

Update:

    modules/config_games/xml_tag_descriptions.php

Document:

    installer
    installer_name
    installer_login
    rsync_source
    pre_install
    post_install
    lock_files

Also inspect the existing configuration creation wizard:

    modules/config_games/create.php
    modules/config_games/set_mods.php

Ensure creating or editing an XML does not reintroduce
invalid Steam application IDs or omit rsync source fields.

This is configuration authoring functionality, not a
runtime installation-method selector.


================================================================
8. CENTRAL INSTALLATION DEFINITION RESOLVER
================================================================

Create a small shared PHP helper for resolving and validating
the effective installation definition.

Suggested new file:

    includes/game_installation.php

Suggested responsibilities:

    resolve_game_installation_definition()
    validate_rsync_source()
    validate_steam_installation()
    resolve_installation_hooks()

Names are proposals. Follow repository naming conventions.

The resolver should produce a normalized structure containing:

    game_key
    os
    architecture
    installer
    mod_key
    app_id
    installer_login
    beta
    beta_password
    rsync_source
    executable
    executable_location
    pre_install
    post_install
    lock_files

Do not include credentials in logs or public API responses.

Keep the XML parser responsible for XML parsing.
Keep the installer controller responsible for orchestration.
Keep agents responsible for executing installation commands.

Reuse the resolver from all applicable installation paths.

Do not duplicate source validation between multiple panel
modules.


================================================================
9. GAME DIRECTORY CONTRACT
================================================================

Existing file:

    includes/game_path_helpers.php

Relevant functions:

    normalize_remote_path()
    remote_path_has_parent_segment()
    validate_game_key()
    remote_path_is_child_of()
    resolve_game_root()
    resolve_game_root_for_home()
    with_game_root()
    resolve_game_payload_path()

IMPORTANT:

The current actual payload directory is:

    <management_home>/gamefiles/

It is NOT:

    <management_home>/<game_key>/

An old comment in game_path_helpers.php still describes
the former layout. Correct misleading documentation.

Relevant existing variables:

    $home_info['home_path']
    $home_info['management_home']
    $home_info['game_key']
    $home_info['game_root']

The management home contains GSE management files.

The gamefiles directory contains the actual game payload.

Rsync must only write to the gamefiles directory.

It must never overwrite:

    Agent configuration.
    Management home files.
    Game lifecycle status files.
    Watchdog files.
    Other customer directories.
    Agent installation files.
    Shared content outside the game payload.

Use existing path helpers rather than concatenating paths
throughout the application.

On the agent:

    Validate game_key.
    Validate management_home.
    Derive the gamefiles directory.
    Check the canonical filesystem path.
    Reject traversal.
    Reject escaping symlinks and Windows junctions.
    Validate executable and working-directory paths.

The new RPC must receive the management home and game key.

It must not receive an already-resolved gamefiles path and
then append another gamefiles directory.

Acceptance test:

    Correct:
        /users/gameserver/123/gamefiles/

    Incorrect:
        /users/gameserver/123/gamefiles/gamefiles/


================================================================
10. PANEL RPC WRAPPER
================================================================

File:

    includes/lib_remote.php

Existing class:

    RemoteLibrary

Existing relevant methods:

    encrypt_params()
    add_enc_chk()
    sendRequest()
    steam_cmd()
    masterServerUpdate()
    rsync_progress()
    get_log()
    exec()
    lock_files_text()
    lock_additional_home_files()
    what_os()

The start_rsync_install() wrapper is missing.

Restore a proper encrypted RPC wrapper following the existing
SteamCMD wrapper conventions.

IMPORTANT:

The two existing legacy agent RPCs have incompatible
parameter contracts.

Do not simply restore the old wrapper and hope that it works
on both platforms.

Recommended safe cutover:

    Keep legacy start_rsync_install temporarily.

    Introduce a versioned common RPC:

        start_rsync_install_v2

    Use the same argument order and interpretation on both
    agents.

Proposed contract:

    home_id
    management_home
    game_key
    rsync_source
    exec_folder_path
    exec_path
    precmd
    postcmd
    files_to_lock_unlock
    protected_files
    install_mode

Encrypt each parameter using the existing mechanism.
Append the existing encryption-check parameter.

Define and document the exact RPC response format.

At minimum:

     1 = Installation successfully accepted.
     0 = Installation rejected.
    -1 = Communication or RPC failure.

If richer structured results are supported safely by the
existing RPC framework, include a job identifier and
machine-readable failure reason.

An accepted installation is not a completed installation.

Do not interpret an unexpected response, XML-RPC fault,
null response, or negative return code as success.

Add a corresponding status RPC:

    installation_status

or extend an existing suitable status interface if one is
found during implementation.

The same status contract must exist on both agents.

Implement capability or version checking before invoking
the new RPC on an older agent.

Never automatically fall back to SteamCMD because an agent
does not support the new rsync RPC.


================================================================
11. CENTRAL INSTALLATION CONTROLLER CHANGES
================================================================

File:

    modules/gamemanager/update_actions.php

Function:

    gamemanager_trigger_update_install()

Existing important variables:

    $home_id
    $mod_id
    $modkey
    $mod_xml
    $server_xml
    $installer_name
    $precmd
    $postcmd
    $exec_folder_path
    $exec_path
    $master_server_home_id
    $remote
    $settings
    $login
    $pass
    $betaname
    $betapwd
    $arch
    $lockFiles
    $cfg_os

Existing options:

    master_server_home_id
    settings
    steam_mode

Refactor the controller to use an explicit dispatch structure.

Conceptually:

    switch ($installation['installer']) {

        case 'steamcmd':
            Validate Steam definition.
            Execute SteamCMD RPC.
            break;

        case 'rsync':
            Validate repository source.
            Verify agent support.
            Execute rsync installation RPC.
            break;

        case 'manual':
            Report manual installation required.
            break;

        default:
            Apply temporary legacy compatibility rules.
            Otherwise return unsupported installer error.
    }

Preserve:

    - Home and mod validation.
    - Agent connectivity checks.
    - Existing access controls.
    - Running-server protection.
    - Existing installation detection.
    - Master-server installation functionality.
    - Existing SteamCMD behavior during migration.

Check for an already-running game using the current
authoritative lifecycle status where available.

Do not rely exclusively on old screen state when the
current game lifecycle manager provides better information.

Preserve existing result keys:

    trigger
    home_id
    mod_id
    ok
    pending
    started
    already_running
    completed
    message
    output

Extend as needed:

    installer
    installation_id
    installation_state
    error_code

Do not put raw pre-install and post-install scripts,
credentials, or secrets into publicly visible output or
billing trace logs.

An rsync error must remain an rsync error.


================================================================
12. EXISTING INSTALLATION ENTRY POINTS
================================================================

All installation entry points must use the same installer
selection and validation logic.


----------------------------------------------------------------
12.1 MANUAL INSTALL/UPDATE
----------------------------------------------------------------

Files:

    modules/gamemanager/update_server.php
    modules/gamemanager/monitor_buttons.php
    modules/gamemanager/group_operations.php

update_server.php already calls the central controller.

monitor_buttons.php already provides a generic Update button.

Retain the existing user interface.

Do not add separate SteamCMD and rsync selection buttons.

Use an installer-neutral icon and status message if required.

Remove Steam-only assumptions from the generic update action.

Inspect group_operations.php and any bulk actions for
installation or update entry points.


----------------------------------------------------------------
12.2 BILLING AND ORDER PROVISIONING
----------------------------------------------------------------

Files:

    modules/billing/create_servers.php
    modules/billing/includes/provision_body.php
    modules/billing/payment_success.php

Existing constant:

    BILLING_INSTALL_MECHANISM

Existing result variable:

    $autoInstall

Existing installation result variables:

    $install_result
    $install_message
    $order_failed
    $order_failure_reason

Current result states include:

    pending
    already_running
    started
    completed
    failed

Retain compatibility with these states.

Ensure that newly ordered rsync games automatically install
through the same controller.

Ensure retries do not:

    Create duplicate homes.
    Create duplicate FTP users.
    Allocate duplicate ports.
    Charge the customer again.
    Start concurrent installation jobs.

An order being provisioned and its game installation being
complete are different events.

Do not announce that the game is installed merely because
an asynchronous installation job was accepted.

Inspect existing customer email and payment-success messages.

Make actual installation completion available to billing
and the game management interface.

Do not change billing/payment behavior unrelated to this
installation project.


----------------------------------------------------------------
12.3 RESELLER INSTALLATION
----------------------------------------------------------------

File:

    modules/reseller/assign_server.php

Existing obsolete code:

    $_POST['installation']

    rsync.gameserverpanel.org

    modules/gamemanager/rsync.list

    $remote->start_rsync_install(...)

Current code constructs the rsync path from protocol/query
names and attempts to use an obsolete public mirror.

Replace this path with the shared installation controller.

Do not restore rsync.list or public mirror selection.

Ignore or reject client-supplied installation method values.

Determine the installer from the selected platform XML.

Preserve reseller permissions, slot accounting, allocation,
and existing provisioning behavior.


----------------------------------------------------------------
12.4 EXTERNAL API
----------------------------------------------------------------

File:

    api.php

Existing update action:

    if ($request[0] == "update")

Currently checks:

    $_POST['type'] == "steam"
    $_POST['type'] == "master"

The Steam branch duplicates installation logic.

It also derives OS information from legacy game-key suffixes.

Modern GSE game keys no longer reliably contain those suffixes.

Replace duplicated installer execution with the central
controller.

Provide an installer-neutral update action.

Preserve backwards compatibility for legitimate existing
Steam-only API clients.

A legacy Steam request must not force SteamCMD onto a game
whose authoritative installer is rsync.

Preserve explicit master-server API behavior and
authorization checks.

Return accurate installation acceptance and error results.


================================================================
13. PRE-INSTALL AND POST-INSTALL SCRIPTS
================================================================

Existing script-related variables:

    precmd
    postcmd
    def_precmd
    def_postcmd

Current precedence:

    1. Per-home/mod override.
    2. Database default override.
    3. XML pre_install or post_install.

Relevant files:

    modules/gamemanager/update_actions.php
    modules/user_games/install_cmds.php
    modules/reseller/assign_server.php
    includes/database_mysqli.php
    modules/config_games/module.php

IMPORTANT:

Changing XML files alone does not guarantee that the
new scripts will be executed.

Existing database overrides may still contain older
game-download scripts.

Audit all relevant database-stored hooks read-only.

Report any hook that:

    Downloads the full game.
    Executes SteamCMD.
    Executes rsync as a second game installer.
    Extracts installation archives.
    Removes existing game files.
    Replaces customer configuration unconditionally.

Do not automatically erase legitimate administrator
customizations.

Define a migration procedure for obsolete installation
overrides, with backups and rollback capability.

Existing bug discovered in:

    modules/user_games/install_cmds.php

The default post-install display logic references def_precmd
where def_postcmd should be used.

Correct and test this as part of hook handling.

For migrated rsync games:

    pre_install:
        Prepare necessary local configuration or directories.

    Native rsync installer:
        Transfer game payload.

    post_install:
        Configure the installed game.
        Create missing configuration files.
        Prepare runtime scripts where needed.

Post-install must not download the full game again.

Configuration operations must be repeatable and safe when
an existing game server is updated.

Do not overwrite customer modifications without an explicit
and documented configuration rule.


================================================================
14. LINUX AGENT IMPLEMENTATION
================================================================

Repository:

    gse-agent-linux

Primary file:

    agent_core.pl

Existing relevant functions:

    start_rsync_install()
    rsync_progress()
    create_bash_scripts()
    create_screen_id()
    create_screen_cmd()
    backup_home_log()
    check_b4_chdir()
    create_secure_script()
    lock_additional_files_logic()
    get_log()
    stop_update()
    is_screen_running()
    shell_single_quote()
    validate_game_key_without_decrypt()

Existing legacy start_rsync_install() arguments:

    home_id
    home_path
    url
    exec_folder_path
    exec_path
    precmd
    postcmd
    filesToLockUnlock

Existing constants:

    AGENT_RUN_DIR
    MANUAL_TMP_DIR
    SCREEN_LOGS_DIR
    AGENT_RSYNC_GENERIC_LOG
    SCREEN_TYPE_UPDATE

Rsync binary:

    /usr/bin/rsync

Linux already requires rsync during agent installation:

    install.sh
    install_agent_prereqs.sh
    requirements.json

Do not introduce another dependency installer.

Implement the common v2 RPC and register it in the existing
XML-RPC dispatch table.

Validate the management home and derive gamefiles using the
existing lifecycle path conventions.

Preserve Linux-specific ownership, group access, and runtime
permissions.

Use the actual agent service account.

Do not run rsync as root.

Avoid unsafe privileged shell execution.

Existing create_secure_script() can make executables
immutable using chattr.

That behavior requires careful review because newer
lock-list rules say only explicitly listed XML files should
be locked.

Do not automatically make every executable immutable.

Reuse the existing safe file-locking implementation.

Restore required file protection even when installation
fails or is cancelled.


================================================================
15. WINDOWS AGENT IMPLEMENTATION
================================================================

Repository:

    gse-agent-windows

Primary file:

    AgentScripts/agent_core.pl

Existing relevant functions:

    start_rsync_install()
    rsync_progress()
    create_bash_scripts()
    create_screen_id()
    create_screen_cmd()
    backup_home_log()
    check_b4_chdir()
    get_log()
    stop_update()
    take_ownership()
    apply_lock_list()
    lock_one_file()
    agent_win_path()
    resolve_game_payload_root_without_decrypt()
    resolve_payload_root_for_current_rpc_without_decrypt()
    lifecycle_path_is_inside_without_decrypt()

Existing legacy start_rsync_install() arguments:

    home_id
    home_path
    url
    exec_folder_path
    exec_path
    precmd
    postcmd
    game_key

NOTE:

The eighth argument differs from the Linux agent.

This is why a common versioned RPC contract is required.

The Windows repository bundles rsync and Cygwin.

Use the existing executable and runtime:

    /usr/bin/rsync

Do not install another Cygwin environment.

The existing:

    resolve_payload_root_for_current_rpc_without_decrypt()

contains a temporary compatibility path that accepts an
already-resolved payload directory when game_key is absent.

The new rsync RPC must require game_key.

Do not use that permissive compatibility path for new
installations.

Use the validated management home and gamefiles directory.

Use the existing Windows ACL and ownership mechanisms.

Relevant modules:

    AgentScripts/GSE/LockList.pm
    AgentScripts/GSE/FileLock.pm
    AgentScripts/GSE/HomeAcl.pm

Preserve ACLs required for:

    gameserver service account.
    Game server execution.
    FTP access.
    Customer file management.

Do not take ownership recursively outside the target home.

Do not disable Windows ACL protections.

Do not assume POSIX ownership flags map correctly to Windows.

Test through the actual GSE-Agent service account.


================================================================
16. COMMON AGENT INSTALLATION CODE
================================================================

Prefer a shared Perl module with the same implementation
in both repositories.

Suggested paths:

    Linux:
        GSE/Installation.pm

    Windows:
        AgentScripts/GSE/Installation.pm

Follow existing shared-module patterns, such as:

    GSE/FastDlSync.pm
    GSE/LockList.pm
    GameManager.pm

The common implementation should handle:

    Installer source validation.
    Job state transitions.
    Installation argument construction.
    Safe process execution.
    Exit-code handling.
    Timeout behavior.
    Cancellation.
    Status-file writing.
    Logging.
    Cleanup.
    Retry handling.
    Protected file rules.

OS-specific adapters should handle:

    Native filesystem paths.
    Ownership.
    ACLs.
    Executable permissions.
    Service account requirements.
    Platform-specific process behavior.

Do not create two independent installation systems.


================================================================
17. RSYNC COMMAND AND SAFETY
================================================================

Current legacy command:

    /usr/bin/rsync
        --log-file=<global log>
        --archive
        --compress
        --copy-links
        --update
        --verbose
        rsync://$url
        $destination

Do not reuse this command unchanged.

Problems:

    1. The complete source URL is not safely validated.
    2. The code always prepends rsync://.
    3. Shell interpolation is unsafe.
    4. --update may skip files that should be replaced.
    5. --copy-links follows source symlinks.
    6. There is no explicit connection timeout.
    7. There is no partial-transfer recovery policy.
    8. A single generic log is shared by multiple jobs.
    9. Successful process launch is treated as success.

Suggested baseline argument list:

    /usr/bin/rsync
        --archive
        --no-owner
        --no-group
        --safe-links
        --partial
        --partial-dir=.gse-rsync-partial
        --contimeout=30
        --timeout=600
        --info=progress2
        --stats
        <validated-source>
        <validated-destination-with-trailing-slash>

Choose final flags after testing against the bundled
Windows rsync client and Linux packages.

Use argument-list process execution rather than concatenated
shell commands wherever practical.

If the existing screen runner requires a shell script,
generate it safely with properly escaped arguments.

Never use arbitrary source text directly as shell syntax.

Do not use:

    --delete
    --delete-excluded
    --inplace
    --copy-links
    --update

as default installation flags.

Reasons:

    --delete can remove customer files.
    --inplace can corrupt an existing file during interruption.
    --copy-links can bypass intended symlink boundaries.
    --update can silently skip necessary replacements.

Preserve safe internal symlinks on Linux.

Test Windows packages for unsupported symlinks,
case-insensitive filename conflicts, and invalid Windows names.

Compression may be enabled after benchmarking if useful.
It is not required for correctness.

Always preserve the source directory trailing slash.


----------------------------------------------------------------
17.1 SOURCE VALIDATION
----------------------------------------------------------------

Permit the existing private repository:

    rsync://files.vpn.isaserver.net/repository/games/

The game installation source must follow:

    rsync://files.vpn.isaserver.net/repository/games/
        <safe-repository-key>/<linux-or-windows>/

Validate the exact scheme, hostname, module, path structure,
and operating system.

Reject:

    Arbitrary external servers.
    Public mirror URLs.
    SSH command syntax.
    Shell metacharacters.
    User/password URL components.
    Alternate ports unless explicitly authorized in code.
    Parent directory traversal.
    Encoded traversal.
    Query strings.
    Fragments.
    Empty repository keys.
    Missing trailing slash.
    Cross-platform sources.
    Metadata or maintenance directories.

Perform validation in both the panel and the agents.

Allowing a source in XML does not remove the requirement
for agent-side validation.

Do not accept arbitrary rsync options from XML.

Future mods and tools may use their own approved repository
subtrees, but do not implement their installation as part
of the core game payload in this phase.


----------------------------------------------------------------
17.2 DESTINATION AND FILE PROTECTION
----------------------------------------------------------------

An install/update must not destroy:

    Customer configuration.
    Saved worlds.
    Database files.
    Player data.
    Custom maps.
    User-installed plugins.
    User-installed mods.
    Server-specific startup settings.

The absence of --delete is not sufficient.

Rsync can overwrite an existing file whose name matches
the source.

Introduce an optional XML protection tag if required:

    <rsync_protect>
        server.cfg
        config/server.ini
        saves/
        world/
    </rsync_protect>

Suggested semantics:

    One safe relative path per line.

    A directory entry protects its contents.

    Existing protected files are not overwritten.

    Missing protected files may be installed from the source
    during first installation or repair.

Validate each path.

Do not permit arbitrary absolute paths or traversal.

Use existing configuration_files information where
appropriate, but do not assume that configuration_files
contains every important customer-data path.

Preserve the existing lock_files semantics separately.

A locked executable may need to be unlocked temporarily
for installation.

A protected customer configuration should not be replaced.

Do not confuse those two concepts.

If rsync_protect is implemented, add it to:

    Root XML schema.
    OS-specific XML schema.
    XML editor.
    XML parser/resolver.
    XML tag documentation.
    Agent RPC contract.
    Catalog validation tools.

Document each game's data protection requirements before
enabling automatic updates for it.


================================================================
18. INSTALLATION SCRIPT FAILURE HANDLING
================================================================

Both existing agents contain create_bash_scripts().

Current generated runinstall.sh behavior:

    Run preinstall.sh.
    Run installation commands.
    Wait.
    Run postinstall.sh.

The installer return code is not reliably checked.

The post-install script can run even if rsync or SteamCMD
fails.

Do not change this shared function globally without first
assessing SteamCMD and legacy compatibility.

Implement a strict installation execution path for rsync.

Required sequence:

    1. Validate installation request.
    2. Acquire per-home installation lock.
    3. Create installation status record.
    4. Prepare destination.
    5. Validate repository availability.
    6. Unlock only required files.
    7. Execute pre-install.
    8. Check pre-install result.
    9. Execute rsync.
   10. Check rsync exit status.
   11. Verify expected payload files.
   12. Execute post-install.
   13. Check post-install result.
   14. Apply required permissions.
   15. Verify executable or required runtime files.
   16. Restore file protections.
   17. Report completed.
   18. Release installation lock.

On any failure:

    Record the failed phase.
    Record the exit code.
    Restore file protection.
    Release the installation lock.
    Keep useful diagnostic logs.
    Preserve customer data.
    Report installation failed.

On cancellation:

    Terminate the correct installation process tree.
    Do not execute post-install.
    Restore required file protection.
    Record cancelled.
    Release the installation lock.
    Preserve recoverable partial downloads.

Handle pre-install/post-install scripts that contain their
own multiple commands.

Do not assume set -e alone makes arbitrary shell scripts
reliable.

Review migrated scripts for explicit failure handling.

An existing game server must not be considered ready after
a partially failed payload update.

Document the repair/retry procedure.

Do not claim that an in-place rsync update is an atomic
whole-game update. It is not.


================================================================
19. INSTALLATION STATE AND LOGGING
================================================================

Existing:

    SCREEN_TYPE_UPDATE

    create_screen_id()

    get_log()

    stop_update()

    rsync_progress()

Keep compatibility with the existing update screen and
game server management interface.

Current rsync_progress() uses:

    du -sk <destination>

This measures destination size in KB.

It does not prove that an installation completed.

Retain it for existing consumers such as:

    modules/addonsmanager/addons_installer.php
    modules/litefm/fm_dir.php

Do not change its return contract.

Provide a separate structured installation status.

Suggested states:

    pending
    preparing
    pre_install
    downloading
    verifying
    post_install
    finalizing
    completed
    failed
    cancelled
    interrupted

Suggested status fields:

    installation_id
    home_id
    game_key
    installer
    state
    phase
    progress_percent
    bytes_transferred
    started_at
    updated_at
    completed_at
    exit_code
    error_code
    error_message

Use existing agent-controlled runtime storage where possible.

Existing constants include:

    AGENT_RUN_DIR
    MANUAL_TMP_DIR
    SCREEN_LOGS_DIR

Use per-home and per-installation status/log files.

Do not share one rsync_update_generic.log as the sole
installation log for all jobs.

Do not store authoritative job status in a customer-writable
gamefiles directory.

Write status atomically.

Never treat a missing screen session as proof of success.

If a job disappears without a terminal result, report
interrupted or unknown rather than completed.

Prevent concurrent installations for the same home.

Permit independent installations for different homes,
subject to reasonable resource limits.

Do not claim an exact transfer percentage unless the
rsync output provides reliable progress data.


================================================================
20. UPDATE SCREEN AND CANCELLATION
================================================================

File:

    modules/gamemanager/update_server.php

Current issue:

    If the update screen is no longer running, the page
    reports update_completed.

That can report a failed installer as successful.

Use the authoritative installation status instead.

Display:

    Installation method.
    Current phase.
    Transfer progress where available.
    Installation log.
    Completion.
    Failure reason.
    Cancellation status.

Reuse existing panel styles and navigation.

Add installer-neutral language strings where necessary.

Existing Steam Guard functionality remains SteamCMD-only.

Review stop_update() in both agents.

Its current behavior sends Ctrl+C to the screen session.

For new installation jobs, ensure cancellation:

    Affects only the intended job.
    Terminates rsync and relevant child processes.
    Does not continue into post-install.
    Records the correct terminal state.

Do not change or interfere with running game server
processes.


================================================================
21. EXISTING XML INVENTORY
================================================================

At investigation:

    229 XML files
    339 effective platform-specific configurations

Effective installer counts:

    SteamCMD:             231
    No installer:         104
    Rsync:                  3
    Custom installer:       1

Existing rsync declarations:

    unreal_tournament.xml
    teamspeak3.xml
    murmur.xml

These must be checked first.

They already declare rsync but lack the required explicit
repository source.

Existing SteamCMD declarations without a valid positive
numeric installer ID were found in:

    factorio.xml
    sinusbot.xml
    minecraft.xml
    spunkybot.xml
    fivem.xml
    urban_terror_4.xml
    bigbrotherbot.xml
    ut3.xml
    terraria.xml

Urban Terror has affected definitions for both platforms.

These are high-priority migration candidates, not an
exhaustive list of incorrect installers.

Do not assume the remaining numeric Steam application IDs
are correct.

Re-audit the complete catalog.


================================================================
22. XML CATALOG MIGRATION
================================================================

Directory:

    modules/config_games/server_configs/

For every XML and supported OS, determine:

    1. Game key.
    2. Platform.
    3. Architecture.
    4. Existing installer.
    5. Existing Steam app ID.
    6. Existing Steam login requirement.
    7. Official dedicated server availability.
    8. LinuxGSM installation method.
    9. Available private repository package.
   10. Package version.
   11. Expected executable path.
   12. Existing pre/post-install download behavior.
   13. Customer data that requires protection.
   14. License and hosting restrictions.
   15. Proposed corrected installation method.
   16. Installation test result.

Source priority:

    Official dedicated server documentation.
    SteamCMD application information.
    LinuxGSM game configuration.
    Official game release/download sources.
    Existing verified file repository packages.

Use the actual file server inventory.

Do not invent repository paths.

Check each repository package's extracted contents and
expected executable before assigning its source to XML.

A directory existing on the repository is not sufficient
proof that the game is installable.

Do not mark a game as supported if it requires missing
commercial game data, unavailable dependencies, or a license
that does not permit the intended hosting use.

Do not make the private repository publicly accessible.

Do not assume that an Internet-downloadable package
automatically grants redistribution or hosting rights.

Report games that cannot be migrated.

Preserve game keys and existing mod identities to avoid
breaking database relationships and existing customers.


----------------------------------------------------------------
22.1 FIRST MIGRATION BATCH
----------------------------------------------------------------

Use the following verified file repository paths:

Teeworlds:

    games/teeworlds/linux/
    games/teeworlds/windows/

Urban Terror 4:

    games/urban_terror_4/linux/
    games/urban_terror_4/windows/

Factorio:

    games/factorio/linux/

ET: Legacy:

    games/etlegacy/linux/

QuakeWorld:

    games/quakeworld/linux/

These packages were downloaded and their expected
dedicated-server executables were verified.

Teeworlds also passed direct cross-platform rsync testing.

Teeworlds currently has a SteamCMD definition, so use it
as a temporary isolated rsync test fixture first.

Do not permanently replace a valid official SteamCMD
installation method merely because an rsync package exists.

Urban Terror is the preferred first real non-Steam
migration candidate.

Then migrate the existing rsync declarations where their
platform packages actually exist.

Examples requiring careful mapping:

    unreal_tournament:
        Repository path uses unreal_tournament_99.

    murmur:
        Windows package exists.
        Linux package must be separately verified or obtained.

    teamspeak3:
        Linux and Windows packages exist.


----------------------------------------------------------------
22.2 REMAINING MIGRATION BATCHES
----------------------------------------------------------------

Batch 1:
    Verified non-Steam games with usable repository packages.

Batch 2:
    Existing broken or incomplete rsync definitions.

Batch 3:
    Games currently using fake or invalid Steam app IDs.

Batch 4:
    Games with no installer and verified standalone packages.

Batch 5:
    Remaining SteamCMD definitions requiring ID, login,
    architecture, or platform corrections.

Batch 6:
    Games requiring additional downloads or manual
    installation.

Validate and test each batch before proceeding.

Do not perform a global string replacement of:

    <installer>steamcmd</installer>

Do not remove post-install scripts indiscriminately.

Remove only their obsolete game payload installation
responsibilities while preserving necessary configuration.


================================================================
23. LINUXGSM XML GENERATOR AND AUDIT TOOLS
================================================================

Existing directory:

    tools/lgsm_xml/

Relevant files:

    generate.py
    install_steps.py
    update_existing.py
    add_linux_blocks.py
    steam_info.py
    audit_catalog.py
    compare.py
    game_list.py
    extra_games.py
    check_xml.php
    check_merged.php
    test_audit_catalog.py
    README.md

Existing generate.py functions:

    game_xml()
    platform_xml()

Current game_xml() behavior writes a root SteamCMD
installer when game["steam"] is true.

Update the internal representation to support
platform-specific installation methods.

Add support for:

    installer
    rsync_source
    rsync_protect, if implemented
    Existing SteamCMD fields

Ensure future generation or LinuxGSM refreshes do not:

    Remove rsync source definitions.
    Replace valid rsync games with SteamCMD.
    Put full game downloads into post_install.
    Remove platform-specific installer overrides.
    Remove manually maintained GSE configuration.
    Reintroduce invalid application IDs.

The audit should classify each platform as:

    Valid SteamCMD.
    Valid rsync.
    Manual installation.
    Legacy compatibility required.
    Invalid or incomplete installer.
    Missing repository package.
    Missing platform support.

Provide a machine-readable catalog audit report.

Add a human-readable summary to the project documentation.


================================================================
24. BILLING GAME REFERENCE PARSER
================================================================

File:

    modules/billing/includes/game_reference_parser.php

Currently exposes installer and mod-specific
installer_name/installer_login fields.

Update as needed to recognize:

    rsync_source
    Platform-specific installer definitions
    Manual installation requirements
    Repository availability status, if consumed by provisioning

Inspect consumers such as:

    modules/billing/docs.php

Do not unnecessarily expose the private file server URL to
customers on the public ordering website.

Internal installer availability and customer-visible game
availability are different concerns.

Integrate with existing order eligibility and resource
allocation logic without modifying unrelated CPU, RAM,
disk, or location thresholds.

A platform without a usable installation method must not
be advertised as automatically provisionable.


================================================================
25. AUTOMATED GAME TESTER
================================================================

Linux agent:

    scripts/game-tester/gse_game_test.py

Existing tester currently accepts:

    steamcmd
    copy

It explicitly skips rsync because the source was previously
assumed to be a panel setting rather than an XML field.

Update the tester to support the new rsync XML contract.

Relevant function:

    load_plan()

Relevant existing plan fields:

    installer
    game_key
    exe
    exe_location
    post_install
    os_available
    os_missing

Add the validated rsync source and file-protection rules.

The game tester must exercise the actual installation
contract rather than inventing a separate installation
method with different semantics.

Preserve:

    Isolated test homes.
    Port allocation.
    Disk capacity checks.
    Installation reporting.
    Existing startup tests.
    Existing stop tests.
    Existing resource monitoring.

Find and update any corresponding game tester in the
Windows or separate GSE game tester repositories.

Ensure generated test reports distinguish:

    Download success.
    Payload validation.
    Post-install success.
    Dedicated server startup.
    Query response.
    Clean shutdown.

A successful rsync download is not equivalent to a
successfully operating game server.


================================================================
26. FILE SERVER UPDATER SAFETY
================================================================

The repository updater already maintains current versions
and older package versions.

Before broad rollout, inspect:

    repo-update.py
    sources.json
    repo-sync.sh
    repo-sync.timer

Potential race:

    A repository package can be replaced while one or more
    agents are downloading it.

The installer must not produce a mixed-version game payload.

Evaluate and implement an appropriate strategy, such as:

    Serving an immutable package version for the duration
    of an installation.

    Coordinating package publication with active transfers.

    Validating package generation before and after transfer,
    then rejecting/retrying inconsistent installations.

Choose a design compatible with the current repository
updater.

Do not expose hidden maintenance metadata merely to
implement this feature.

Do not introduce public write access.

The basic rsync transport already works; file server
changes should be limited to what is necessary for
reliable installation and version consistency.


================================================================
27. REQUIRED UNIT AND INTEGRATION TESTS
================================================================

PANEL TESTS

Create or extend tests for:

    XML schema acceptance.
    Root rsync_source.
    OS-specific rsync_source.
    OS-specific installer overrides.
    Correct Windows XML selection.
    Correct Linux XML selection.
    Unsupported operating system.
    Invalid Steam application ID.
    Missing Steam application ID.
    Missing rsync source.
    Invalid rsync source.
    Unauthorized repository host.
    Path traversal.
    Missing trailing slash.
    Incorrect OS repository directory.
    Encrypted RPC parameter order.
    RPC success and failure handling.
    Duplicate installation requests.
    Existing running game protection.
    Reseller provisioning.
    API installation/update behavior.
    Billing new order provisioning.
    Billing installation retry.
    Manual installation status.
    Legacy SteamCMD compatibility.

Existing relevant test locations:

    modules/config_games/tests/ConfigurationSyncTest.php
    modules/config_games/tests/validate_server_configs.php

    modules/gamemanager/tests/

    modules/billing/tests/GameReferenceParserTest.php
    modules/billing/tests/GameReferenceCoverageTest.php
    modules/billing/tests/OrderOptionsInstallTest.php

    tests/game_selector_test.php

Add dedicated installation-controller tests.

Use existing fixtures and mocking conventions.


AGENT TESTS

Test both agents with:

    Identical RPC argument contracts.
    Encryption checks.
    Valid rsync source.
    Invalid rsync source.
    Valid management home.
    Invalid management home.
    Invalid game key.
    Escaping symlink.
    Windows junction escape.
    Correct gamefiles resolution.
    Directory names containing spaces.
    Executable paths containing spaces.
    Correct argument escaping.
    Installer success.
    Installer failure.
    Connection timeout.
    Transfer timeout.
    Partial transfer.
    Retry after failure.
    Post-install not executed after failed transfer.
    Post-install failure.
    Cancellation.
    Installation status persistence.
    Concurrent installation rejection for the same home.
    Concurrent installations for different homes.
    Preservation of customer configuration.
    File lock restoration.
    Permission restoration.
    Agent restart during installation.

Relevant existing Linux tests:

    tests/lock_list_test.pl
    tests/validate_lifecycle_game_key_contract.sh
    tests/validate_linux_agent_contract.sh
    tests/validate_steamcmd_bootstrap_payload.sh
    tests/validate_requirements.sh

Relevant existing Windows tests:

    tests/file_lock_test.pl
    tests/home_acl_test.pl
    tests/lock_list_test.pl
    tests/validate_game_key_payload_boundary.sh
    tests/validate_agent_scripts_layout.sh
    tests/validate_steamcmd_bootstrap.sh
    tests/validate_requirements.sh
    tests/validate_screen_cmd_path_guard.sh

Agent parity checker:

    gse-panel/tools/agent_parity_check.py

The new RPCs and shared functionality must exist on both
agents.

Do not increase agent parity drift unnecessarily.

Update the existing CI/release validation workflows to run
the new tests.

Run complete relevant regression suites before release.


================================================================
28. REAL SERVER ACCEPTANCE TESTS
================================================================

Perform tests on authorized isolated game homes:

    DC Linux: game4
    KC Windows: game3

Do not use existing customer game homes.


TEST 1: SMALL RSYNC INSTALLATION

    Game: Teeworlds

    Use an isolated rsync XML fixture.

    Perform a real panel-driven installation.

    Verify:

        Correct OS selection.
        Correct repository source.
        Correct gamefiles destination.
        Complete file transfer.
        Matching executable checksum.
        Correct ownership and permissions.
        Successful installation status.
        Successful dedicated server startup.
        Successful query response where supported.
        Successful shutdown.


TEST 2: LARGE RSYNC INSTALLATION

    Game: Urban Terror 4

    Perform Linux and Windows installations.

    Verify:

        Approximately 1.4 GB payload per platform.
        Transfer duration.
        CPU usage.
        Disk activity.
        Network throughput.
        Correct executable.
        Game startup and shutdown.


TEST 3: CONFIGURATION PRESERVATION

    Modify a protected configuration file.
    Add a custom map or test customer-data file.
    Perform an update.

    Verify that protected customer data remains unchanged
    while eligible game files update correctly.


TEST 4: INTERRUPTED INSTALLATION

    Interrupt a transfer in a controlled test.

    Verify:

        Correct cancelled/interrupted status.
        No post-install execution.
        No false success report.
        Partial-transfer recovery.
        Successful subsequent repair.


TEST 5: INVALID SOURCE

    Use an intentionally nonexistent approved repository path.

    Verify:

        Installation fails clearly.
        No SteamCMD fallback.
        No post-install execution.
        No false completion.
        Billing does not mark the game installed.


TEST 6: BILLING

    Use the existing authorized test provisioning mechanism.

    Create a test rsync game order.

    Verify:

        One game home.
        Correct agent assignment.
        Correct ports.
        Correct FTP account.
        Correct automatic installation.
        Correct status.
        Successful startup.

    Retry a failed installation.

    Verify no duplicate billing or provisioning.


TEST 7: SIMULTANEOUS INSTALLATIONS

    Install different games on DC and KC simultaneously.

    Verify:

        Independent logs.
        Independent installation states.
        No shared-script collisions.
        No incorrect cancellation.
        File server remains operational.


TEST 8: STEAMCMD REGRESSION

    Select an existing supported Steam game.

    Verify installation through the existing SteamCMD flow.

    Verify:

        Application ID.
        Login.
        Platform selection.
        Mod selection.
        Update behavior.
        Existing permissions.
        Successful game startup.

    Test any Steam games requiring legacy compatibility
    before removing that compatibility path.


================================================================
29. IMPLEMENTATION PHASES
================================================================

PHASE 0: BASELINE

    Read repository instructions.
    Verify Git status.
    Preserve unrelated changes.
    Refresh repository inventory.
    Run existing relevant tests.
    Record baseline failures.

PHASE 1: XML CONTRACT

    Add rsync_source.
    Implement conditional installer validation.
    Add protected-file schema support as needed.
    Update editor and parser tests.
    Fix installation OS selection.

    Do not migrate production XML definitions yet.

PHASE 2: AGENT IMPLEMENTATION

    Implement common versioned rsync RPC.
    Implement shared installation logic.
    Add installation status.
    Implement strict failure handling.
    Implement cancellation and file protection.

    Test both agents.

PHASE 3: PANEL INTEGRATION

    Restore RPC wrapper.
    Implement central dispatch.
    Update manual installation UI.
    Update reseller path.
    Update API.
    Update billing integration.

    Test with mocked agents and isolated fixtures.

PHASE 4: END-TO-END PILOT

    Use authorized testing releases.
    Test Teeworlds on DC and KC.
    Test Urban Terror on DC and KC.
    Verify startup and shutdown.
    Verify failure handling and customer-data protection.

PHASE 5: XML CATALOG MIGRATION

    Audit all game definitions.
    Correct Steam application IDs and login methods.
    Convert verified non-Steam games to rsync.
    Remove obsolete installation commands from hooks.
    Audit database hook overrides.
    Update catalog generator and game tester.

    Commit and test each migration batch.

PHASE 6: COMPATIBILITY CLEANUP

    Remove obsolete public mirror references.
    Remove unused mirror-list logic.
    Remove invalid Steam installer workarounds after
    affected XML definitions are migrated.

    Evaluate stricter SteamCMD failure handling only after
    confirming that legacy workaround scripts are gone.

PHASE 7: RELEASE PREPARATION

    Complete regression tests.
    Complete agent parity verification.
    Update changelogs.
    Update implementation documentation.
    Produce migration report.
    Produce rollback instructions.
    Prepare coordinated releases.

PHASE 8: PRODUCTION CUTOVER

    Requires explicit production deployment authorization.

    Deploy compatible agent versions first.
    Verify agent RPC capability.
    Deploy compatible panel code and schema.
    Activate migrated XML definitions in tested batches.

    Do not automatically update all existing game servers.

    Existing installed games must continue operating.


================================================================
30. ROLLBACK STRATEGY
================================================================

Retain the legacy RPC during the compatibility period.

Keep backups of:

    Original XML definitions.
    Original database installation-hook overrides.
    Previous panel release.
    Previous Linux agent release.
    Previous Windows agent release.

Keep the XML schema backwards-compatible while migrating.

Do not remove legacy support before the new path has passed
real installation testing.

If the new rsync installer fails during rollout:

    Stop enabling additional rsync XML definitions.
    Preserve customer data.
    Record the failed installation.
    Restore compatible panel/XML versions if necessary.
    Repair the affected isolated installation.

Do not fall back automatically to an invalid SteamCMD
definition.

Rollback must not delete customer game payloads or saved
data.


================================================================
31. DOCUMENTATION DELIVERABLES
================================================================

Create implementation documentation in the established
project documentation structure.

Suggested primary feature document:

    docs/features/unified-game-installation.md

Document:

    XML installer contract.
    Root and platform-specific XML tags.
    Panel installation resolver.
    Agent RPC argument contract.
    Agent RPC responses.
    Installation status format.
    Rsync repository structure.
    Security requirements.
    Customer data protection.
    SteamCMD compatibility.
    Migration strategy.
    Test procedures.
    Release compatibility.
    Rollback procedure.

Create a catalog migration report.

Suggested report fields:

    XML filename
    Game key
    OS
    Architecture
    Old installer
    New installer
    Steam app ID
    Login requirement
    Repository source
    Package version
    Required executable
    Protection rules
    License status
    Test result
    Outstanding issues

Update existing:

    AGENTS.md, where architectural rules require updating.
    CHANGELOG.md
    docs/TODO.md
    docs/WORK_STATUS.md
    Existing XML documentation.
    Agent installation documentation.
    Game tester documentation.

Follow existing commit and release documentation practices.


================================================================
32. DEFINITION OF DONE
================================================================

The project is complete when:

[ ] Both agents implement the same rsync RPC contract.

[ ] The panel can invoke native rsync installation.

[ ] XML determines the installation method.

[ ] XML contains the correct installation source.

[ ] Linux and Windows platform selection is correct.

[ ] SteamCMD games retain their existing functionality.

[ ] Rsync games never invoke SteamCMD.

[ ] Rsync does not require Steam credentials.

[ ] Post-install runs only after successful rsync installation.

[ ] Failed installations are never reported as completed.

[ ] Customer configuration and saved data are preserved.

[ ] Installation logs and status are isolated per job.

[ ] Installation cancellation works.

[ ] Installation retries work.

[ ] Billing automatically installs rsync games.

[ ] Reseller provisioning uses the shared controller.

[ ] API installation/update uses the shared controller.

[ ] Legacy public mirror dependencies are removed.

[ ] XML generation preserves the new installer definitions.

[ ] The game tester supports rsync.

[ ] Teeworlds passes panel-driven Linux and Windows tests.

[ ] Urban Terror passes panel-driven Linux and Windows tests.

[ ] Windows installation is tested as the gameserver account.

[ ] Existing SteamCMD regression tests pass.

[ ] All 229 XML files, plus any newly added definitions,
    have been audited.

[ ] Every automatically installable platform has a verified
    installation source.

[ ] Remaining unsupported games are documented.

[ ] Agent parity checks pass.

[ ] All changes are documented and committed.

[ ] No unrelated development changes were overwritten.


================================================================
33. FINAL EXPECTED ARCHITECTURE
================================================================

                 GAME XML DEFINITION
                         |
                 Resolve target OS
                         |
                 Validate installer
                         |
                CENTRAL CONTROLLER
                         |
              +----------+----------+
              |                     |
          STEAMCMD                RSYNC
              |                     |
          Steam servers       Private repository
              |                     |
              +----------+----------+
                         |
                  GSE agent installs
                         |
                 Customer gamefiles
                         |
                Verify installation
                         |
                 Run post-install
                         |
                  Apply permissions
                         |
                Report installation
                         |
               Existing game lifecycle
                         |
                 Server ready to start


The same architecture must apply to:

    Manual installation.
    Game updates.
    Billing provisioning.
    Reseller provisioning.
    API-driven installation.
    Installation retries.
    Automated game testing.

There should be one authoritative installation system.

The XML decides what to install and where it comes from.

The panel coordinates the installation.

The agent performs and verifies the installation.

Post-install configures the installed game.

END OF IMPLEMENTATION DOCUMENT
================================================================
