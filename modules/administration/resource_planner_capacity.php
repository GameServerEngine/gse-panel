<?php
/*
 * Resource Planner, capacity part: how many servers of a game fit on a machine, and what each would cost.
 * Basic form on top, the comparisons (one game on every agent, every game on one agent, mixed games) under Advanced.
 * All numbers come from includes/capacity_calc.php (the same rules as the website). "Current additional capacity"
 * calls the existing placement engine (see capacity_current_additional); this page never decides placement itself.
 * Read-only: nothing is saved, so the forms use GET.
 */
require_once 'includes/capacity_calc.php';
require_once 'includes/agent_inventory.php';
require_once 'modules/billing/includes/placement_estimate.php';
require_once 'modules/billing/includes/storefront_locations.php';
require_once 'modules/billing/includes/catalog_os.php';
require_once 'modules/billing/includes/cost_store.php';

const PLANNER_CAP_STATE_TEXT = array(
    'verified' => 'Verified: measured or approved numbers on a benchmarked machine.',
    'estimated' => 'Estimated: generic or unverified inputs.',
    'partial' => 'Partial: some required data is missing, so the number is an upper limit.',
    'insufficient' => 'Insufficient information for a number.',
    'incompatible' => 'Incompatible hardware.',
);
const PLANNER_CAP_RESOURCE_NAME = array('ram' => 'RAM', 'cpu' => 'CPU', 'disk' => 'Disk space', 'disk_io' => 'Disk I/O', 'network' => 'Network', 'ports' => 'Ports');

/** The enabled agents: remote_server_id, remote_server_name, server_os. */
function planner_cap_agents($db)
{
	$rows = $db->resultQuery("SELECT remote_server_id, remote_server_name, server_os FROM `DB_PREFIXremote_servers` WHERE enabled = 1 ORDER BY remote_server_name");
	return is_array($rows) ? $rows : array();
}

/** The latest agent hardware inventory (parsed) or null when the agent never reported one. */
function planner_cap_inventory($mysqli, $agentId)
{
	try {
		$row = agent_inventory_latest($mysqli, DB_PREFIX, (int)$agentId);
	} catch (Throwable $e) {
		return null; // no inventory table yet
	}
	return $row === null ? null : $row['inventory'];
}

/** The saved private costs of an agent (Remote Agents page). */
function planner_cap_agent_costs($mysqli, $agentId)
{
	return cost_store_agent_costs($mysqli, DB_PREFIX, (int)$agentId);
}

/** HOOK for a stored per-agent benchmark (host_benchmark.sh report), or null while none is stored. */
function planner_cap_agent_benchmark($agentId)
{
	return null;
}

/** The machine array of one agent from everything the panel knows about it. */
function planner_cap_agent_machine($mysqli, $agent)
{
	$id = (int)$agent['remote_server_id'];
	$sample = placement_load_sample($mysqli, DB_PREFIX, $id);
	return capacity_machine_from_agent($agent, $sample, planner_cap_inventory($mysqli, $id), planner_cap_agent_benchmark($id));
}

function planner_cap_get($name, $default = '')
{
	return isset($_GET[$name]) ? trim((string)$_GET[$name]) : $default;
}

function planner_cap_get_number($name)
{
	$text = planner_cap_get($name);
	return ($text === '' || !is_numeric($text)) ? null : (float)$text;
}

/** The machine typed in the Custom machine fields. */
function planner_cap_custom_machine()
{
	$ramGb = planner_cap_get_number('c_ram');
	return array('os' => planner_cap_get('c_os', 'linux'), 'arch' => 'x86_64', 'ram_mb' => $ramGb === null ? null : $ramGb * 1024,
		'disk_gb' => planner_cap_get_number('c_disk'), 'cpu_threads' => planner_cap_get_number('c_threads'),
		'cpu_single_ratio' => planner_cap_get_number('c_speed'), 'cpu_contention' => planner_cap_get('c_shared') === '1' ? 0.15 : 0.0,
		'net_mbps' => planner_cap_get_number('c_net'), 'verified' => false);
}

/** The chosen machine: array(machine, agent id (0 = custom), name). */
function planner_cap_chosen_machine($mysqli, $agents)
{
	$id = (int)planner_cap_get('machine', '0');
	foreach ($agents as $agent) {
		if ((int)$agent['remote_server_id'] === $id) {
			return array(planner_cap_agent_machine($mysqli, $agent), $id, $agent['remote_server_name']);
		}
	}
	return array(planner_cap_custom_machine(), 0, 'Custom machine');
}

