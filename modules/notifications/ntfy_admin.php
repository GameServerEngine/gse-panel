<?php
// Admin side of ntfy push notifications: the enable switch, the internal publish address, the public read
// address, the publish token, the admin Blue/Yellow/Red read tokens and the connection check.
// The ntfy server itself is set up by scripts/install-ntfy.sh, run by hand as root (see docs/NTFY.md).
require_once __DIR__ . '/ntfy_helpers.php';
require_once __DIR__ . '/ntfy_accounts.php';

function ntfy_admin_setting($db, $key)
{
    $rows = $db->resultQuery("SELECT value FROM `DB_PREFIXsettings` WHERE setting = '" . $db->real_escape_string($key) . "' LIMIT 1");
    return (is_array($rows) && isset($rows[0]['value'])) ? (string)$rows[0]['value'] : '';
}

function ntfy_admin_save_setting($db, $key, $value)
{
    $k = $db->real_escape_string($key);
    $v = $db->real_escape_string($value);
    return $db->query("INSERT INTO `DB_PREFIXsettings` (setting, value) VALUES ('$k', '$v') ON DUPLICATE KEY UPDATE value = '$v'");
}

function ntfy_admin_base_url($raw)
{
    return rtrim(trim((string)$raw), '/');
}

// Checks the ntfy health endpoint. Returns array(bool running, string message).
function ntfy_admin_health($baseUrl)
{
    if ($baseUrl === '') {
        return array(false, 'No publish address is set yet.');
    }
    $ch = curl_init($baseUrl . '/v1/health');
    curl_setopt_array($ch, array(
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 3,
        CURLOPT_TIMEOUT => 5,
    ));
    $body = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    if ($body === false) {
        return array(false, 'Nothing answers at ' . $baseUrl . ($err !== '' ? ' (' . $err . ')' : '') . '.');
    }
    if ($code === 200 && strpos((string)$body, '"healthy":true') !== false) {
        return array(true, 'ntfy is running at ' . $baseUrl . '.');
    }
    return array(false, 'Something answers at ' . $baseUrl . ' but it is not ntfy (HTTP ' . $code . ').');
}

// Returns a clean http(s) address without a trailing slash, or '' when the text is not an address.
function ntfy_admin_clean_url($raw)
{
    $url = rtrim(trim((string)$raw), '/');
    $scheme = strtolower((string)parse_url($url, PHP_URL_SCHEME));
    if (filter_var($url, FILTER_VALIDATE_URL) === false || ($scheme !== 'http' && $scheme !== 'https')) {
        return '';
    }
    return $url;
}

// The publish address must stay inside the machine or the VPN (10.255.0.0/24), because the publish token
// travels to it in plain HTTP. Returns a warning text, or '' when the address is fine.
function ntfy_admin_address_warning($url)
{
    $host = strtolower(trim((string)parse_url($url, PHP_URL_HOST), '[]'));
    if ($host === '') {
        return '';
    }
    $is_local = ($host === 'localhost' || $host === '::1' || strpos($host, '127.') === 0);
    $ip = ip2long($host);
    $is_vpn = ($ip !== false && ($ip & 0xFFFFFF00) === (ip2long('10.255.0.0') & 0xFFFFFF00));
    if ($is_local || $is_vpn) {
        return '';
    }
    return 'The publish address ' . $host . ' is not localhost and not in the VPN (10.255.0.0/24). The publish token would travel over an open network. Use http://127.0.0.1:2586 or a VPN address.';
}

// Shows a stored token without giving it away: only the last 4 characters.
function ntfy_admin_mask_token($token)
{
    return $token === '' ? 'not set' : '...' . substr($token, -4);
}

// Saves the settings form. A blank publish token field keeps the token that is already saved.
function ntfy_admin_save_settings($db, $post)
{
    $publish = ntfy_admin_clean_url($post['ntfy_publish_url'] ?? '');
    $public = ntfy_admin_clean_url($post['ntfy_public_url'] ?? '');
    if (trim((string)($post['ntfy_publish_url'] ?? '')) !== '' && $publish === '') {
        return array(array(false, 'The publish address must look like http://127.0.0.1:2586.'));
    }
    if (trim((string)($post['ntfy_public_url'] ?? '')) !== '' && $public === '') {
        return array(array(false, 'The public read address must look like https://ntfy.example.com.'));
    }
    ntfy_admin_save_setting($db, 'ntfy_base_url', $publish);
    ntfy_admin_save_setting($db, 'ntfy_public_url', $public);
    $token = trim((string)($post['ntfy_publish_token'] ?? ''));
    if ($token !== '') {
        ntfy_admin_save_setting($db, 'ntfy_publish_token', $token);
    }
    $enabled = isset($post['ntfy_enabled']);
    ntfy_admin_save_setting($db, 'ntfy_enabled', $enabled ? '1' : '0');
    $messages = array(array(true, 'Saved. ntfy messages are ' . ($enabled ? 'on.' : 'off. Notices stay in the panel only.')));
    $warning = ntfy_admin_address_warning($publish);
    if ($warning !== '') {
        $messages[] = array(false, $warning);
    }
    return $messages;
}

