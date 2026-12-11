<?php
// Every ready definition in mod_library/ must pass the mod schema and give a part for every system it names.
// Run: php modules/addonsmanager/tests/mod_library_test.php
require_once __DIR__ . '/../server_content_mods.php';
$fail = 0;
foreach (glob(__DIR__ . '/../mod_library/*.xml') as $file) {
	$xml = file_get_contents($file);
	$errors = scm_mod_definition_errors($xml);
	$definition = scm_mod_definition(array('install_method' => 'mod', 'mod_definition' => $xml));
	$linux = scm_mod_os_part($definition, 'linux') !== null;
	$windows = scm_mod_os_part($definition, 'windows') !== null;
	// DayZ's launcher exists for Windows only; every other definition covers both systems.
	$ok = empty($errors) && ($windows && ($linux || basename($file) === 'dzsalmodserver_dayz.xml'));
	echo ($ok ? 'ok ' : 'FAIL ') . basename($file) . ($errors ? ': ' . implode('; ', $errors) : '') . "\n";
	if (!$ok) $fail++;
}
exit($fail ? 1 : 0);
