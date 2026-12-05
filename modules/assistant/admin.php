<?php
/*
 * The Admin assistant page. One place for everything about the assistant:
 *  - use it (it reads the panel, agents, logs and any game server, and prepares fixes),
 *  - every setting: on/off, model, spend budget, per-customer and per-server caps, which tools it has,
 *  - what it has used this month, the patches it saved for you, and its recent activity.
 * Administrators only. The settings form and the buttons here use the page's CSRF token.
 */

function assistant_h($text)
{
	return htmlspecialchars((string)$text, ENT_QUOTES, 'UTF-8');
}

// A database time shown in US Central.
function assistant_central($stamp)
{
	try {
		$when = new DateTime((string)$stamp);
		$when->setTimezone(new DateTimeZone('America/Chicago'));
		return $when->format('Y-m-d g:i a') . ' CT';
	} catch (Exception $e) {
		return (string)$stamp;
	}
}

function assistant_admin_settings_form($cfg, $csrf)
{
	echo '<h3>Settings</h3>';
	echo '<form method="post" action="?m=assistant&amp;p=assistant_admin">';
	echo '<input type="hidden" name="assistant_csrf" value="' . assistant_h($csrf) . '">';
	echo '<table class="center" style="max-width:900px">';
	foreach (assistant_setting_defs() as $key => $def) {
		if (!empty($def['legacy'])) {
			continue; // replaced by the Brain / Effort mapping; still read, no longer edited
		}
		list($type, $default, $label, $help) = $def;
		$value = $cfg[$key];
		echo '<tr><td style="vertical-align:top;padding:4px 10px 4px 0"><label for="' . assistant_h($key) . '"><b>' . assistant_h($label) . '</b></label></td><td style="padding:4px 0">';
		if ($type === 'bool') {
			echo '<input type="checkbox" id="' . assistant_h($key) . '" name="' . assistant_h($key) . '" value="1"' . ($value === '1' ? ' checked' : '') . '>';
		} elseif ($type === 'select') {
			echo '<select id="' . assistant_h($key) . '" name="' . assistant_h($key) . '">';
			foreach ($def['options'] as $option => $text) {
				echo '<option value="' . assistant_h($option) . '"' . ($option === $value ? ' selected' : '') . '>' . assistant_h($text) . '</option>';
			}
			echo '</select>';
		} elseif ($type === 'text') {
			echo '<input type="text" id="' . assistant_h($key) . '" name="' . assistant_h($key) . '" value="' . assistant_h($value) . '" size="50" maxlength="1000">';
		} else {
			echo '<input type="text" id="' . assistant_h($key) . '" name="' . assistant_h($key) . '" value="' . assistant_h($value) . '" size="' . ($type === 'path' ? 40 : ($type === 'name' ? 24 : 12)) . '"' . ($type === 'name' ? ' maxlength="24"' : '') . '>';
		}
		echo '<div style="font-size:90%;opacity:.8">' . assistant_h($help) . '</div></td></tr>';
	}
	echo '</table><p><button type="submit" name="assistant_action" value="save_settings">Save settings</button></p></form>';
}

// Is the local model server answering, and how many questions of the last 7 days needed no paid model.
function assistant_admin_local($db, $cfg)
{
	require_once(__DIR__ . '/assistant_triage.php');
	list($local, $all) = assistant_local_share($db, 7);
	echo '<h3>Local triage</h3>';
	if ($cfg['assistant_local_enabled'] !== '1') {
		echo '<p>Switched off: every question goes to the cloud model.</p>';
	} else {
		$up = assistant_triage_reachable($cfg);
		echo '<p>Local model server ' . assistant_h($cfg['assistant_local_url']) . ': <b class="' . ($up ? 'success' : 'failure') . '">' . ($up ? 'reachable: yes' : 'reachable: no') . '</b>'
			. ($up ? '' : ' (questions go to the cloud model until it is back)') . '.</p>';
	}
	$modes = array('on' => 'on: answers locally when it can, escalates with an evidence package', 'shadow' => 'shadow: works out the local answer and logs it, the cloud model still answers', 'off' => 'off: the old flow');
	require_once(__DIR__ . '/assistant_local.php');
	echo '<p>Local investigator: <b>' . assistant_h($modes[assistant_local_mode($cfg)]) . '</b> (setting above; knowledge answers need a documentation match of at least ' . assistant_h($cfg['assistant_kb_answer_score']) . ').</p>';
	echo '<p>Last 7 days: ' . (int)$local . ' of ' . (int)$all . ' questions answered without a paid model'
		. ($all > 0 ? ' (' . round($local / $all * 100) . '%)' : '') . '.</p>';
}

