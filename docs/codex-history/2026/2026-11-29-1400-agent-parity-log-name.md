# Task
Make the agent log name fixed (not a setting) and bring the Linux and Windows agents to the same behaviour toward the panel.

## User Request
"We don't need the log name to be a configuration option in the agents. Yes there should be no difference in them. They were the same in OGP except when creating the server start bat file and that's what we want. But we made many changes focused on the Windows agent and ignored the Linux agent. Now the Linux agent needs to match the windows in function. The windows is what we kept testing."

## Problem
The log name was a `logfile` setting in Cfg/Config.pm. Kansas City's config (from its first install) said gsp_agent.log, the others agent_core.log, and the panel needed a list of names. More generally the two agents had drifted.

## Findings (measured, not assumed)
Function names alone mislead (the Linux agent defines some functions indented, which a first pass missed; it is also the larger file, 9,169 lines against 7,708). The right comparison is what the panel can call and the shared modules:
- 74 RPC methods in both, 8 only Linux, 1 only Windows (never called by the panel).
- GameManager.pm is byte for byte identical; OS parts are in GameManagerLinux.pm and GameManagerWin.pm.
- agent_core.pl: 101 functions identical, 85 different, 97 only Linux, 81 only Windows. The differences are in lifecycle (written twice), status, backups, updates, Linux-only extras and dead code.
- 11 agent tests fail on the untouched code (7 Windows, 4 Linux Perl), same result with the change stashed.

## Files Changed
gse-agent-linux and gse-agent-windows: agent_core.pl (AGENT_LOG_FILE is AGENT_RUN_DIR . '/agent_core.log'), Cfg/Config.pm.default, agent_conf.sh, the installers (gse-agent-linux-install.sh, Installer-Agent-Windows.ps1, gse-agent-windows-install.ps1) lost the logfile line, CHANGELOG.md, docs/TODO.md. gse-panel: tools/agent_parity_check.py, tools/agent_parity_baseline.json, docs/AGENT_PARITY.md, docs/features/agent-panel-contract.md, docs/TODO.md.

## Architecture Decisions
- One fixed log name per agent folder, not a setting. The screen configuration `logfile` line in agent_core.pl is a different thing and stays.
- Parity is enforced by a ratchet check, not by a one-off port: new one-sided RPC methods or functions, or any difference in GameManager.pm, fail it.
- Order of work and the end state (agent_core.pl identical in both repositories) are in docs/AGENT_PARITY.md.

## Validation Performed
Both agent_core.pl compile (perl -c, no stubs needed here). bash -n on the changed shell scripts. PowerShell not run (no pwsh here); the removed lines were single array elements and braces and parentheses balance. All agent tests give the same result with and without the change. The parity check was tested for drift: a changed GameManager.pm, a new one-sided RPC method and a new one-sided function each fail it.

## Remaining Work
The work queue in docs/AGENT_PARITY.md. Not released: the agent changes are on `working` only.
