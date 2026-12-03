<?php
// The SQLite stand-in in policy_sqlite.inc declares its own mysqli class, which cannot exist next to the real mysqli
// extension. A test that uses it calls this first: it runs the same test again with PHP started without that extension.
function policy_test_rerun_without_mysqli(string $file): void
{
    if (class_exists('mysqli')) {
        passthru(escapeshellarg(PHP_BINARY) . ' -n -d extension=pdo -d extension=pdo_sqlite -d extension=mbstring ' . escapeshellarg($file), $code);
        exit($code);
    }
}