// Local AI status for the knowledge search, and the button that rebuilds the index.
function assistant_admin_kb($db, $cfg, $csrf)
{
	require_once(__DIR__ . '/assistant_retrieval.php');
	assistant_kb_db($db);
	$status = assistant_kb_status($cfg, $db);
	echo '<h3>Local AI and knowledge search</h3>';
	echo '<p>Local AI ' . assistant_h($cfg['assistant_local_url']) . ': <b class="' . ($status['reachable'] ? 'success' : 'failure') . '">'
		. ($status['reachable'] ? 'reachable' : 'not reachable') . '</b>. Installed models: '
		. assistant_h($status['models'] ? implode(', ', $status['models']) : 'none known') . '.</p>';
	echo '<p>Knowledge index: ' . (int)$status['chunks'] . ' chunks, last index run ' . assistant_h($status['last_index'] === '' ? 'never' : $status['last_index']) . '.</p>';
	echo '<form method="post" action="?m=assistant&amp;p=assistant_admin"><input type="hidden" name="assistant_csrf" value="' . assistant_h($csrf) . '">'
		. '<button type="submit" name="assistant_action" value="rebuild_kb">Rebuild knowledge index</button></form>';
	echo '<p style="font-size:90%;opacity:.8">To install the local AI, run <code>sudo bash tools/install_local_ai.sh</code> on the panel host (add <code>--with-3b</code> for the bigger triage model).</p>';
}

function assistant_admin_usage($db, $cfg)
{
	list($in, $out, $requests) = assistant_month_totals($db);
	$cost = assistant_cost_usd($in, $out, $cfg);
	$budget = (float)$cfg['assistant_monthly_budget_usd'];
	$percent = $budget > 0 ? min(100, round($cost / $budget * 100)) : 100;
	echo '<h3>This month (' . assistant_h(date('Y-m')) . ')</h3>';
	echo '<p>' . (int)$requests . ' questions, ' . number_format($in) . ' tokens in, ' . number_format($out) . ' tokens out. '
		. 'Estimated cost <b>$' . number_format($cost, 3) . '</b> of the $' . number_format($budget, 2) . ' budget (' . (int)$percent . '%). '
		. 'The estimate uses the prices in the settings; Anthropic\'s own usage page is the real bill. Set a spend limit there too.</p>';

	$users = $db->resultQuery('SELECT u.users_login AS name, a.input_tokens AS i, a.output_tokens AS o, a.requests AS r FROM ' . assistant_table('usage')
		. ' a LEFT JOIN ' . assistant_tn('users') . " u ON u.user_id = a.user_id WHERE a.month = '" . date('Y-m') . "' ORDER BY a.input_tokens + a.output_tokens DESC LIMIT 20");
	$users = is_array($users) ? $users : array();
	echo '<table class="center"><tr><th>Customer</th><th>Questions</th><th>Tokens</th><th>Cap</th></tr>';
	foreach ($users as $row) {
		echo '<tr><td>' . assistant_h($row['name']) . '</td><td>' . (int)$row['r'] . '</td><td>' . number_format($row['i'] + $row['o']) . '</td><td>' . number_format($cfg['assistant_user_monthly_tokens']) . '</td></tr>';
	}
	if (!$users) {
		echo '<tr><td colspan="4">Nothing used yet.</td></tr>';
	}
	echo '</table>';

	$servers = $db->resultQuery('SELECT a.home_id AS id, h.home_name AS name, a.input_tokens + a.output_tokens AS t, a.requests AS r FROM ' . assistant_table('server_usage')
		. ' a LEFT JOIN ' . assistant_tn('server_homes') . " h ON h.home_id = a.home_id WHERE a.month = '" . date('Y-m') . "' ORDER BY t DESC LIMIT 20");
	$servers = is_array($servers) ? $servers : array();
	echo '<table class="center" style="margin-top:8px"><tr><th>Server</th><th>Id</th><th>Questions</th><th>Tokens</th><th>Cap</th></tr>';
	foreach ($servers as $row) {
		$cap = assistant_server_cap($cfg, $row['id']);
		echo '<tr><td>' . assistant_h($row['name']) . '</td><td>' . (int)$row['id'] . '</td><td>' . (int)$row['r'] . '</td><td>' . number_format($row['t']) . '</td><td>' . number_format($cap) . '</td></tr>';
	}
	if (!$servers) {
		echo '<tr><td colspan="5">Nothing used yet.</td></tr>';
	}
	echo '</table>';
}

