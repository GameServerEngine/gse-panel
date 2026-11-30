<?php
/** Shared game artwork paths. Filenames remain stable so saved catalog choices keep working. */
function game_image_directory(): string
{
    return __DIR__ . '/../images/games';
}

function game_image_filename(string $name): bool
{
    // Preserve safe legacy names (including spaces), while rejecting paths, control bytes and executable suffixes.
    if ($name === '' || basename($name) !== $name || strpos($name, '\\') !== false || preg_match('/[\x00-\x1f\x7f]/', $name)) {
        return false;
    }
    return in_array(strtolower(pathinfo($name, PATHINFO_EXTENSION)), array('jpg', 'jpeg', 'png', 'webp', 'gif'), true)
        && !preg_match('/\.(?:php[0-9]*|phtml|phar)(?:\.|$)/i', $name);
}

/** Billing/storefront pages build the URL with panel_asset_url(); panel pages use a relative path, like images/map_none.png. */
function game_image_url(string $name): string
{
    if (!game_image_filename($name)) return '';
    $path = 'images/games/' . rawurlencode($name);
    return function_exists('panel_asset_url') ? panel_asset_url($path) : $path;
}

/** Filesystem consumers (for example server signature rendering) must not open a public URL as a path. */
function game_image_local_path(string $url): string
{
    $prefixes = array('images/games/');
    if (function_exists('panel_asset_url')) $prefixes[] = panel_asset_url('images/games/');
    foreach ($prefixes as $prefix) {
        if (strpos($url, $prefix) !== 0) continue;
        $name = rawurldecode(substr($url, strlen($prefix)));
        return game_image_filename($name) ? game_image_directory() . '/' . $name : '';
    }
    return '';
}

/** Header validation for selection; the developer audit also decodes the complete image. */
function game_image_valid(string $path, bool $decode = false): bool
{
    if (!is_file($path) || is_link($path) || filesize($path) === 0 || filesize($path) > 8 * 1024 * 1024) {
        return false;
    }
    $size = @getimagesize($path);
    $types = array('jpg' => IMAGETYPE_JPEG, 'jpeg' => IMAGETYPE_JPEG, 'png' => IMAGETYPE_PNG,
        'webp' => IMAGETYPE_WEBP, 'gif' => IMAGETYPE_GIF);
    $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
    if (!$size || $size[0] < 1 || $size[1] < 1 || $size[0] * $size[1] > 40000000 || !in_array($size[2], $types, true)) {
        return false;
    }
    if ($decode) {
        $image = @imagecreatefromstring(file_get_contents($path));
        if ($image === false) {
            return false;
        }
        imagedestroy($image);
    }
    return true;
}

function game_image_aliases(): array
{
    static $aliases;
    if ($aliases === null) {
        $aliases = json_decode(file_get_contents(__DIR__ . '/../images/game_image_aliases.json'), true);
    }
    return is_array($aliases) ? $aliases : array();
}
