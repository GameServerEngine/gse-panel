<?php
// Every ready definition in mod_library/ must pass the mod schema and give a Linux and a Windows part.
// Run: php modules/addonsmanager/tests/mod_library_test.php
require_once __DIR__ . '/../server_content_mods.php';
$fail = 0;
foreach (glob(__DIR__ . '/../mod_library/*.xml') as $file) {
	$xml = file_get_contents($file);
	$errors = scm_mod_definition_errors($xml);
	$ok = empty($errors) && scm_mod_os_part(scm_mod_definition(array('install_method' => 'mod', 'mod_definition' => $xml)), 'linux') !== null
		&& scm_mod_os_part(scm_mod_definition(array('install_method' => 'mod', 'mod_definition' => $xml)), 'windows') !== null;
	echo ($ok ? 'ok ' : 'FAIL ') . basename($file) . ($errors ? ': ' . implode('; ', $errors) : '') . "\n";
	if (!$ok) $fail++;
}
exit($fail ? 1 : 0);