function assistant_admin_key_form($db, $cfg, $csrf)
{
	$settings = $db->getSettings();
	$file_key = assistant_read_key($cfg['assistant_key_file']);
	$saved = isset($settings['assistant_api_key']) ? trim((string)$settings['assistant_api_key']) : '';
	echo '<h3>API key</h3>';
	if ($file_key !== '') {
		echo '<p>Using the key in ' . assistant_h($cfg['assistant_key_file']) . ' (' . assistant_h(assistant_key_hint($file_key)) . '). A key saved here is ignored while the file has one.</p>';
	} elseif ($saved !== '') {
		echo '<p>Using the key saved here (' . assistant_h(assistant_key_hint($saved)) . ').</p>';
	} else {
		echo '<p>No key yet.</p>';
	}
	echo '<form method="post" action="?m=assistant&amp;p=assistant_admin" autocomplete="off">';
	echo '<input type="hidden" name="assistant_csrf" value="' . assistant_h($csrf) . '">';
	echo '<input type="password" name="assistant_new_key" size="50" maxlength="400" placeholder="sk-ant-..." autocomplete="new-password"> ';
	echo '<button type="submit" name="assistant_action" value="save_key">Save key</button>';
	if ($saved !== '') {
		echo ' <button type="submit" name="assistant_action" value="clear_key" onclick="return confirm(\'Remove the saved key?\')">Remove saved key</button>';
	}
	echo '</form><p style="font-size:90%;opacity:.8">The key is never shown again after saving. It is stored in the panel database, so a key file is safer if you can use one.</p>';
}

function assistant_admin_knowledge($db, $csrf)
{
	require_once(dirname(__DIR__, 2) . '/includes/game_knowledge.php');
	$source = gk_source_url($db->getSetting('game_knowledge_source'));
	$last = gk_last_sync();
	echo '<h3>Game knowledge</h3>';
	echo '<p>' . count(gk_index()) . ' games documented. ';
	if ($last) {
		echo 'Last update ' . assistant_h($last['time']) . ': ' . assistant_h($last['message']) . ($last['ok'] ? '' : ' (with problems)') . '.';
		foreach ($last['errors'] as $error) {
			echo '<br>' . assistant_h($error);
		}
	} else {
		echo 'Never updated here; the copy shipped with this panel is in use.';
	}
	echo '</p><form method="post" action="?m=assistant&amp;p=assistant_admin">';
	echo '<input type="hidden" name="assistant_csrf" value="' . assistant_h($csrf) . '">';
	echo '<input type="text" name="game_knowledge_source" value="' . assistant_h($source) . '" size="60" maxlength="300"> ';
	echo '<button type="submit" name="assistant_action" value="sync_knowledge">Update game knowledge</button></form>';
}

function assistant_admin_patches($db, $csrf)
{
	echo '<h3>Patches the assistant saved</h3>';
	echo '<p>These are never applied by the assistant. Download one, review it, and apply it in the panel repository with <code>git apply</code> on the <code>working</code> branch. Then mark it applied here.</p>';
	$rows = $db->resultQuery('SELECT id, target, note, status, created FROM ' . assistant_table('proposals') . " WHERE kind = 'patch' ORDER BY id DESC LIMIT 30");
	if (!$rows) {
		echo '<p>None yet.</p>';
		return;
	}
	echo '<p><a href="modules/assistant/patch.php?all=1">Download all waiting patches</a></p>';
	echo '<table class="center"><tr><th>#</th><th>File</th><th>What it does</th><th>When</th><th>Status</th><th></th></tr>';
	foreach (is_array($rows) ? $rows : array() as $row) {
		echo '<tr><td>' . (int)$row['id'] . '</td><td>' . assistant_h($row['target']) . '</td><td>' . assistant_h($row['note']) . '</td><td>' . assistant_h(assistant_central($row['created'])) . '</td><td>' . assistant_h($row['status']) . '</td><td>';
		echo '<a href="modules/assistant/patch.php?id=' . (int)$row['id'] . '">Download</a>';
		if ($row['status'] === 'pending') {
			foreach (array('applied' => 'Mark applied', 'discarded' => 'Discard') as $status => $text) {
				echo ' <form method="post" action="?m=assistant&amp;p=assistant_admin" style="display:inline"><input type="hidden" name="assistant_csrf" value="' . assistant_h($csrf) . '">'
					. '<input type="hidden" name="patch_id" value="' . (int)$row['id'] . '"><input type="hidden" name="patch_status" value="' . $status . '">'
					. '<button type="submit" name="assistant_action" value="patch_status">' . $text . '</button></form>';
			}
		}
		echo '</td></tr>';
	}
	echo '</table>';
}

