<?php
/*
 * The person's own earlier questions and answers for the chat they have open, for the page to show.
 * It reads only the signed-in user's rows of assistant_log, and a server chat is checked again with
 * assistant_open_home (inside assistant_scope_resolve) before anything is returned.
 * This is display only. It is never sent to the model.
 *
 * POST: scope, csrf, and optionally before (a log id: give the page before it).
 */

require_once(__DIR__ . '/assistant_boot.php');

function assistant_history_main()
{
	global $db;
	$ctx = assistant_boot();
	if ($ctx === null) {
		return;
	}
	list($panel_root, $user_id) = $ctx;
	require_once(__DIR__ . '/assistant_tools.php');
	require_once(__DIR__ . '/assistant_history.php');

	$scope = assistant_scope_resolve($db, $user_id, isset($_POST['scope']) ? (string)$_POST['scope'] : '');
	if ($scope === null) {
		return assistant_json(403, array('text' => 'Open the assistant from your server page in Game Monitor.'));
	}
	assistant_ensure_tables($db);
	assistant_json(200, assistant_history_fetch($db, $user_id, $scope['key'], isset($_POST['before']) ? (int)$_POST['before'] : 0));
}

assistant_history_main();
?>