/** The game's requirement as a capacity profile (administrator and approved measured numbers included). */
function planner_cap_profile($mysqli, $cfg, $slots, &$demand)
{
	$key = (string)$cfg['game_key'];
	$demand = placement_load_demand($mysqli, DB_PREFIX, (int)$cfg['home_cfg_id'], $key, $slots);
	$family = placement_game_family($key);
	$mainThread = $family === null ? game_profiles_dataset()['general']['main_thread'] : placement_guess_families()[$family]['main_thread'];
	return capacity_profile_from_demand($demand, (float)$mainThread, catalog_game_os_list((string)($cfg['home_cfg_file'] ?? '')));
}

/** The shared allowances (headroom) the placement engine uses, so the planner and the orders agree. */
function planner_cap_settings($mysqli)
{
	$headroom = storefront_load_headroom($mysqli, DB_PREFIX);
	return capacity_settings(array('headroom_cpu_pct' => $headroom['cpu'], 'headroom_ram_pct' => $headroom['ram'], 'headroom_disk_pct' => $headroom['disk']));
}

/** How many more of this game fit on the agent now, from the existing placement engine. Null for a custom machine. */
function planner_cap_current($mysqli, $agentId, $cfg, $demand)
{
	if ($agentId <= 0) {
		return null;
	}
	$sample = placement_load_sample($mysqli, DB_PREFIX, $agentId);
	$limits = placement_load_limits($mysqli, DB_PREFIX, $agentId, (int)$cfg['home_cfg_id']);
	$committed = placement_load_commitments($mysqli, DB_PREFIX, $agentId);
	return capacity_current_additional($sample, $demand, array(), $limits, time(), $committed);
}

function planner_cap_find_game($games, $key)
{
	foreach ($games as $cfg) {
		if ($cfg['game_key'] === $key) {
			return $cfg;
		}
	}
	return $games[0] ?? null;
}

// ---------------------------------------------------------------- forms

function planner_cap_number_input($name, $label, $default, $hint = '')
{
	$value = isset($_GET[$name]) ? $_GET[$name] : $default;
	echo '<div class="planner-field"><label for="' . $name . '">' . planner_h($label) . '</label>'
		. '<input type="number" step="any" min="0" id="' . $name . '" name="' . $name . '" value="' . planner_h($value) . '">'
		. ($hint === '' ? '' : '<small>' . planner_h($hint) . '</small>') . '</div>';
}

function planner_cap_select($name, $label, $options, $selected)
{
	echo '<div class="planner-field"><label for="' . $name . '">' . planner_h($label) . '</label><select id="' . $name . '" name="' . $name . '">';
	foreach ($options as $value => $text) {
		echo '<option value="' . planner_h($value) . '"' . ((string)$value === (string)$selected ? ' selected' : '') . '>' . planner_h($text) . '</option>';
	}
	echo '</select></div>';
}

function planner_cap_game_options($games)
{
	$options = array();
	foreach ($games as $cfg) {
		$options[$cfg['game_key']] = $cfg['game_name'];
	}
	return $options;
}

function planner_cap_form_start($mode)
{
	echo '<form method="get" action="" class="planner-form"><input type="hidden" name="m" value="administration">'
		. '<input type="hidden" name="p" value="resource_planner"><input type="hidden" name="cap" value="' . planner_h($mode) . '">';
}

/** Machine choice: an agent (its hardware, benchmark and allowances are filled in) or typed custom hardware. */
function planner_cap_machine_fields($agents, $withCustom = true)
{
	$options = array('0' => 'Custom machine (type below)');
	foreach ($agents as $agent) {
		$options[$agent['remote_server_id']] = $agent['remote_server_name'] . ' (' . $agent['server_os'] . ')';
	}
	planner_cap_select('machine', 'Machine', $options, planner_cap_get('machine', '0'));
	if ($withCustom) {
		planner_cap_number_input('c_ram', 'Custom: RAM (GB)', '32');
		planner_cap_number_input('c_threads', 'Custom: CPU threads', '8');
		planner_cap_number_input('c_speed', 'Custom: speed of one thread', '1.4', '1.0 = Xeon E-2236 core. A benchmark of the machine is better.');
		planner_cap_number_input('c_disk', 'Custom: usable disk (GB)', '500');
		planner_cap_number_input('c_net', 'Custom: network port (Mbit/s)', '1000');
		planner_cap_select('c_os', 'Custom: operating system', array('linux' => 'Linux', 'windows' => 'Windows'), planner_cap_get('c_os', 'linux'));
		planner_cap_select('c_shared', 'Custom: hosting', array('1' => 'Virtual server (shared CPU)', '0' => 'Dedicated machine'), planner_cap_get('c_shared', '1'));
	}
}

