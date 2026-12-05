<?php
// Model tiers: default model, one-request upgrade, admin-only "think harder", and the migration.
// Run: php modules/assistant/tests/assistant_model_tiers_test.php   (no database, no network, no API key)
require_once(__DIR__ . '/../assistant_lib.php');
require_once(__DIR__ . '/../assistant_settings.php');

$failures = 0;
function check($name, $ok)
{
	global $failures;
	echo ($ok ? 'PASS ' : 'FAIL ') . $name . "\n";
	if (!$ok) {
		$failures++;
	}
}

$cfg = assistant_config(array());
check('defaults: Haiku medium, upgrade Sonnet medium, high effort high', $cfg['assistant_model'] === 'claude-haiku-5-5' && $cfg['assistant_effort'] === 'medium' && $cfg['assistant_upgrade_model'] === 'claude-sonnet-5-5' && $cfg['assistant_upgrade_effort'] === 'medium' && $cfg['assistant_high_effort'] === 'high');
check('the old admin and quick settings are not defined', array_intersect(array('assistant_admin_model', 'assistant_admin_effort', 'assistant_quick_model', 'assistant_quick_effort'), array_keys(assistant_setting_defs())) === array());
check('choice: admin in the admin chat only', assistant_choice_clean(true, 'admin', 'smartest', 'dietrying') === array('brain' => 'smartest', 'effort' => 'dietrying') && assistant_choice_clean(false, 'admin', 'smartest', 'dietrying') === assistant_choice_default() && assistant_choice_clean(true, 'server', 'smartest', 'dietrying') === assistant_choice_default());

// A fake model: records each call, then answers from a script of replies.
$calls = array();
$script = array();
$api = function ($key, $body) use (&$calls, &$script) {
	$calls[] = array($body['model'], $body['output_config']['effort']);
	$reply = array_shift($script);
	return array(200, array('stop_reason' => $reply[0], 'usage' => array('input_tokens' => 100, 'output_tokens' => 10), 'content' => $reply[1]));
};
$text = function ($t) { return array('end_turn', array(array('type' => 'text', 'text' => $t))); };
$tool = array('tool_use', array(array('type' => 'tool_use', 'id' => 'a', 'name' => 'list_servers', 'input' => array())));
$quick = function ($model, $effort) use ($api) { return assistant_quick('k', $model, $effort, array(), 'q', 'server', $api, array('cfg' => array())); };
$loop = function ($max_steps) use ($api, $cfg) {
	return function ($model, $effort) use ($api, $cfg, $max_steps) {
		return assistant_ask('k', $model, $effort, array(), 'q', function ($n, $i) { return array('data' => array('ok' => 1)); }, 'server', $api, array('cfg' => $cfg, 'max_steps' => $max_steps));
	};
};

// default: a direct answer stays on Haiku, medium
$script = array($text('Press Restart in Game Monitor.'));
$r = assistant_run_tiered($cfg, 'default', $quick);
check('default: answered by Haiku medium, one call, recorded', $calls === array(array('claude-haiku-5-5', 'medium')) && $r['model'] === 'claude-haiku-5-5' && $r['effort'] === 'medium' && $r['text'] === 'Press Restart in Game Monitor.');

// upgrade by marker: the quick answer asks for the deeper check; no second call here, deep runs on the upgrade tier
$calls = array();
$script = array($text("I'll check the log. [[DEEP]]"));
$r = assistant_run_tiered($cfg, 'default', $quick);
check('marker: quick stays on Haiku and hands over (deep=true, one call)', $r['deep'] === true && count($calls) === 1 && $r['model'] === 'claude-haiku-5-5');
check('the deeper check tier is the upgrade pair', assistant_model_for($cfg, 'upgrade') === array('claude-sonnet-5-5', 'medium'));

// upgrade on no answer: empty quick answer, then step cap, then token cap
$calls = array();
$script = array($text(''), $text('Sonnet answer'));
$r = assistant_run_tiered($cfg, 'default', $quick);
check('empty answer: rerun once on Sonnet medium, tokens added up', $calls === array(array('claude-haiku-5-5', 'medium'), array('claude-sonnet-5-5', 'medium')) && $r['text'] === 'Sonnet answer' && $r['model'] === 'claude-sonnet-5-5' && $r['input_tokens'] === 200);

$calls = array();
$script = array($tool, $tool, $text('summary'), $text('Sonnet answer'));
$r = assistant_run_tiered($cfg, 'default', $loop(1));
check('step cap on Haiku: rerun on Sonnet', count($calls) === 4 && $calls[0][0] === 'claude-haiku-5-5' && $calls[2][0] === 'claude-haiku-5-5' && $calls[3] === array('claude-sonnet-5-5', 'medium') && $r['text'] === 'Sonnet answer' && $r['model'] === 'claude-sonnet-5-5');

