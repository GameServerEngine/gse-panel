# configuration_files only inside the per-OS blocks

Owner: Claude. Branch: working. Baseline: c08da695. Decision (owner, 2026-12-09): `configuration_files` exists only in `<os><windows>/<linux>`; the root-level option is removed.

Acceptance: schema has no root element; no game XML uses it at root; editor never offers it at root; readers use the merged per-OS config.

## 2026-12-09 (Claude)
- Schema: root `configuration_files` removed (kept in os_platform_type). config_servers.php schema_order entry removed; xml_tag_descriptions says per-OS only; test updated.
- Migrated by script (block moved into every platform block the XML has): 32 files in modules/config_games/server_configs. NOT migrated: starbound.xml.inactive, unturned.xml.inactive (owned by leroy, mode 640; not bypassed). Next action: leroy/owner makes them writable, then rerun the migration (move root block into both os blocks).
- Readers (user_fastd, editconfigfiles, monitor_buttons) already use read_server_config with the OS merged: no change. billing game_reference_parser read root only: now reads the platform block; billing fixtures migrated. tools/lgsm_xml audit_install protected_candidates reads cf from the platform block only (tests updated).
- Tests: validate_server_configs PASS; installation_editor_test, GameReferenceParserTest, lgsm test_install_guard pass; test_audit_install has 4 failures that exist without this change. audit_config_files table unchanged (77 blocks / 67).
