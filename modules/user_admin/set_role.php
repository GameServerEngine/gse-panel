<?php
/*
 * Saves one user's role from the Users list (no page reload). Called with type=cleared, POST: user_id, role.
 * Answers JSON: {"ok":true,"role":"vip"} or {"ok":false,"message":"..."}.
 * Cross-site posts are already refused by includes/request_guard.php; the rules for who may get which role
 * are in includes/user_roles.php and are the same ones Edit Profile uses.
 */
function exec_module()
{
	require_once('includes/user_roles.php');
	global $db;
	header('Content-Type: application/json');

	if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !isset($_POST['user_id'], $_POST['role']))
	{
		echo json_encode(array('ok' => false, 'message' => 'Send user_id and role by POST.'));
		return;
	}

	$role = (string)$_POST['role'];
	$error = panel_save_user_role($db, $_SESSION['user_id'], (int)$_POST['user_id'], $role);
	if ($error !== '')
	{
		echo json_encode(array('ok' => false, 'message' => $error));
		return;
	}
	echo json_encode(array('ok' => true, 'role' => $role));
}
?>
