<?php
// The 7 Days to Die pre_start loads BepInEx only when the game folder holds it.
$root = dirname(__DIR__);
$xml = new DOMDocument();
$xml->load($root . '/server_configs/7daystodie.xml');
$fail = 0;
function check($ok, $name) { global $fail; echo ($ok ? 'ok ' : 'FAIL ') . $name . "\n"; if (!$ok) $fail++; }
check($xml->schemaValidate($root . '/schema_server_config.xml'), 'config matches the schema');
$node = $xml->getElementsByTagName('pre_start')->item(0);
$script = $node ? trim($node->textContent) : '';
$run = function (bool $bepinex) use ($script) {
	$dir = sys_get_temp_dir() . '/gse_bepinex_' . getmypid() . ($bepinex ? '_on' : '_off');
	$mono = "$dir/7DaysToDieServer_Data/MonoBleedingEdge/etc/mono";
	mkdir($mono, 0700, true);
	file_put_contents("$mono/config", "<configuration>\n</configuration>\n");
	if ($bepinex) {
		mkdir("$dir/BepInEx/core", 0700, true);
		mkdir("$dir/doorstop_libs", 0700);
		touch("$dir/BepInEx/core/BepInEx.Preloader.dll");
		touch("$dir/doorstop_libs/libdoorstop_x64.so");
	}
	file_put_contents("$dir/pre.sh", $script . "\n" . $script . "\necho \"E=\$DOORSTOP_ENABLED T=\$DOORSTOP_TARGET_ASSEMBLY P=\$LD_PRELOAD\"\n");
	$out = (string)shell_exec('cd ' . escapeshellarg($dir) . ' && sh pre.sh 2>/dev/null');
	$config = file_get_contents("$mono/config");
	shell_exec('rm -rf ' . escapeshellarg($dir));
	return array($out, $config, $dir);
};
list($out, $config) = $run(false);
check(strpos($out, 'E= T= P=') !== false, 'without BepInEx nothing is set');
check(substr_count($config, 'libdl.so.2') === 0, 'without BepInEx the mono config is untouched');
list($out, $config, $dir) = $run(true);
check(strpos($out, "E=1 T=$dir/BepInEx/core/BepInEx.Preloader.dll P=libdoorstop_x64.so") !== false, 'with BepInEx the loader is set');
check(substr_count($config, 'libdl.so.2') === 1, 'the mono line is added once');
exit($fail ? 1 : 0);
