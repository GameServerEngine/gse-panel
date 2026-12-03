<?php
// Filesystem-only validation; no database, remote fetches or child processes.
require_once dirname(__DIR__, 3) . '/tools/audit_game_images.php';
require_once dirname(__DIR__, 2) . '/update/game_image_consolidation.php';
$checks = 0;
function image_check($ok, $message) {
    global $checks;
    if (!$ok) throw new RuntimeException('FAIL: ' . $message);
    $checks++;
}
image_check(game_image_url('day_z.jpg') === 'images/games/day_z.jpg', 'panel pages get the relative URL');
image_check(game_image_url('My Custom Game.jpg') === 'images/games/My%20Custom%20Game.jpg', 'administrator-selected legacy filenames with spaces remain valid');
image_check(game_image_url('..\\config.jpg') === '', 'Windows-style traversal rejected');
image_check(game_image_url('image.php.jpg') === '', 'executable multi-extension filename rejected');
image_check(is_file(game_image_local_path('images/games/day_z.jpg')), 'server signature rendering resolves relative URL to local file');
image_check(game_image_local_path('images/games/%2e%2e%2fconfig.php') === '', 'encoded traversal cannot become a local image path');
// Billing/storefront context: panel_asset_url() exists (stand-in for the real one in billing_bootstrap.php).
if (!function_exists('panel_asset_url')) {
    function panel_asset_url(string $path): string { return '/panel/' . ltrim($path, '/'); }
}
image_check(game_image_url('day_z.jpg') === '/panel/images/games/day_z.jpg', 'storefront URL is built by panel_asset_url');
image_check(is_file(game_image_local_path('/panel/images/games/day_z.jpg')), 'storefront URL resolves to local file');
image_check(game_image_local_path('/panel/images/games/%2e%2e%2fconfig.php') === '', 'encoded traversal rejected for storefront URL');
image_check(game_image_local_path('/images/games/day_z.jpg') === '', 'URL outside the panel asset prefix is not a local path');
image_check(game_image_url('../dayz.jpg') === '' && game_image_url('https://bad.test/a.jpg') === '', 'unsafe paths and hotlinks rejected');
image_check(catalog_guess_image('dayz.xml', array('day_z.jpg')) === 'day_z.jpg', 'punctuation matching retained');
image_check(catalog_guess_image('rust.xml', array('rust_header.jpg')) === 'rust_header.jpg', 'reviewed legacy alias matches');
image_check(catalog_guess_image('cs2.xml', array('cs_go.jpg')) === '', 'CS2 never uses CS:GO artwork');
image_check(catalog_guess_image('arkascended.xml', array('arkse.jpg')) === '', 'ARK editions remain distinct');
image_check(catalog_guess_image('papermc.xml', array('minecraft.jpg')) === 'minecraft.jpg', 'PaperMC intentionally shares Minecraft Java artwork');
image_check(catalog_guess_image('spigotmc.xml', array('minecraft.jpg')) === 'minecraft.jpg', 'Spigot intentionally shares Minecraft Java artwork');
image_check(catalog_guess_image('minecraft_bedrock.xml', array('minecraft.jpg')) === '', 'Java artwork is not assigned to Bedrock');
image_check(catalog_guess_image('luanti.xml', array('luanti.png')) === 'luanti.png', 'canonical new image matches automatically');
$root = sys_get_temp_dir() . '/game-image-test-' . bin2hex(random_bytes(6));
mkdir($root . '/images/games', 0700, true);
mkdir($root . '/modules/config_games/server_configs', 0700, true);
mkdir($root . '/modules/billing/images/games', 0700, true);
try {
    copy(dirname(__DIR__, 2) . '/config_games/server_configs/inactive/luanti.xml', $root . '/modules/config_games/server_configs/luanti.xml');
    $image = imagecreatetruecolor(128, 128);
    imagepng($image, $root . '/images/games/luanti.png');
    imagedestroy($image);
    copy($root . '/images/games/luanti.png', $root . '/images/games/other.png');
    file_put_contents($root . '/images/games/invalid.jpg', '<html>404 error</html>');
    $audit = audit_game_images($root);
    image_check($audit['summary']['valid_matching_images'] === 1, 'full decoding finds valid image');
    image_check($audit['invalid_images'] === array('invalid.jpg'), 'HTML error page fails validation');
    image_check(count($audit['duplicate_images']) === 1, 'byte-identical duplicate found');
    image_check(!in_array('other.png', $audit['unmatched_images'], true), 'duplicate artwork is not misreported as unrelated');
    unlink($root . '/images/games/luanti.png');
    image_check(audit_game_images($root)['summary']['missing_images'] === 1, 'new XML without matching artwork fails coverage');
    image_check(!in_array('invalid.jpg', catalog_list_images($root . '/images/games'), true), 'image selector excludes invalid files');
    copy($root . '/images/games/other.png', $root . '/modules/billing/images/games/custom.png');
    // No database write is needed for a new custom filename without conflicts.
    $report = consolidate_game_images($root, null, '');
    image_check(is_file($root . '/images/games/custom.png'), 'legacy custom image copied to canonical directory');
    image_check(is_file($root . '/modules/billing/images/games/custom.png') && $report['retained_custom'] === array('custom.png'), 'customized legacy content is not deleted');
    $originalHash = hash_file('sha256', $root . '/images/games/custom.png');
    $image = imagecreatetruecolor(128, 128);
    imagefill($image, 0, 0, imagecolorallocate($image, 20, 100, 200));
    imagepng($image, $root . '/modules/billing/images/games/custom.png');
    imagedestroy($image);
    $connection = new class {
        public array $writes = array();
        function prepare($sql) {
            return new class($this) {
                private $connection;
                private array $values;
                function __construct($connection) { $this->connection = $connection; }
                function bind_param($types, &...$values) { $this->values = $values; }
                function execute() { $this->connection->writes[] = $this->values; return true; }
                function get_result() { return false; }
                function close() {}
            };
        }
    };
    $report = consolidate_game_images($root, $connection, '');
    image_check(hash_file('sha256', $root . '/images/games/custom.png') === $originalHash, 'filename conflict never overwrites canonical administrator artwork');
    $newName = $connection->writes[0][0];
    image_check($connection->writes[0][1] === 'custom.png' && is_file($root . '/images/games/' . $newName), 'conflicting catalog choice migrates to a distinct verified local filename');
    image_check(hash_file('sha256', $root . '/images/games/' . $newName) === hash_file('sha256', $root . '/modules/billing/images/games/custom.png'), 'legacy administrator selection keeps its original bytes');
    copy(game_image_directory() . '/day_z.jpg', $root . '/images/games/day_z.jpg');
    copy(game_image_directory() . '/day_z.jpg', $root . '/modules/billing/images/games/day_z.jpg');
    $report = consolidate_game_images($root, $connection, '');
    image_check(!is_file($root . '/modules/billing/images/games/day_z.jpg') && is_file($root . '/images/games/day_z.jpg'), 'release removes only unchanged known bundled duplicates');
    image_check(is_file($root . '/modules/billing/images/games/custom.png'), 'custom legacy backup survives repeated consolidation');
    echo "$checks game image checks passed.\n";
} finally {
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($iterator as $path) $path->isDir() ? rmdir($path->getPathname()) : unlink($path->getPathname());
    rmdir($root);
}