function planner_cap_form_end($button)
{
	echo '<p><button type="submit">' . planner_h($button) . '</button></p></form>';
}

// ---------------------------------------------------------------- results

function planner_cap_money_text($value, $money)
{
	return $money['configured'] ? '$' . number_format($value, 2) : $money['message'];
}

/** The BASIC OUTPUT of spec section 11 for one machine and one game. */
function planner_cap_render_basic($name, $r, $current)
{
	$need = $r['per_instance'];
	$m = $r['money'];
	echo '<div class="success"><strong>' . planner_h($name) . ': ' . planner_h(PLANNER_CAP_STATE_TEXT[$r['state']]) . '</strong>';
	foreach (array_merge($r['reasons'], $r['notes']) as $text) {
		echo '<br>' . planner_h($text);
	}
	if ($r['instances'] !== null) {
		$rows = array(
			'Estimated game instance capacity' . ($current === null ? '' : ' (theoretical, machine dedicated to this game)') => $r['instances'] . ($r['state'] === 'partial' ? ' or fewer' : ''),
			'Limiting resource' => PLANNER_CAP_RESOURCE_NAME[$r['limiting']],
			'Per-instance requirements' => round($need['ram_mb']) . ' MB RAM, ' . round($need['cpu_ref_cores'], 2) . ' reference CPU cores, ' . round($need['disk_gb'], 1) . ' GB disk, ' . round($need['net_mbps'], 1) . ' Mbit/s',
			'Monthly cost per occupied instance' => planner_cap_money_text($m['cost_per_instance'], $m),
			'Suggested monthly selling price' => planner_cap_money_text($m['suggested_price'], $m),
			'Expected revenue per month' => planner_cap_money_text($m['revenue'], $m),
			'Estimated gross contribution' => planner_cap_money_text($m['contribution'], $m),
			'Infrastructure-only margin' => $m['configured'] ? $m['infrastructure_margin_pct'] . '%' : $m['message'],
			'Estimated margin including configured extra costs' => $m['configured'] ? $m['margin_pct'] . '%' : $m['message'],
			'Data confidence' => $r['state'],
		);
		if ($current !== null) {
			$rows['Current additional capacity (existing workloads and customer commitments kept)'] = $current['count'] . ($current['stopped_at_cap'] ? ' or more' : '')
				. ($current['reason'] !== '' ? ' (next one refused: ' . $current['reason'] . ')' : '');
		}
		echo '<table class="planner-table">';
		foreach ($rows as $label => $value) {
			echo '<tr><th scope="row">' . planner_h($label) . '</th><td>' . planner_h($value) . '</td></tr>';
		}
		echo '</table>';
	}
	echo '</div>';
}

/** One game on one machine: the theoretical result and, for an agent, the current additional capacity. */
function planner_cap_run($mysqli, $cfg, $machine, $agentId, $players, $slots, $money, $settings)
{
	$profile = planner_cap_profile($mysqli, $cfg, $slots, $demand);
	$result = capacity_theoretical(array('machine' => $machine, 'profile' => $profile, 'players' => $players, 'settings' => $settings, 'money' => $money));
	return array($result, planner_cap_current($mysqli, $agentId, $cfg, $demand));
}

/**
 * The money inputs: a form field wins, then the agent's own costs, then the effective financial settings
 * (game override, then global setting, then the built-in default). Private data: this page is for administrators.
 */
function planner_cap_money_input($mysqli, $agentId, $gameKey)
{
	$costs = $agentId > 0 ? planner_cap_agent_costs($mysqli, $agentId) : array();
	$settings = cost_model_effective_values(cost_store_layers($mysqli, DB_PREFIX, (string)$gameKey));
	$cost = planner_cap_get_number('cost');
	$occupancy = planner_cap_get_number('occupancy');
	$margin = planner_cap_get_number('margin');
	$money = $settings;
	$money['monthly_cost'] = $cost === null ? cost_model_agent_total($costs) : $cost;
	$money['occupancy_pct'] = $occupancy !== null ? $occupancy : (($costs['occupancy_pct'] ?? null) !== null ? $costs['occupancy_pct'] : $settings['occupancy_pct']);
	$money['margin_pct'] = $margin === null ? $settings['margin_pct'] : $margin;
	$money['price'] = planner_cap_get_number('price');
	return $money;
}

