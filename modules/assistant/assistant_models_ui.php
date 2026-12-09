<?php
/*
 * The "Local AI" section of the AI Assist admin page: installed and loaded models, role selects, the catalog with
 * Install / Update / Remove / Test, and the progress of a running install. Administrators only (admin.php checks
 * the login and the page token before it calls anything here).
 */

require_once(__DIR__ . '/assistant_models.php');

function assistant_models_note($ok, $text)
{
	return '<p class="' . ($ok ? 'success' : 'failure') . '">' . assistant_h($text) . '</p>';
}

// The model name from the form: the chosen catalog name, or the typed one when "custom" was chosen.
function assistant_models_post_name($post)
{
	$chosen = isset($post['model']) ? trim((string)$post['model']) : '';
	return $chosen === '__custom' ? trim(isset($post['custom_model']) ? (string)$post['custom_model'] : '') : $chosen;
}

// Install or update: checks, then starts the background worker. Returns the message to show.
function assistant_models_start($action, $post, $cfg, $catalog)
{
	$base = assistant_triage_base_url($cfg);
	$custom = isset($post['model']) && $post['model'] === '__custom';
	$name = assistant_models_post_name($post);
	$dave = assistant_models_dave();
	if ($action === 'update' && isset($dave[$name])) {
		$name = $dave[$name]['from']; // dave:* is built from a base model; the base is what gets pulled
	}
	if ($base === '') {
		return assistant_models_note(false, 'The local model address in the settings is not valid.');
	}
	if (!assistant_models_name_ok($name, $catalog, $custom || $action === 'update')) {
		return assistant_models_note(false, 'That model name is not allowed. Pick one from the list, or choose custom and type a plain tag such as name:tag.');
	}
	if ($action === 'install' && assistant_models_needs_ack($name, $catalog) && empty($post['ack_license'])) {
		return assistant_models_note(false, $name . ' has a licence that is not plain commercial use (or is not in the catalog). Read the licence and tick the box to confirm.');
	}
	if (assistant_models_job_running(assistant_models_job_read())) {
		return assistant_models_note(false, 'Another install or update is still running. Wait for it to finish.');
	}
	assistant_models_job_write(array('action' => $action, 'name' => $name, 'finished' => false, 'status' => 'starting', 'percent' => 0));
	if (!assistant_models_spawn($action, $name)) {
		assistant_models_job_write(array('action' => $action, 'name' => $name, 'finished' => true, 'ok' => false, 'percent' => 0, 'status' => 'failed', 'error' => 'PHP cannot start a background process here.'));
		return assistant_models_note(false, 'PHP cannot start a background process here. Install the model on the host with: ollama pull ' . $name);
	}
	return assistant_models_note(true, ucfirst($action) . ' of ' . $name . ' started. It can take several minutes.');
}

// Runs a Local AI form action. Returns the HTML message, or '' when the action is not one of ours.
function assistant_models_handle($db, $action, $post, $user_id)
{
	if (strpos($action, 'model_') !== 0) {
		return '';
	}
	$cfg = assistant_config($db->getSettings());
	list($catalog) = assistant_models_catalog();
	$base = assistant_triage_base_url($cfg);
	$name = assistant_models_post_name($post);
	if ($action === 'model_install') {
		assistant_audit($db, $user_id, 'Local AI install', 'settings', $name);
		return assistant_models_start('install', $post, $cfg, $catalog);
	}
	$state = assistant_models_state($base, 'assistant_models_http');
	if (!$state['reachable']) {
		return assistant_models_note(false, 'The local model server is not reachable, so nothing was changed.');
	}
	$installed = assistant_models_installed_names($state);
	if ($action === 'model_save_roles') {
		list($settings, $error) = assistant_models_roles_from_post($post, $installed);
		if ($error !== '') {
			return assistant_models_note(false, $error);
		}
		$embed_changed = $settings['assistant_embed_model'] !== $cfg['assistant_embed_model'];
		$db->setSettings($settings);
		assistant_audit($db, $user_id, 'Local AI roles saved', 'settings', json_encode($settings));
		return assistant_models_note(true, 'Roles saved.') . ($embed_changed ? assistant_models_rebuild_offer($post) : '');
	}
	if (!in_array($name, $installed, true)) {
		return assistant_models_note(false, $name . ' is not installed.');
	}
	if ($action === 'model_update') {
		assistant_audit($db, $user_id, 'Local AI update', 'settings', $name);
		return assistant_models_start('update', $post, $cfg, $catalog);
	}
	if ($action === 'model_remove') {
		$why = assistant_models_remove_refusal($name, $cfg, assistant_models_dave());
		if ($why !== '') {
			return assistant_models_note(false, $why);
		}
		list($ok, $text) = assistant_models_delete($base, $name, 'assistant_models_http');
		assistant_audit($db, $user_id, 'Local AI remove', 'settings', $name . ($ok ? '' : ' failed'));
		return assistant_models_note($ok, $text);
	}
	if ($action === 'model_test') {
		$role = array_search($name, assistant_models_roles($cfg), true);
		$is_embed = $role === 'embed' || (isset($catalog[$name]) && $catalog[$name]['role'] === 'embed');
		list($ok, $text) = assistant_models_test($base, $name, $is_embed ? 'embed' : 'chat', 'assistant_models_http');
		return assistant_models_note($ok, $text);
	}
	return '';
}