// Publishes one test message to the admin Blue topic with the publish token. Returns array(bool ok, text).
// $post is the HTTP sender, a parameter so tests need no network; it returns the HTTP status (0 = no answer).
function ntfy_admin_check_connection($db, $post = 'ntfy_http_post')
{
    $config = ntfy_settings($db);
    if (!$config['enabled']) {
        return array(false, 'ntfy is off or has no publish address, so nothing can be tested.');
    }
    $text = 'Test from the panel at ' . date('Y-m-d H:i:s') . '. If you can read this, publishing works.';
    $request = ntfy_build_request($config['publish_url'], ntfy_admin_topic('blue'), 'GSE test message', $text, 'low', array('white_check_mark'), $config['publish_token']);
    $status = call_user_func($post, $request);
    if ($status >= 200 && $status < 300) {
        return array(true, 'The test message was accepted by ntfy. If you are subscribed to the Blue level, it shows up now.');
    }
    if ($status === 401 || $status === 403) {
        return array(false, 'ntfy answered HTTP ' . $status . ': the publish token is missing or wrong, or it has no write access to ' . ntfy_admin_topic('blue') . '.');
    }
    if ($status === 0) {
        return array(false, 'Nothing answered at ' . $config['publish_url'] . '. Check that ntfy is running and the publish address is right.');
    }
    return array(false, 'ntfy answered HTTP ' . $status . '.');
}

// Called when an admin sends a notification: pushes it to each recipient's own topic. Does nothing when
// ntfy is off (ntfy_settings knows) or there are no recipients.
function ntfy_admin_publish_notice($db, $subject, $message, array $user_ids = array())
{
    if (empty($user_ids)) {
        return false;
    }
    $title = trim(strip_tags((string)$subject));
    $text = trim(html_entity_decode(strip_tags((string)$message), ENT_QUOTES, 'UTF-8'));
    if ($title === '') {
        $title = 'Notice';
    }
    $results = ntfy_push_to_users($db, $user_ids, $title, $text, 'blue', array(), 'ntfy_send_request', 'default');
    return !empty($results['users']) && count(array_filter($results['users'])) === count($results['users']);
}

// Handles the forms on the page. Returns array of messages to show.
function ntfy_admin_handle_post($db)
{
    if (!isset($_SESSION['ntfy_csrf']) || !hash_equals((string)$_SESSION['ntfy_csrf'], (string)($_POST['ntfy_csrf'] ?? ''))) {
        return array(array(false, 'The page expired. Reload it and try again.'));
    }
    $action = (string)($_POST['ntfy_action'] ?? '');
    if ($action === 'save_ntfy') {
        return ntfy_admin_save_settings($db, $_POST);
    }
    if ($action === 'make_admin_token') {
        return array(ntfy_admin_make_token($db, (string)($_POST['ntfy_level'] ?? ''), 'ntfy_admin_save_setting'));
    }
    if ($action === 'check_connection') {
        return array(ntfy_admin_check_connection($db));
    }
    return array();
}

function ntfy_admin_hidden_fields($csrf, $action)
{
    return '<input type="hidden" name="ntfy_csrf" value="' . htmlspecialchars($csrf, ENT_QUOTES) . '">'
        . '<input type="hidden" name="ntfy_action" value="' . htmlspecialchars($action, ENT_QUOTES) . '">';
}

// The subscribe cell of one level: links when a token exists.
function ntfy_admin_level_links($db, $level, $public_url)
{
    $token = ntfy_admin_setting($db, 'ntfy_admin_token_' . $level);
    if ($token === '') {
        return '<span class="muted">no token yet</span>';
    }
    if ($public_url === '') {
        return '<span class="muted">set the public read address to see the links</span>';
    }
    $info = ntfy_subscribe_info($public_url, ntfy_admin_topic($level), 'gse-admin-' . $level, $token, ntfy_admin_setting($db, 'ntfy_admin_pass_' . $level));
    return '<a href="' . htmlspecialchars($info['stream_url'], ENT_QUOTES) . '" target="_blank" rel="noopener">Stream link</a>'
        . '<br>App: server <code>' . htmlspecialchars($info['server'], ENT_QUOTES) . '</code>, user <code>' . htmlspecialchars($info['account'], ENT_QUOTES)
        . '</code>, password <code>' . htmlspecialchars($info['password'], ENT_QUOTES) . '</code>, topic <code>' . htmlspecialchars(ntfy_admin_topic($level), ENT_QUOTES) . '</code>';
}

