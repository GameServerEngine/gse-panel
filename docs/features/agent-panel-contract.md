# The panel does not know what kind of agent it talks to

Owner rule (2026-11-29): the Linux and Windows agents behave the same toward the panel, apart from what the operating system forces,
and the panel never needs to know or care which one it is. A difference belongs inside the agent, never in a panel list.

Names every agent uses, in its own folder (the folder the panel's file calls start from):
- agent_core.log: the agent's log. Fixed in the agent's code (agent_core.pl, AGENT_LOG_FILE); it is not a setting.
- agent_core_update.log: the agent's update log.

An agent installed before this change may still carry an old `logfile` line in Cfg/Config.pm; the agent ignores it from the release that has this change.
How close the two agents are is measured by tools/agent_parity_check.py; see docs/AGENT_PARITY.md.

Open: the panel still branches on the agent's OS in about twenty places (modules/server/edit_server.php, arrange_ports.php,
modules/gamemanager, includes/lib_remote.php). Each needs a look: a real OS difference (a path) or something the agent should hide.
