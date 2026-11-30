<?php
// User content and customisable files during an update. Run from anywhere:  php modules/update/tests/user_content_test.php
require_once dirname(__DIR__) . '/update_safety.php';
function uc_assert($ok, $m) { if (!$ok) { fwrite(STDERR, "FAIL: $m\n"); exit(1); } echo "PASS: $m\n"; }

/* ---------- which paths are what ---------- */
foreach (array('modules/news/data/listings.xml', 'modules/news/data/listings_1613067749.xml', 'modules/news/uploads/photo.png',
	'modules/tickets/uploads/0fba4a38e62886201af21ceb.png', 'modules/tickets/uploads/deep/er/file.txt', 'uploads/map_images/3/a.jpg') as $p) {
	uc_assert(update_is_user_content($p) && update_should_skip($p), "$p is user content: the update never touches it");
}
foreach (array('modules/news/config.php', 'modules/news/data/listings.xml') as $p) {
	uc_assert(update_is_user_content($p) && update_should_skip($p), "$p is the live news file of this server: the update never touches it");
}
foreach (array('modules/news/config.php.orig', 'modules/news/data/listings.xml.orig') as $p) {
	uc_assert(!update_is_user_content($p), "$p is the shipped default: the update installs it");
}
foreach (array('modules/tickets/uploads/.htaccess', 'modules/tickets/uploads/readme.txt', 'modules/news/uploads/index.php') as $p) {
	uc_assert(!update_is_user_content($p), "$p is a guard file: still installed by the update");
}
foreach (array('modules/news/index.php', 'modules/tickets/viewTicket.php', 'modules/news/js/tinymce/tinymce.min.js', 'home.php', 'themes/Obsidian/upload/x.js') as $p) {
	uc_assert(!update_is_user_content($p) && !update_should_skip($p), "$p is code: the update installs it");
}
uc_assert(update_is_user_content('./modules/news/data/listings.xml') && update_is_user_content('/modules/news/data/listings.xml'), 'a leading ./ or / does not hide user content');
uc_assert(!update_repair_skip('modules/tickets/uploads/a.png') && !update_repair_skip('modules/news/data/listings.xml'), 'the permission repair still repairs the user-content folders');
uc_assert(update_repair_skip('uploads/map_images/3/a.jpg') && update_repair_skip('.git/config'), 'the permission repair still skips the protected folders');
uc_assert(update_is_customisable('modules/config_games/server_configs/cstrike.xml') && !update_is_customisable('modules/config_games/server_config_parser.php'), 'game XML definitions are customisable, the code next to them is not');

/* ---------- what the update offers and keeps ---------- */
$root = sys_get_temp_dir() . '/uc_test_' . bin2hex(random_bytes(4));
function uc_put($root, $rel, $text) { @mkdir(dirname("$root/$rel"), 0777, true); file_put_contents("$root/$rel", $text); }
$files = array(
	'modules/news/data/listings.xml' => array('shipped', 'my news'),                      // user content, changed
	'modules/tickets/uploads/a.png' => array('shipped', 'a customer picture'),           // user content, changed
	'modules/tickets/viewTicket.php' => array('code v1', 'code v1 edited by me'),        // code, edited
	'modules/tickets/include/ticket.php' => array('code v1', 'code v1'),                 // code, untouched
	'modules/config_games/server_configs/cstrike.xml' => array('xml v1', 'xml v1 my port'), // customisable, changed
	'modules/config_games/server_configs/css.xml' => array('xml v1', 'xml v1'),          // customisable, untouched
);
$manifest = um_empty_manifest();
foreach ($files as $rel => $v) {
	uc_put($root, $rel, $v[0]);
	$manifest['files'][$rel] = array('sha256' => um_sha256("$root/$rel"), 'version' => '1.0');
	uc_put($root, $rel, $v[1]);
}
$edited = um_find_edited($root, $manifest);
uc_assert($edited === array('modules/tickets/viewTicket.php'), 'only the edited CODE file is offered for review: no news, no attachments, no game XML');
$custom = um_find_customised($root, $manifest);
uc_assert($custom === array('modules/config_games/server_configs/cstrike.xml'), 'only the game XML that was changed on this server counts as customised');
$overwrite_all = array('modules/tickets/viewTicket.php' => 'overwrite', 'modules/config_games/server_configs/cstrike.xml' => 'overwrite');
uc_assert(um_skip_reason('modules/config_games/server_configs/cstrike.xml', array(), $edited, $overwrite_all, $custom) === 'kept your customised version', 'a customised game XML is kept even if an old choice said overwrite');
uc_assert(um_skip_reason('modules/config_games/server_configs/css.xml', array(), $edited, $overwrite_all, $custom) === '', 'an untouched game XML is updated normally');
uc_assert(um_skip_reason('modules/tickets/viewTicket.php', array(), $edited, $overwrite_all, $custom) === '', 'an edited code file still follows the choice made on the review page (overwrite)');
uc_assert(um_skip_reason('modules/tickets/viewTicket.php', array(), $edited, array(), $custom) === 'kept your edited version', 'and is kept when no choice was made');
uc_assert(um_skip_reason('modules/news/index.php', array(), $edited, $overwrite_all) === '' && um_skip_reason('x.php', array(), array(), array()) === '', 'the old four-argument call still works');

foreach (array_keys($files) as $rel) { @unlink("$root/$rel"); }
echo "All user content tests passed.\n";
