<?php
// The agent log view helpers. Run from anywhere:  php modules/server/tests/agent_log_test.php
require_once dirname(__DIR__) . '/agent_helpers.php';
function al_assert($ok, $m) { if (!$ok) { fwrite(STDERR, "FAIL: $m\n"); exit(1); } echo "PASS: $m\n"; }

al_assert(agent_log_files('agent') === array('./agent_core.log', './gsp_agent.log', './agent.log'), 'the agent log is looked for as agent_core.log (Linux), then gsp_agent.log (Windows), then the old agent.log');
al_assert(agent_log_files('update') === array('./agent_core_update.log', './gsp_agent_update.log') && agent_log_files('anything') === agent_log_files('agent'), 'the update log is its own pair of files; anything else means the agent log');
$text = '';
for ($i = 1; $i <= 500; $i++) { $text .= "line $i\n"; }
$t = agent_log_tail($text, 300);
al_assert($t['total'] === 500 && $t['shown'] === 300 && strpos($t['text'], "line 201\n") === 0 && substr($t['text'], -8) === 'line 500', 'only the last 300 of 500 lines are shown, ending with the newest');
$t = agent_log_tail("a\r\nb\r\n", 300);
al_assert($t['text'] === "a\nb" && $t['total'] === 2 && $t['shown'] === 2, 'a short log is shown whole, Windows line endings included');
$t = agent_log_tail('', 300);
al_assert($t['text'] === '' && $t['total'] === 0 && $t['shown'] === 0, 'an empty log has no lines');
$t = agent_log_tail("  \n\n", 300);
al_assert($t['shown'] === 0, 'a log of only blank lines counts as empty');
echo "All agent log tests passed.\n";