function planner_cap_basic($mysqli, $games, $agents)
{
	echo '<section class="planner-section" id="capacity"><h3>How many servers can this machine host?</h3>';
	planner_cap_form_start('basic');
	planner_cap_select('game', 'Game', planner_cap_game_options($games), planner_cap_get('game'));
	planner_cap_number_input('players', 'Expected connected players', '20');
	planner_cap_number_input('slots', 'Configured server size (slots)', '', 'Leave empty to use the expected players.');
	planner_cap_machine_fields($agents);
	planner_cap_number_input('cost', 'Monthly machine cost ($)', '', 'Empty: the total operating cost of the chosen agent (Remote Agents page).');
	planner_cap_number_input('occupancy', 'Commercial occupancy (%)', '', 'Empty: the agent override, else the Game Catalog setting (default 75).');
	planner_cap_number_input('margin', 'Target gross margin (%)', '', 'Empty: the Game Catalog setting (default 67).');
	planner_cap_number_input('price', 'Proposed monthly selling price ($)', '', 'Empty: the suggested price.');
	planner_cap_form_end('Calculate');
	if (planner_cap_get('cap') === 'basic') {
		$players = (int)planner_cap_get_number('players');
		$slots = planner_cap_get_number('slots') === null ? $players : (int)planner_cap_get_number('slots');
		list($machine, $agentId, $name) = planner_cap_chosen_machine($mysqli, $agents);
		$cfg = planner_cap_find_game($games, planner_cap_get('game'));
		$money = planner_cap_money_input($mysqli, $agentId, (string)($cfg['game_key'] ?? ''));
		list($result, $current) = planner_cap_run($mysqli, $cfg, $machine, $agentId, $players, $slots, $money, planner_cap_settings($mysqli));
		planner_cap_render_basic($name, $result, $current);
	}
	echo '</section>';
}

function planner_cap_table($headings, $rows)
{
	echo '<div class="table-responsive"><table class="center"><tr>';
	foreach ($headings as $heading) {
		echo '<th>' . planner_h($heading) . '</th>';
	}
	echo '</tr>';
	foreach ($rows as $row) {
		echo '<tr><td>' . implode('</td><td>', array_map('planner_h', $row)) . '</td></tr>';
	}
	echo '</table></div>';
}

function planner_cap_result_cells($result, $current)
{
	return array($result['state'], $result['instances'] === null ? '-' : $result['instances'],
		$result['limiting'] === '' ? '-' : PLANNER_CAP_RESOURCE_NAME[$result['limiting']],
		$current === null ? '-' : $current['count'] . ($current['stopped_at_cap'] ? '+' : ''));
}

/** One game on every agent and on the custom machine. */
function planner_cap_across_agents($mysqli, $games, $agents)
{
	echo '<h4>Compare one game across all agents</h4>';
	planner_cap_form_start('across');
	planner_cap_select('game', 'Game', planner_cap_game_options($games), planner_cap_get('game'));
	planner_cap_number_input('players', 'Expected connected players', '20');
	planner_cap_machine_fields($agents);
	planner_cap_form_end('Compare agents');
	if (planner_cap_get('cap') !== 'across') {
		return;
	}
	$players = (int)planner_cap_get_number('players');
	$cfg = planner_cap_find_game($games, planner_cap_get('game'));
	$settings = planner_cap_settings($mysqli);
	$rows = array();
	foreach ($agents as $agent) {
		$id = (int)$agent['remote_server_id'];
		list($result, $current) = planner_cap_run($mysqli, $cfg, planner_cap_agent_machine($mysqli, $agent), $id, $players, $players, array(), $settings);
		$rows[] = array_merge(array($agent['remote_server_name']), planner_cap_result_cells($result, $current));
	}
	list($result, $current) = planner_cap_run($mysqli, $cfg, planner_cap_custom_machine(), 0, $players, $players, array(), $settings);
	$rows[] = array_merge(array('Custom machine'), planner_cap_result_cells($result, $current));
	planner_cap_table(array('Agent', 'Confidence', 'Theoretical capacity', 'Limiting resource', 'Current additional'), $rows);
}

