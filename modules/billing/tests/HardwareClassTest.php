<?php
require_once dirname(__DIR__) . '/includes/hardware_class.php';

$fail = 0;
function hw_check(string $label, bool $ok): void
{
    global $fail;
    echo ($ok ? 'PASS: ' : 'FAIL: ') . $label . "\n";
    if (!$ok) { $fail++; }
}

hw_check('class A agent runs a "C or better" game', hardware_class_allows('A', 'C'));
hw_check('class C agent runs a "C or better" game', hardware_class_allows('C', 'C'));
hw_check('class D agent does not run a "C or better" game', !hardware_class_allows('D', 'C'));
hw_check('class B agent does not run an "A or better" game', !hardware_class_allows('B', 'A'));
hw_check('an unclassified agent never qualifies', !hardware_class_allows(null, 'D') && !hardware_class_allows('', 'D'));
hw_check('an unclassified game never qualifies', !hardware_class_allows('A', null));
hw_check('lower-case and junk input is cleaned', hardware_class_clean(' b ') === 'B' && hardware_class_clean('E') === null);

echo $fail ? "Hardware class tests FAILED.\n" : "All hardware class tests passed.\n";
exit($fail ? 1 : 0);
