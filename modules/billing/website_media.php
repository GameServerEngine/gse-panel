<?php
// Public route for storefront images. It serves only two things:
//   ?f=<stored name>   an uploaded image (the name must match the pattern this module creates)
//   ?d=<slot id>       the bundled placeholder for a known image slot
// Nothing here accepts a path, lists a folder or shows where files are kept.
require_once(__DIR__ . '/includes/website_media.php');

/** Send the file with safe headers and stop. */
function billing_media_send(string $file, string $mime): void
{
    header('Content-Type: ' . $mime);
    header('X-Content-Type-Options: nosniff');
    header('Content-Length: ' . filesize($file));
    header('Cache-Control: public, max-age=86400');
    readfile($file);
    exit;
}

function billing_media_not_found(): void
{
    http_response_code(404);
    header('Content-Type: text/plain');
    echo 'Not found';
    exit;
}

$stored = (string)($_GET['f'] ?? '');
$slot = (string)($_GET['d'] ?? '');

if ($stored !== '' && billing_media_stored_name_ok($stored)) {
    $file = billing_media_dir() . '/' . $stored;
    $mimes = array('jpg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp', 'avif' => 'image/avif');
    if (is_file($file)) {
        billing_media_send($file, $mimes[pathinfo($stored, PATHINFO_EXTENSION)]);
    }
} elseif ($slot !== '' && isset(billing_media_slots()[$slot])) {
    // The bundled tactical art is trusted repository content, never an uploaded SVG.
    if ($slot === 'hero_background' || $slot === 'hero_mobile') {
        $art = __DIR__ . '/images/brand/gse-hero-tactical.svg';
        if (is_file($art)) {
            billing_media_send($art, 'image/svg+xml');
        }
    }
    $file = billing_media_defaults_dir() . '/placeholder-' . $slot . '.webp';
    if (is_file($file)) {
        billing_media_send($file, 'image/webp');
    }
}
billing_media_not_found();