// One row per admin level: the topic, the subscribe links and the create/rotate button.
function ntfy_admin_level_row($db, $csrf, $level, $public_url)
{
    $names = array('blue' => 'Blue: information', 'yellow' => 'Yellow: warnings', 'red' => 'Red: problems');
    $has_token = ntfy_admin_setting($db, 'ntfy_admin_token_' . $level) !== '';
    $confirm = $has_token ? ' onclick="return confirm(\'Make a new token? The old one stops working.\');"' : '';
    $button = '<form method="post" action="?m=notifications" style="display:inline;">' . ntfy_admin_hidden_fields($csrf, 'make_admin_token')
        . '<input type="hidden" name="ntfy_level" value="' . $level . '">'
        . '<button type="submit"' . $confirm . '>' . ($has_token ? 'Rotate token' : 'Create token') . '</button></form>';
    return '<tr><td>' . $names[$level] . '</td><td>' . htmlspecialchars(ntfy_admin_topic($level), ENT_QUOTES) . '</td>'
        . '<td>' . ntfy_admin_level_links($db, $level, $public_url) . '</td><td>' . $button . '</td></tr>';
}

function ntfy_admin_render($db)
{
    if (empty($_SESSION['ntfy_csrf'])) {
        $_SESSION['ntfy_csrf'] = bin2hex(random_bytes(16));
    }
    $csrf = $_SESSION['ntfy_csrf'];
    $config = ntfy_settings($db);
    $enabled = ntfy_admin_setting($db, 'ntfy_enabled') === '1';
    $publish_url = ntfy_admin_base_url(ntfy_admin_setting($db, 'ntfy_base_url'));
    $public_url = ntfy_admin_base_url(ntfy_admin_setting($db, 'ntfy_public_url'));
    list($running, $statusText) = ntfy_admin_health($publish_url);
    $warning = ntfy_admin_address_warning($publish_url);

    echo '<div id="ntfy_admin" style="margin:0 0 18px 0;">';
    echo '<h3>Push notifications (ntfy, optional)</h3>';
    echo '<p>Without ntfy every notice still shows in the panel. ntfy only adds phone and browser alerts.</p>';
    echo '<p>' . ($running ? '<b>Running.</b> ' : '<b>Not running.</b> ') . htmlspecialchars($statusText, ENT_QUOTES) . '<br>';
    echo 'Messages: <b>' . ($enabled ? 'on' : 'off') . '</b></p>';
    if ($warning !== '') {
        echo '<p style="color:#b00;"><b>Warning:</b> ' . htmlspecialchars($warning, ENT_QUOTES) . '</p>';
    }

    echo '<form method="post" action="?m=notifications">' . ntfy_admin_hidden_fields($csrf, 'save_ntfy');
    echo '<p><label><input type="checkbox" name="ntfy_enabled" value="1"' . ($enabled ? ' checked' : '') . '> Enable ntfy messages</label></p>';
    echo '<p>Internal publish address (the panel posts here): <input type="text" name="ntfy_publish_url" value="' . htmlspecialchars($publish_url, ENT_QUOTES) . '" size="34" placeholder="http://127.0.0.1:2586"></p>';
    echo '<p>Public read address (customers are given this): <input type="text" name="ntfy_public_url" value="' . htmlspecialchars($public_url, ENT_QUOTES) . '" size="34" placeholder="https://ntfy.gameserverengine.com"></p>';
    echo '<p>Publish token: <input type="password" name="ntfy_publish_token" value="" size="34" autocomplete="off" placeholder="leave empty to keep the saved one"> saved: <code>' . htmlspecialchars(ntfy_admin_mask_token($config['publish_token']), ENT_QUOTES) . '</code></p>';
    echo '<button type="submit">Save</button></form>';

    echo '<form method="post" action="?m=notifications" style="margin-top:10px;">' . ntfy_admin_hidden_fields($csrf, 'check_connection');
    echo '<button type="submit">Check connection</button> <span class="muted">Publishes a test message to the Blue admin topic.</span></form>';

    echo '<h4 style="margin-top:14px;">Admin levels</h4>';
    echo '<p>Subscribe to one or more levels. Each level has its own read-only token and app login. Yellow and red events also go here.</p>';
    echo '<table><thead><tr><th>Level</th><th>Topic</th><th>Subscribe</th><th></th></tr></thead><tbody>';
    foreach (ntfy_admin_levels() as $level) {
        echo ntfy_admin_level_row($db, $csrf, $level, $public_url);
    }
    echo '</tbody></table>';
    echo '</div>';
}