$calls = array();
$script = array(array('max_tokens', array(array('type' => 'thinking', 'thinking' => 'x'))), $text('Sonnet answer'));
$r = assistant_run_tiered($cfg, 'default', $loop(3));
check('token cap with no answer on Haiku: rerun on Sonnet', count($calls) === 2 && $calls[1][0] === 'claude-sonnet-5-5' && $r['text'] === 'Sonnet answer');

$calls = array();
$script = array($text('Haiku answer'));
$r = assistant_run_tiered($cfg, 'default', $loop(3));
check('a normal Haiku answer is not upgraded', count($calls) === 1 && $r['model'] === 'claude-haiku-5-5');

// no answer on the upgrade tier is final
$calls = array();
$script = array($tool, $tool, $text('summary'));
$r = assistant_run_tiered($cfg, 'upgrade', $loop(1));
check('the upgrade tier is not upgraded again', count($calls) === 3 && $calls[0][0] === 'claude-sonnet-5-5' && $r['model'] === 'claude-sonnet-5-5');

// admin high
$calls = array();
$script = array($text('deep thought'));
$r = assistant_run_tiered($cfg, 'high', $loop(3));
check('admin think harder: Sonnet at high effort', $calls === array(array('claude-sonnet-5-5', 'high')) && $r['effort'] === 'high');

// the next request is back on the default: nothing is carried over
$calls = array();
$script = array($text('plain'));
$r = assistant_run_tiered($cfg, 'default', $quick);
check('next request starts on the default again', $calls === array(array('claude-haiku-5-5', 'medium')) && $r['model'] === 'claude-haiku-5-5');

// settings: changed values are used, bad ones fall back
$cfg2 = assistant_config(array('assistant_model' => 'claude-opus-5-5', 'assistant_effort_average' => 'low', 'assistant_high_effort' => 'bogus'));
check('settings change the tiers; a bad value falls back', assistant_model_for($cfg2, 'default')[0] === 'claude-opus-5-5' && assistant_model_for($cfg2, 'upgrade')[1] === 'low' && assistant_model_for($cfg2, 'default')[1] === 'low' && assistant_model_for($cfg2, 'high')[1] === 'high');

// ---- migration -------------------------------------------------------------------------------------
define('DB_PREFIX', 'gse_');
$source = file_get_contents(__DIR__ . '/../module.php');
check('module db_version is 8 and has migration 4', strpos($source, '$db_version = 8;') !== false && strpos($source, '$install_queries[4]') !== false);
require_once(__DIR__ . '/../module.php');
class MigrationDb
{
	public $columns = array(); // 'table.col'
	public $settings = array('assistant_admin_model' => 'claude-opus-5-5', 'assistant_admin_effort' => 'high', 'assistant_quick_model' => 'claude-haiku-5-5', 'assistant_quick_effort' => 'low', 'assistant_model' => 'claude-sonnet-5-5', 'other' => 'keep');
	public $alters = 0;
	function realEscapeSingle($v) { return addslashes($v); }
	function resultQuery($sql)
	{
		preg_match("/TABLE_NAME = '(\w+)' AND COLUMN_NAME = '(\w+)'/", $sql, $m);
		return isset($this->columns[$m[1] . '.' . $m[2]]) ? array(array('1' => 1)) : array();
	}
	function query($sql)
	{
		if (preg_match('/^ALTER TABLE `(\w+)` ADD COLUMN `(\w+)`/', $sql, $m)) {
			if (isset($this->columns[$m[1] . '.' . $m[2]])) { return false; }
			$this->columns[$m[1] . '.' . $m[2]] = true;
			$this->alters++;
		} elseif (preg_match("/^INSERT INTO `gse_settings` .* VALUES \('(\w+)', '([\w-]+)'\)/", $sql, $m)) {
			$this->settings[$m[1]] = $m[2];
		} elseif (preg_match("/^DELETE FROM `gse_settings` WHERE `setting` IN \((.*)\)$/", $sql, $m)) {
			foreach (explode(',', str_replace("'", '', $m[1])) as $k) { unset($this->settings[$k]); }
		}
		return true;
	}
}
$mdb = new MigrationDb();
$ok1 = $install_queries[4][0]($mdb);
$after_first = array($mdb->settings, $mdb->columns);
$ok2 = $install_queries[4][0]($mdb);
check('migration: columns on the log and the jobs', $ok1 && isset($mdb->columns['gse_assistant_log.model'], $mdb->columns['gse_assistant_log.effort'], $mdb->columns['gse_assistant_jobs.model'], $mdb->columns['gse_assistant_jobs.effort']));
check('migration: new settings set, removed ones deleted, others untouched', $mdb->settings === array('assistant_model' => 'claude-haiku-5-5', 'other' => 'keep', 'assistant_effort' => 'medium', 'assistant_upgrade_model' => 'claude-sonnet-5-5', 'assistant_upgrade_effort' => 'medium', 'assistant_high_effort' => 'high'));
check('migration: running it again changes nothing and does not fail', $ok2 && $mdb->alters === 4 && array($mdb->settings, $mdb->columns) === $after_first);

echo $failures === 0 ? "All passed\n" : $failures . " failed\n";
exit($failures === 0 ? 0 : 1);
