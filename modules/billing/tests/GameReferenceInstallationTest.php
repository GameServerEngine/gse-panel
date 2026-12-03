<?php
// The game reference parser reads how each platform is installed (steamcmd, rsync, manual) and
// whether an order can install it alone, without ever carrying the private file server address.
require_once __DIR__ . '/../includes/game_reference_parser.php';

function assertInstall($condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException('Expected true: ' . $message);
    }
}

$fixtures = __DIR__ . '/../../../tests/fixtures/installation/';
function parseFixture(string $file): array
{
    global $fixtures;
    $problems = [];
    $parsed = game_reference_parse_xml($fixtures . $file, $problems);
    assertInstall($parsed !== null && $problems === [], "$file parses");
    return $parsed;
}

$rsync = parseFixture('dual_rsync.xml')['installation'];
assertInstall($rsync['linux']['method'] === 'rsync' && $rsync['linux']['auto_provisionable'], 'rsync linux is provisionable');
assertInstall($rsync['windows']['method'] === 'rsync' && $rsync['windows']['auto_provisionable'], 'platform-specific rsync_source makes windows provisionable');

$mixed = parseFixture('dual_mixed.xml')['installation'];
assertInstall($mixed['linux']['method'] === 'rsync' && $mixed['linux']['auto_provisionable'], 'mixed game: linux uses rsync');
assertInstall($mixed['windows']['method'] === 'steamcmd' && $mixed['windows']['auto_provisionable'], 'mixed game: the windows block overrides the installer');

$manual = parseFixture('manual_game.xml')['installation'];
foreach (['linux', 'windows'] as $os) {
    assertInstall($manual[$os]['method'] === 'manual' && $manual[$os]['manual_required'] && !$manual[$os]['auto_provisionable'], "manual $os is not automatic");
    assertInstall($manual[$os]['reason'] !== '', "manual $os says why");
}

$old = parseFixture('steam_no_appid.xml')['installation'];
assertInstall(!$old['linux']['auto_provisionable'] && strpos($old['linux']['reason'], 'installer_name') !== false, 'steam without an application id is not advertised as automatic');
assertInstall(parseFixture('steam_ok.xml')['installation']['linux']['auto_provisionable'], 'steam with an application id is automatic');

$only = parseFixture('linux_only_steam.xml')['installation'];
assertInstall(array_keys($only) === ['linux'], 'a game with only a linux block lists only linux');

$unknown = parseFixture('legacy_script.xml')['installation'];
assertInstall($unknown['linux']['method'] === 'unknown' && !$unknown['linux']['auto_provisionable'], 'an unknown installer is not advertised as automatic');

// An rsync game that has a source for one platform only: the other platform is not provisionable.
$xml = simplexml_load_string('<game_config><game_key>t</game_key><installer>rsync</installer>'
    . '<rsync_source>rsync://files.vpn.isaserver.net/repository/games/t/linux/</rsync_source><mods><mod key="d"><name>D</name></mod></mods></game_config>');
$install = game_reference_installation($xml);
assertInstall($install['linux']['auto_provisionable'] && !$install['windows']['auto_provisionable'], 'a platform without a usable source is not provisionable');
$bad = simplexml_load_string('<game_config><game_key>t</game_key><installer>rsync</installer><rsync_source>rsync://evil.example/x/</rsync_source><mods><mod key="d"><name>D</name></mod></mods></game_config>');
assertInstall(!game_reference_installation($bad)['linux']['auto_provisionable'], 'an unauthorized host is not provisionable');

// The private file server never reaches the public reference.
foreach (['dual_rsync.xml', 'dual_mixed.xml'] as $file) {
    $json = json_encode(parseFixture($file));
    assertInstall(strpos($json, 'isaserver') === false && strpos($json, 'rsync://') === false && strpos($json, 'fixture_repo') === false, "$file reference holds no file server address");
}
assertInstall(strpos(json_encode(game_reference_installation($bad)), 'evil.example') === false && strpos(json_encode($install), 'isaserver') === false, 'reasons do not name hosts');

// The admin docs page shows the method and never a URL.
$docs = file_get_contents(__DIR__ . '/../docs.php');
assertInstall(strpos($docs, "'Installation (' . \$installOs . ')'") !== false && strpos($docs, 'rsync_source') === false, 'docs.php shows the method, not the source');

echo "GameReferenceInstallationTest passed\n";
