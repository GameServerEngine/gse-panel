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
$run = function (string $layout) use ($script) {
	$dir = sys_get_temp_dir() . '/gse_bepinex_' . getmypid() . '_' . $layout;
	$mono = "$dir/7DaysToDieServer_Data/MonoBleedingEdge/etc/mono";
	mkdir($mono, 0700, true);
	file_put_contents("$mono/config", "<configuration>\n</configuration>\n");
	if ($layout !== 'none') {
		mkdir("$dir/BepInEx/core", 0700, true);
		touch("$dir/BepInEx/core/BepInEx.Preloader.dll");
	}
	if ($layout === 'official') {
		touch("$dir/run_bepinex.sh");
		chmod("$dir/run_bepinex.sh", 0700);
	}
	if ($layout === 'doorstop_libs') {
		mkdir("$dir/doorstop_libs", 0700);
		touch("$dir/doorstop_libs/libdoorstop_x64.so");
	}
	file_put_contents("$dir/pre.sh", "GSE_LAUNCH_PREFIX='nice -n 5'\n" . $script . "\necho \"R=[\$GSE_LAUNCH_PREFIX] E=\$DOORSTOP_ENABLED T=\$DOORSTOP_TARGET_ASSEMBLY P=\$LD_PRELOAD\"\n");
	// Twice, as two starts of the same server.
	shell_exec('cd ' . escapeshellarg($dir) . ' && sh pre.sh 2>/dev/null');
	$out = (string)shell_exec('cd ' . escapeshellarg($dir) . ' && sh pre.sh 2>/dev/null');
	$config = file_get_contents("$mono/config");
	shell_exec('rm -rf ' . escapeshellarg($dir));
	return array($out, $config, $dir);
};
list($out, $config) = $run('none');
check(strpos($out, 'R=[nice -n 5] E= T= P=') !== false, 'without BepInEx nothing is changed');
check(substr_count($config, 'libdl.so.2') === 0, 'without BepInEx the mono config is untouched');
list($out, $config) = $run('official');
check(strpos($out, 'R=[nice -n 5 ./run_bepinex.sh] E= T= P=') !== false, 'the official download starts through run_bepinex.sh');
check(substr_count($config, 'libdl.so.2') === 1, 'the mono line is added once');
list($out, $config, $dir) = $run('doorstop_libs');
check(strpos($out, "R=[nice -n 5] E=1 T=$dir/BepInEx/core/BepInEx.Preloader.dll P=libdoorstop_x64.so") !== false, 'uploaded packs with doorstop_libs still load');
exit($fail ? 1 : 0);
