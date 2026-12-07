<?php
/**
 * Client-side error logging endpoint
 * Logs JavaScript errors from the cart page for debugging
 */

// Ensure all errors are logged, not displayed
ini_set('display_errors', '0');
error_reporting(E_ALL);
require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../includes/abuse_protection.php';

header('Content-Type: application/json');

// Setup logging
$logDir = __DIR__ . '/../logs';
@mkdir($logDir, 0755, true);
$logFile = $logDir . '/client_errors.log';
$db = billing_get_db();
if (!$db || !billing_rate_allowed($db, (string)$table_prefix, 'client_error', billing_client_ip(), 30, 3600)) {
    http_response_code(429); echo json_encode(['status' => 'rate_limited']); exit;
}

function log_client_error($data) {
    global $logFile;
    $timestamp = date('Y-m-d H:i:s');
    $entry = "[$timestamp] CLIENT ERROR\n";
    $entry .= "IP: " . ($_SERVER['REMOTE_ADDR'] ?? 'UNKNOWN') . "\n";
    $entry .= "User Agent: " . ($_SERVER['HTTP_USER_AGENT'] ?? 'UNKNOWN') . "\n";
    if (is_array($data) || is_object($data)) {
        $entry .= print_r($data, true);
    } else {
        $entry .= (string)$data;
    }
    $entry .= "\n" . str_repeat('-', 80) . "\n";
    if (file_exists($logFile) && filesize($logFile) >= 5242880) { @rename($logFile, $logFile . '.1'); }
    @file_put_contents($logFile, substr($entry, 0, 2048), FILE_APPEND | LOCK_EX);
}

// Read and parse input
$rawInput = substr((string)file_get_contents('php://input'), 0, 2048);
$data = json_decode($rawInput, true);

if ($data) {
    log_client_error($data);
    echo json_encode(['status' => 'logged']);
} else {
    log_client_error(['raw_input' => $rawInput, 'error' => 'Invalid JSON']);
    echo json_encode(['status' => 'error', 'message' => 'Invalid JSON']);
}
?>