/** Every game on one machine (an agent or the custom machine), best first. */
function planner_cap_games_on_machine($mysqli, $games, $agents)
{
	echo '<h4>Compare games on one machine</h4>';
	planner_cap_form_start('games');
	planner_cap_number_input('players', 'Expected connected players', '20');
	planner_cap_machine_fields($agents);
	planner_cap_form_end('Compare games');
	if (planner_cap_get('cap') !== 'games') {
		return;
	}
	$players = (int)planner_cap_get_number('players');
	list($machine, $agentId, $name) = planner_cap_chosen_machine($mysqli, $agents);
	$settings = planner_cap_settings($mysqli);
	$rows = array();
	foreach ($games as $cfg) {
		$profile = planner_cap_profile($mysqli, $cfg, $players, $demand);
		$result = capacity_theoretical(array('machine' => $machine, 'profile' => $profile, 'players' => $players, 'settings' => $settings));
		$rows[] = array_merge(array($cfg['game_name']), planner_cap_result_cells($result, null));
	}
	usort($rows, function ($a, $b) {
		return (is_numeric($b[2]) ? $b[2] : -1) <=> (is_numeric($a[2]) ? $a[2] : -1);
	});
	echo '<p>' . planner_h($name) . ', theoretical capacity if the machine ran only that game.</p>';
	planner_cap_table(array('Game', 'Confidence', 'Theoretical capacity', 'Limiting resource', ''), $rows);
}

const PLANNER_CAP_MIXED_ROWS = 4;

/** Mixed-game planning: several games with server counts on one machine. */
function planner_cap_mixed($mysqli, $games, $agents)
{
	echo '<h4>Mixed-game planning</h4>';
	planner_cap_form_start('mixed');
	planner_cap_machine_fields($agents);
	for ($i = 1; $i <= PLANNER_CAP_MIXED_ROWS; $i++) {
		planner_cap_select('mg' . $i, 'Game ' . $i, array('' => '(none)') + planner_cap_game_options($games), planner_cap_get('mg' . $i));
		planner_cap_number_input('mp' . $i, 'Players per server', '20');
		planner_cap_number_input('mc' . $i, 'Servers', '1');
	}
	planner_cap_form_end('Check the mix');
	if (planner_cap_get('cap') !== 'mixed') {
		return;
	}
	$items = array();
	for ($i = 1; $i <= PLANNER_CAP_MIXED_ROWS; $i++) {
		if (planner_cap_get('mg' . $i) !== '') {
			$players = (int)planner_cap_get_number('mp' . $i);
			$profile = planner_cap_profile($mysqli, planner_cap_find_game($games, planner_cap_get('mg' . $i)), $players, $demand);
			$items[] = array('profile' => $profile + array('name' => planner_cap_get('mg' . $i)), 'players' => $players, 'count' => (int)planner_cap_get_number('mc' . $i));
		}
	}
	list($machine, $agentId, $name) = planner_cap_chosen_machine($mysqli, $agents);
	$mixed = capacity_mixed($machine, $items, planner_cap_settings($mysqli));
	echo '<div class="' . ($mixed['fits'] ? 'success' : 'warning') . '"><strong>' . planner_h($name) . ': '
		. ($mixed['fits'] ? 'the mix fits.' : 'the mix does not fit, or data is missing.') . '</strong>';
	foreach ($mixed['reasons'] as $reason) {
		echo '<br>' . planner_h($reason);
	}
	echo '<table class="planner-table">';
	foreach ($mixed['usage'] as $resource => $percent) {
		echo '<tr><th scope="row">' . planner_h(PLANNER_CAP_RESOURCE_NAME[$resource]) . '</th><td>' . ($percent === null ? 'no data' : planner_h($percent . '% of the usable amount')) . '</td></tr>';
	}
	echo '</table>' . ($mixed['limiting'] !== '' ? '<p>Busiest resource: ' . planner_h(PLANNER_CAP_RESOURCE_NAME[$mixed['limiting']]) . '.</p>' : '') . '</div>';
}

/** The whole capacity part. $inAdvanced is a callback that prints the older calculators inside the Advanced section. */
function planner_capacity_section($db, $inAdvanced)
{
	$mysqli = $db->getMysqli();
	$games = (array)$db->getGameCfgs();
	if ($mysqli === null || count($games) === 0) {
		echo '<p>The capacity calculator needs the game list and the database connection.</p>';
		$inAdvanced();
		return;
	}
	$agents = planner_cap_agents($db);
	planner_cap_basic($mysqli, $games, $agents);
	$open = in_array(planner_cap_get('cap'), array('across', 'games', 'mixed'), true) ? ' open' : '';
	echo '<details class="planner-advanced"' . $open . '><summary><strong>Advanced</strong>: comparisons, mixed games, measured usage, bandwidth and storage</summary>';
	echo '<section class="planner-section">';
	planner_cap_across_agents($mysqli, $games, $agents);
	planner_cap_games_on_machine($mysqli, $games, $agents);
	planner_cap_mixed($mysqli, $games, $agents);
	echo '</section>';
	$inAdvanced();
	echo '</details>';
}