// After the embed model changed the old vectors no longer match, so offer the forced rebuild.
function assistant_models_rebuild_offer($post)
{
	$csrf = isset($post['assistant_csrf']) ? (string)$post['assistant_csrf'] : '';
	return '<form method="post" action="?m=assistant&amp;p=assistant_admin"><input type="hidden" name="assistant_csrf" value="' . assistant_h($csrf) . '">'
		. '<p>The search model changed. The knowledge index must be rebuilt for the new model. '
		. '<button type="submit" name="assistant_action" value="rebuild_kb">Rebuild knowledge index</button></p></form>';
}

function assistant_models_licence_text($entry)
{
	$use = $entry['commercial_use'] === true ? 'commercial use: yes' : ($entry['commercial_use'] === false ? 'NOT for commercial use' : 'commercial use: check the licence');
	return $entry['license'] . ' (' . $use . ')';
}

function assistant_models_role_selects($cfg, $installed, $csrf)
{
	$labels = array('router' => 'Router / fast model', 'answer' => 'Answer model (optional)', 'embed' => 'Search (embedding) model');
	echo '<h4>Which model does which job</h4><form method="post" action="?m=assistant&amp;p=assistant_admin"><input type="hidden" name="assistant_csrf" value="' . assistant_h($csrf) . '"><table class="center">';
	foreach (assistant_models_roles($cfg) as $role => $current) {
		echo '<tr><td><label for="role_' . $role . '">' . assistant_h($labels[$role]) . '</label></td><td><select id="role_' . $role . '" name="role_' . $role . '">';
		if ($role === 'answer') {
			echo '<option value="">(none: the router model answers)</option>';
		}
		$names = in_array($current, $installed, true) || $current === '' ? $installed : array_merge(array($current), $installed);
		foreach ($names as $name) {
			echo '<option value="' . assistant_h($name) . '"' . ($name === $current ? ' selected' : '') . '>' . assistant_h($name) . (in_array($name, $installed, true) ? '' : ' (not installed)') . '</option>';
		}
		echo '</select></td></tr>';
	}
	echo '</table><button type="submit" name="assistant_action" value="model_save_roles">Save roles</button></form>';
}

function assistant_models_installed_table($state, $cfg, $csrf)
{
	$assigned = array_flip(array_filter(assistant_models_roles($cfg)));
	echo '<h4>Installed models</h4><table class="center"><tr><th>Name</th><th>Size</th><th>Modified</th><th>Digest</th><th>Loaded</th><th>Role</th><th></th></tr>';
	foreach ($state['installed'] as $m) {
		$role = array_search($m['name'], assistant_models_roles($cfg), true);
		echo '<tr><td>' . assistant_h($m['name']) . '</td><td>' . (int)$m['size_mb'] . ' MB</td><td>' . assistant_h($m['modified']) . '</td><td>' . assistant_h($m['digest']) . '</td>'
			. '<td>' . (in_array($m['name'], $state['loaded'], true) ? 'yes' : 'no') . '</td><td>' . assistant_h($role === false ? '' : $role) . '</td><td>';
		foreach (array('model_test' => 'Test', 'model_update' => 'Update', 'model_remove' => 'Remove') as $action => $text) {
			if ($action === 'model_remove' && isset($assigned[$m['name']])) {
				continue; // in use: remove is refused, so no button
			}
			echo '<form method="post" action="?m=assistant&amp;p=assistant_admin" style="display:inline"><input type="hidden" name="assistant_csrf" value="' . assistant_h($csrf) . '">'
				. '<input type="hidden" name="model" value="' . assistant_h($m['name']) . '"><button type="submit" name="assistant_action" value="' . $action . '"'
				. ($action === 'model_remove' ? ' onclick="return confirm(\'Remove this model?\')"' : '') . '>' . $text . '</button></form> ';
		}
		echo '</td></tr>';
	}
	if (!$state['installed']) {
		echo '<tr><td colspan="7">No models installed.</td></tr>';
	}
	echo '</table>';
}

