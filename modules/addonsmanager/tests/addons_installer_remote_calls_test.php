<?php
// Checks that every $remote->method() used by the addon installer exists in RemoteLibrary.
$installer = file_get_contents(__DIR__ . '/../addons_installer.php');
$library = file_get_contents(__DIR__ . '/../../../includes/lib_remote.php');
preg_match_all('/\$remote->(\w+)\(/', $installer, $found);
$failed = 0;
foreach (array_unique($found[1]) as $method) {
	if (!preg_match('/function\s+' . $method . '\s*\(/', $library)) {
		echo "FAIL: RemoteLibrary has no $method()\n";
		$failed++;
	}
}
echo $failed ? "$failed missing\n" : "OK: all remote calls exist\n";
exit($failed ? 1 : 0);
