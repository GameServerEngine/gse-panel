<?php
// Static check: storefront pages must require login_required/session_bridge/bootstrap
// before they print any output, otherwise session_start() fails with "headers already sent".

$pagesDir = dirname(__DIR__);
$failures = [];

foreach (glob($pagesDir . '/*.php') as $file) {
    $firstOutputLine = 0;
    $firstRequireLine = 0;
    foreach (token_get_all(file_get_contents($file)) as $token) {
        if (!is_array($token)) {
            continue;
        }
        [$id, $text, $line] = $token;
        $isOutput = ($id === T_INLINE_HTML && trim($text) !== '') || $id === T_ECHO || $id === T_PRINT;
        if ($isOutput && $firstOutputLine === 0) {
            $firstOutputLine = $line;
        }
        $isSessionRequire = $id === T_CONSTANT_ENCAPSED_STRING
            && preg_match('/(login_required|session_bridge|bootstrap)\.php/', $text);
        if ($isSessionRequire && $firstRequireLine === 0) {
            $firstRequireLine = $line;
        }
    }
    if ($firstOutputLine > 0 && $firstRequireLine > 0 && $firstOutputLine < $firstRequireLine) {
        $failures[] = basename($file) . ": output on line $firstOutputLine, session require on line $firstRequireLine";
    }
}

if ($failures) {
    echo "FAIL\n" . implode("\n", $failures) . "\n";
    exit(1);
}
echo "OK: no storefront page prints output before its session require\n";