function assistant_admin_activity($db)
{
	echo '<h3>Recent activity</h3>';
	$rows = $db->resultQuery('SELECT l.created AS created, l.question AS question, l.tools AS tools, l.input_tokens + l.output_tokens AS t, l.model AS model, l.effort AS effort, l.tier AS tier, l.effort_level AS effort_level, l.provider AS provider, l.provider_note AS provider_note, u.users_login AS name FROM ' . assistant_table('log')
		. ' l LEFT JOIN ' . assistant_tn('users') . ' u ON u.user_id = l.user_id ORDER BY l.id DESC LIMIT 25');
	echo '<table class="center"><tr><th>When</th><th>Who</th><th>Question or button</th><th>Tools</th><th>Model</th><th>Tokens</th></tr>';
	foreach (is_array($rows) ? $rows : array() as $row) {
		// Button presses are stored with a 1970 time; they show as "button".
		$when = strpos((string)$row['created'], '1970-') === 0 ? 'button' : assistant_central($row['created']);
		echo '<tr><td>' . assistant_h($when) . '</td><td>' . assistant_h($row['name']) . '</td><td>' . assistant_h(mb_substr((string)$row['question'], 0, 120)) . '</td><td>' . assistant_h($row['tools']) . '</td><td>' . assistant_h(trim($row['tier'] . '/' . $row['effort_level'] . ' ' . $row['provider'] . ' ' . $row['model'] . ' ' . $row['effort'])) . ($row['provider_note'] !== '' ? ' <small>(' . assistant_h($row['provider_note']) . ')</small>' : '') . '</td><td>' . (int)$row['t'] . '</td></tr>';
	}
	if (!$rows) {
		echo '<tr><td colspan="6">Nothing yet.</td></tr>';
	}
	echo '</table>';
}

