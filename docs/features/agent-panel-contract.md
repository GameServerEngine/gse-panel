# The panel does not know what kind of agent it talks to

Owner rule (2026-11-29): the Linux and Windows agents behave the same toward the panel, apart from what the operating system forces,
and the panel never needs to know or care which one it is. A difference belongs inside the agent, never in a panel list.

Names every agent uses, in its own folder (the folder the panel's file calls start from):
- agent_core.log: the agent's log. Set by `logfile` in Cfg/Config.pm (default `<agent folder>/agent_core.log`).
- agent_core_update.log: the agent's update log.

If a machine writes its log somewhere else, correct that machine's Cfg/Config.pm. Do not add a name to the panel.
(Update refreshes Cfg/Config.pm.default, never Config.pm, so an old install keeps an old value until it is corrected.)

Open: the panel still branches on the agent's OS in about twenty places (modules/server/edit_server.php, arrange_ports.php,
modules/gamemanager, includes/lib_remote.php). Each needs a look: a real OS difference (a path) or something the agent should hide.
