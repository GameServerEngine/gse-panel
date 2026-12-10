<?php
// cfg_text_replace.php: tagValueByName must replace only the attribute value, and the custom fields
// section must only run when the server has saved custom fields. Run: php includes/tests/cfg_text_replace_test.php
require_once __DIR__ . '/diag_test_helper.php';
$source = file_get_contents(dirname(__DIR__, 2) . '/modules/gamemanager/cfg_text_replace.php');

check('source uses the attribute-only pattern', strpos($source, 'value=)("[^"]*")/m') !== false);
check('source no longer uses the greedy pattern', strpos($source, 'value=)(".*")') === false);

// Same pattern as the source, on a 7 Days to Die style line with a quoted comment after it.
$line = '<property name="GameWorld" value="Navezgane"/> <!-- "RWG" (see "Navezgane", "PREGEN6k") -->';
$pattern = '/(property.*name="GameWorld".*value=)("[^"]*")/m';
$out = preg_replace($pattern, '$1"PREGEN6k"', $line, 1);
check('only the value is replaced, the comment is kept',
	$out === '<property name="GameWorld" value="PREGEN6k"/> <!-- "RWG" (see "Navezgane", "PREGEN6k") -->');

// Custom fields: skipped when nothing is saved.
check('custom fields only applied when some are saved', strpos($source, 'if($fields && !empty($custom_fields))') !== false);
foreach (array('', 'null', '[]') as $saved) {
	check('no saved fields: ' . json_encode($saved), empty((array)json_decode($saved, true)));
}
// user_games/custom_fields.php guards array_key_exists with is_array, so an empty array is fine there.
$page = file_get_contents(dirname(__DIR__, 2) . '/modules/user_games/custom_fields.php');
check('custom_fields.php guards with is_array', strpos($page, 'is_array($custom_fields) and array_key_exists') !== false);
echo "All passed\n";