function exec_module()
{
	global $db;
	require_once(__DIR__ . '/assistant_tools.php');
	require_once(__DIR__ . '/assistant_boot.php');
	require_once(__DIR__ . '/assistant_ui.php');
	require_once(__DIR__ . '/assistant_usage.php');
	require_once(__DIR__ . '/assistant_settings.php');
	require_once(__DIR__ . '/assistant_manage.php');
	require_once(__DIR__ . '/assistant_models_ui.php');

	if (!$db->isAdmin((int)$_SESSION['user_id'])) {
		echo '<p>Administrators only.</p>';
		return 0;
	}
	if (empty($_SESSION['assistant_csrf'])) {
		$_SESSION['assistant_csrf'] = bin2hex(random_bytes(16));
	}
	$csrf = $_SESSION['assistant_csrf'];
	assistant_ensure_tables($db);

	// Forms on this page.
	if (isset($_POST['assistant_action'])) {
		$sent = isset($_POST['assistant_csrf']) ? (string)$_POST['assistant_csrf'] : '';
		if (!hash_equals($csrf, $sent)) {
			echo '<p class="failure">The page expired. Reload it and try again.</p>';
		} elseif ($_POST['assistant_action'] === 'save_settings') {
			assistant_save_settings($db, $_POST);
			assistant_audit($db, (int)$_SESSION['user_id'], 'Settings saved', 'settings', 'saved by an administrator');
			echo '<p class="success">Settings saved.</p>';
		} elseif ($_POST['assistant_action'] === 'save_key') {
			$new_key = isset($_POST['assistant_new_key']) ? trim((string)$_POST['assistant_new_key']) : '';
			if (!assistant_key_valid($new_key)) {
				echo '<p class="failure">That does not look like an Anthropic API key (it starts with sk-ant-). Nothing was saved.</p>';
			} else {
				$db->setSettings(array('assistant_api_key' => $new_key));
				assistant_audit($db, (int)$_SESSION['user_id'], 'API key saved', 'settings', 'key replaced by an administrator');
				echo '<p class="success">API key saved.</p>';
			}
		} elseif ($_POST['assistant_action'] === 'clear_key') {
			$db->setSettings(array('assistant_api_key' => ''));
			assistant_audit($db, (int)$_SESSION['user_id'], 'API key removed', 'settings', 'key removed by an administrator');
			echo '<p class="success">Saved API key removed.</p>';
		} elseif ($_POST['assistant_action'] === 'sync_knowledge') {
			require_once(dirname(__DIR__, 2) . '/includes/game_knowledge.php');
			$source = isset($_POST['game_knowledge_source']) ? gk_source_url($_POST['game_knowledge_source']) : '';
			$db->setSettings(array('game_knowledge_source' => $source));
			$sync = gk_sync($source);
			assistant_audit($db, (int)$_SESSION['user_id'], 'Game knowledge update', 'settings', $sync['message']);
			echo '<p class="' . ($sync['ok'] ? 'success' : 'failure') . '">Game knowledge: ' . assistant_h($sync['message']) . '.</p>';
		} elseif ($_POST['assistant_action'] === 'rebuild_kb') {
			require_once(__DIR__ . '/assistant_retrieval.php');
			assistant_kb_db($db);
			@set_time_limit(600); // embedding every chunk can take minutes on a CPU
			$kb = assistant_kb_index(assistant_config($db->getSettings()), null, true);
			assistant_audit($db, (int)$_SESSION['user_id'], 'Knowledge index rebuilt', 'settings', $kb['ok'] ? $kb['added'] . ' chunks embedded' : $kb['error']);
			echo '<p class="' . ($kb['ok'] ? 'success' : 'failure') . '">' . assistant_h($kb['ok'] ? 'Knowledge index rebuilt: ' . $kb['added'] . ' chunks embedded, ' . $kb['removed'] . ' removed.' : 'Knowledge index failed: ' . $kb['error']) . '</p>';
		} elseif (strpos((string)$_POST['assistant_action'], 'model_') === 0) {
			echo assistant_models_handle($db, (string)$_POST['assistant_action'], $_POST, (int)$_SESSION['user_id']);
		} elseif ($_POST['assistant_action'] === 'patch_status' && isset($_POST['patch_id'], $_POST['patch_status']) && in_array($_POST['patch_status'], array('applied', 'discarded'), true)) {
			$db->query('UPDATE ' . assistant_table('proposals') . " SET status = '" . $db->real_escape_string($_POST['patch_status']) . "', decided = NOW() WHERE kind = 'patch' AND status = 'pending' AND id = " . (int)$_POST['patch_id']);
			echo '<p class="success">Patch #' . (int)$_POST['patch_id'] . ' marked ' . assistant_h($_POST['patch_status']) . '.</p>';
		}
	}

	$cfg = assistant_config($db->getSettings());
	$ai_label = assistant_ask_label($cfg);
	if ($cfg['assistant_enabled'] === '1') {
		$key_ok = assistant_resolve_key($cfg, $db->getSettings()) !== '';
		if (!$key_ok) {
			echo '<p class="failure">The API key file ' . assistant_h($cfg['assistant_key_file']) . ' is missing or has no key, and no key is saved below. The assistant cannot answer until one is.</p>';
		}
		assistant_render_chat(
			'admin',
			$ai_label,
			'',
			'Ask a question',
			assistant_display_name($cfg)
		);
	} else {
		echo '<h2>' . assistant_h($ai_label) . '</h2>';
		echo '<p>It is switched off. Tick "AI Assist switched on" below and save.</p>';
	}
	assistant_admin_usage($db, $cfg);
	assistant_admin_local($db, $cfg);
	assistant_admin_kb($db, $cfg, $csrf);
	assistant_admin_local_ai($cfg, $csrf);
	assistant_admin_key_form($db, $cfg, $csrf);
	assistant_admin_knowledge($db, $csrf);
	assistant_admin_patches($db, $csrf);
	assistant_admin_settings_form($cfg, $csrf);
	assistant_admin_activity($db);
	return 1;
}
?>