function assistant_models_install_form($catalog, $installed, $csrf)
{
	echo '<h4>Install a model</h4><form method="post" action="?m=assistant&amp;p=assistant_admin"><input type="hidden" name="assistant_csrf" value="' . assistant_h($csrf) . '">';
	echo '<table class="center"><tr><th></th><th>Model</th><th>Role</th><th>Download / RAM</th><th>Licence</th><th>Notes</th></tr>';
	foreach ($catalog as $name => $entry) {
		echo '<tr><td><input type="radio" name="model" value="' . assistant_h($name) . '"' . ($entry['recommended'] && !in_array($name, $installed, true) ? ' checked' : '') . '></td>'
			. '<td>' . assistant_h($name) . ($entry['recommended'] ? ' <b>(recommended)</b>' : '') . (in_array($name, $installed, true) ? ' <i>installed</i>' : '') . '</td>'
			. '<td>' . assistant_h($entry['role']) . '</td><td>' . (int)$entry['size_mb'] . ' MB / ' . (int)$entry['ram_mb'] . ' MB</td>'
			. '<td>' . assistant_h(assistant_models_licence_text($entry)) . '</td><td style="font-size:90%">' . assistant_h($entry['notes']) . '</td></tr>';
	}
	echo '<tr><td><input type="radio" name="model" value="__custom"></td><td colspan="5">Custom: <input type="text" name="custom_model" size="30" maxlength="80" placeholder="name:tag"> (licence unknown, you check it)</td></tr></table>';
	echo '<p><label><input type="checkbox" name="ack_license" value="1"> I have read the licence and I may use this model here (needed for models that are not plain commercial use, and for custom ones).</label></p>';
	echo '<button type="submit" name="assistant_action" value="model_install">Install</button></form>';
}

// Progress line plus the script that polls models_job.php. Shown while a job runs, and once for a finished one.
function assistant_models_progress($csrf)
{
	$job = assistant_models_job_read();
	if ($job === null || (!empty($job['finished']) && $job['updated'] < time() - 3600)) {
		return;
	}
	$running = assistant_models_job_running($job);
	echo '<h4>Install progress</h4><p id="gse-model-job">' . assistant_h(ucfirst((string)$job['action']) . ' ' . (isset($job['name']) ? $job['name'] : '') . ': ')
		. '<span id="gse-model-job-text">' . ($running ? (int)(isset($job['percent']) ? $job['percent'] : 0) . '% ' . assistant_h(isset($job['status']) ? $job['status'] : '')
			: (!empty($job['ok']) ? 'done' : 'failed: ' . assistant_h(isset($job['error']) ? $job['error'] : ''))) . '</span></p>';
	if (!empty($job['notes'])) {
		echo '<p style="font-size:90%">' . assistant_h(implode('; ', $job['notes'])) . '</p>';
	}
	if ($running) {
		echo '<script>(function(){var t=document.getElementById("gse-model-job-text");function poll(){var f=new FormData();f.append("csrf",' . json_encode($csrf) . ');'
			. 'fetch("modules/assistant/models_job.php",{method:"POST",body:f,credentials:"same-origin"}).then(function(r){return r.json();}).then(function(j){'
			. 'if(j.none){t.textContent="finished or not found";return;}'
			. 'if(j.finished){location.href=location.pathname+location.search;return;}'
			. 't.textContent=(j.percent||0)+"% "+(j.status||"");setTimeout(poll,2000);}).catch(function(){setTimeout(poll,5000);});}setTimeout(poll,2000);})();</script>';
	}
}

function assistant_admin_local_ai($cfg, $csrf)
{
	list($catalog, $problems) = assistant_models_catalog();
	$base = assistant_triage_base_url($cfg);
	$state = assistant_models_state($base, 'assistant_models_http');
	echo '<h3>Local AI</h3>';
	foreach ($problems as $problem) {
		echo '<p class="failure">Catalog problem: ' . assistant_h($problem) . '</p>';
	}
	echo '<p>Ollama ' . assistant_h($cfg['assistant_local_url']) . ': <b class="' . ($state['reachable'] ? 'success' : 'failure') . '">'
		. ($state['reachable'] ? 'reachable, version ' . assistant_h($state['version']) : 'not reachable') . '</b>.</p>';
	$host = assistant_models_host($base);
	if ($host !== null) {
		echo '<p>This host: ' . ($host['ram_free_mb'] === null ? 'RAM unknown' : (int)$host['ram_free_mb'] . ' MB RAM available') . ', '
			. ($host['disk_free_mb'] === null ? 'disk unknown' : round($host['disk_free_mb'] / 1024, 1) . ' GB disk free') . '.</p>';
	}
	if (!$state['reachable']) {
		echo '<p>To install or upgrade the engine itself (needs root), run on the AI host: <code>sudo bash tools/install_local_ai.sh</code> (add <code>--upgrade</code> to update Ollama).</p>';
		return;
	}
	assistant_models_progress($csrf);
	assistant_models_installed_table($state, $cfg, $csrf);
	assistant_models_role_selects($cfg, assistant_models_installed_names($state), $csrf);
	assistant_models_install_form($catalog, assistant_models_installed_names($state), $csrf);
	echo '<p style="font-size:90%;opacity:.8">Update the engine (needs root): <code>sudo bash tools/install_local_ai.sh --upgrade</code>. Update re-pulls a model and rebuilds the dave:* models from the packaged Modelfiles. '
		. 'Times on our 4-vCPU panel VM: grounded answers 5-7 s with the 1.5B and 1.7B models (measured, not a promise).</p>';
}
?>
