<?php require_once __DIR__ . '/includes/storefront_host.php'; billing_require_storefront_host(); ?>
<?php require_once __DIR__ . '/includes/brand.php'; ?>
<?php
// Start a separate session for the website (not the panel session)
session_name("gameserverpanel_web");
session_start();

// Use billing_url helper for portable path-safe redirects.

// Include billing bootstrap (loads database configuration)
require_once(__DIR__ . '/bootstrap.php');
require_once(__DIR__ . '/includes/log.php');
require_once(__DIR__ . '/includes/abuse_protection.php');
require_once(__DIR__ . '/../../includes/password.php');
require_once(__DIR__ . '/../../includes/user_roles.php');
require_once(__DIR__ . '/includes/vip.php');

// Variables from config.inc.php (helps IDEs understand scope)
/** @var string $db_host Database host */
/** @var string $db_user Database user */
/** @var string $db_pass Database password */
/** @var string $db_name Database name */
/** @var string $table_prefix Table prefix for database tables */

$SITE_ROOT_PATH = rtrim(billing_base_path(), '/');

// Strict sanitizer that returns an absolute path under $SITE_ROOT_PATH or empty string on invalid
$sanitize_return_path = function($p) use ($SITE_ROOT_PATH) {
    $p = trim((string)$p);
    if ($p === '') return '';
    // disallow absolute URLs or protocol-relative paths
    if (preg_match('#^(https?:)?//#i', $p)) return '';
    if (strpos($p, "\n") !== false || strpos($p, "\r") !== false) return '';
    // Reject path traversal
    if (strpos($p, '..') !== false) return '';
    // Normalize: if it starts with '/', treat as absolute path and ensure it's under SITE_ROOT_PATH
    if (substr($p,0,1) === '/') {
        // simple character whitelist
        if (!preg_match('#^/[A-Za-z0-9_./?&=%:\-]+$#', $p)) return '';
        // Disallow entry to 'dashboard' (panel area) explicitly
        if (stripos($p, '/dashboard') !== false) return '';
        return billing_url(ltrim($p, '/'));
    }
    // Relative path: restrict characters and build absolute under site root
    if (!preg_match('#^[A-Za-z0-9_./?&=%:\-]+$#', $p)) return '';
    // Disallow references to panel dashboard
    if (stripos($p, 'dashboard') !== false) return '';
    return billing_url($p);
};

// Initialize messages before attempting a degraded-mode DB connection.
$error_message = '';
$success_message = '';
$debug_messages = [];

// Create database connection. Public rendering must remain nonfatal when missing.
$db = billing_get_db();
if (!$db) {
    $error_message = 'Login is temporarily unavailable because the storefront database is not configured in this environment.';
}

// Logger function
function logger($logtext){
    file_put_contents(__DIR__ . "/logfile.txt", $logtext . PHP_EOL, FILE_APPEND);
}

if (isset($_GET['registered'])) {
    $success_message = $_GET['registered'] === 'verify'
        ? 'Your account is ready. We sent you an email: open its link to confirm your address before ordering.'
        : 'Your account is ready. You can sign in now.';
}

// If user already has a website session, redirect to index.php (no return_to)
if (isset($_SESSION['website_user_id']) && !empty($_SESSION['website_user_id'])) {
    header('Location: ' . billing_url('index.php'));
    exit();
}

// Process login form submission: simplified for debugging
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $username = trim($_POST['ulogin'] ?? '');
    $password = $_POST['upassword'] ?? '';
    if (!$db) {
        $error_message = 'Login is temporarily unavailable because the storefront database is not configured in this environment.';
    } elseif ($username === '' || $password === '') {
        $error_message = 'Please enter both a username and password.';
        site_log_warn('login_failed_missing_fields', ['ip'=>$_SERVER['REMOTE_ADDR'] ?? '', 'script'=>$_SERVER['SCRIPT_NAME'] ?? '']);
        $debug_messages[] = 'missing username or password';
    } elseif (billing_rate_count($db, (string)$table_prefix, 'login_fail', billing_client_ip() . '|' . strtolower($username), 900) >= 5) {
        // Five wrong passwords for this name from this address in the current 15 minutes: wait.
        $error_message = 'Too many failed sign-ins. Please wait 15 minutes and try again, or reset your password.';
        site_log_warn('login_throttled', ['username'=>$username, 'ip'=>$_SERVER['REMOTE_ADDR'] ?? '']);
    } elseif (!billing_turnstile_passes($db, (string)$table_prefix)) {
        $error_message = 'Please complete the check below the form and try again.';
    } else {
        $safe = mysqli_real_escape_string($db, $username);
        $sql = "SELECT * FROM {$table_prefix}users WHERE users_login = '$safe' LIMIT 1";
        $res = mysqli_query($db, $sql);
        if ($res && mysqli_num_rows($res) === 1) {
            $row = mysqli_fetch_assoc($res);
            $userId = intval($row['user_id']);
            $stored = (string)($row['users_passwd'] ?? '');
            $authOk = panel_password_verify($password, $stored);
            if ($authOk) {
                // Old MD5 passwords become a modern hash on this sign-in; the session keeps the stored value.
                $legacyHash = panel_password_upgrade($db, (string)$table_prefix, $userId, $password, $stored);
                session_regenerate_id(true);
                $_SESSION['user_id'] = $userId;
                $_SESSION['users_login'] = $row['users_login'] ?? $username;
                $_SESSION['users_passwd'] = $legacyHash;
                // A long-time owner becomes a VIP on sign-in; VIP acts as 'user' everywhere outside the order limits.
                billing_promote_vip_safely($db, (string)$table_prefix, $userId);
                $_SESSION['users_role'] = panel_session_role($row['users_role'] ?? 'user');
                $_SESSION['users_lang'] = $row['users_lang'] ?? '';
                $_SESSION['users_theme'] = $row['users_theme'] ?? '';
                $_SESSION['website_user_id'] = $userId;
                $_SESSION['website_username'] = $row['users_login'] ?? $username;
                $_SESSION['website_user_role'] = panel_session_role($row['users_role'] ?? '');
                $_SESSION['website_login_time'] = time();
                require_once(__DIR__ . '/includes/panel_bridge.php');
                $panelCtx = billing_panel_bootstrap();
                if ($panelCtx && isset($panelCtx['db']) && $panelCtx['db'] instanceof Database) {
                    $_SESSION['users_api_key'] = $panelCtx['db']->getApiToken($userId);
                } else {
                    $_SESSION['users_api_key'] = $_SESSION['users_api_key'] ?? '';
                }
                site_log_info('login_success', ['username'=>$username, 'ip'=>$_SERVER['REMOTE_ADDR'] ?? '']);
                $returnToParam = $_POST['return_to'] ?? '';
                $destination = $sanitize_return_path($returnToParam);
                if ($destination === '') {
                    $destination = billing_url('index.php');
                }
                header('Location: ' . $destination);
                exit();
            }
        }
        $error_message = 'Invalid username or password.';
        billing_rate_hit($db, (string)$table_prefix, 'login_fail', billing_client_ip() . '|' . strtolower($username), 900);
        site_log_warn('login_failed_invalid_credentials', ['username'=>$username, 'ip'=>$_SERVER['REMOTE_ADDR'] ?? '']);
    }
}

// Keep DB connection open for includes (menu.php may query the DB). The
// connection lifecycle is handled centrally; avoid closing here.
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Login - <?php echo billing_brand_e('name'); ?></title>
<?php include(__DIR__ . '/includes/theme_head.php'); ?>
</head>
<body>
    <?php include(__DIR__ . '/includes/top.php'); ?>
    <?php include(__DIR__ . '/includes/menu.php'); ?>
    <main class="content">
    <div class="login-container">
        <div class="login-header">
            <h1>Welcome Back</h1>
            <p>Sign in to your GameServers account</p>
        </div>

        <?php if (!empty($error_message)): ?>
            <div class="alert alert-error"><?php echo htmlspecialchars($error_message); ?></div>
        <?php endif; ?>

        <?php if (!empty($success_message)): ?>
            <div class="alert alert-success"><?php echo htmlspecialchars($success_message); ?></div>
        <?php endif; ?>


        <?php
        // Capture a return_to GET parameter so we can send users back after login
        $return_to_raw = $_GET['return_to'] ?? '';
        // ensure we don't break if not set; the sanitizer is defined above
        ?>
        <form method="POST" action="<?php echo htmlspecialchars(billing_url('login.php'), ENT_QUOTES, 'UTF-8'); ?>">
            <input type="hidden" name="return_to" value="<?php echo htmlspecialchars($return_to_raw); ?>">
            <div class="form-group">
                <label for="ulogin">Username</label>
                <input type="text" id="ulogin" name="ulogin" required autofocus>
            </div>

            <div class="form-group">
                <label for="upassword">Password</label>
                <input type="password" id="upassword" name="upassword" required>
            </div>

            <?php echo $db ? billing_turnstile_widget($db, (string)$table_prefix) : ''; ?>
            <button type="submit" name="login" class="btn-login">Sign In</button>
        </form>
        <div class="login-links">
            <a href="<?php echo htmlspecialchars(billing_url('register.php'), ENT_QUOTES, 'UTF-8'); ?>">Register</a>
            <span aria-hidden="true">|</span>
            <a href="<?php echo htmlspecialchars(billing_url('forgot_password.php'), ENT_QUOTES, 'UTF-8'); ?>">Forgot Password?</a>
        </div>

        <div class="divider">or</div>

        <div class="footer-links">
            <a href="<?php echo htmlspecialchars(billing_url('index.php'), ENT_QUOTES, 'UTF-8'); ?>">Back to Home</a> |
            <a href="../index.php">Panel Login</a>
        </div>
    </div>
    </main>
<?php include(__DIR__ . '/includes/footer.php'); ?>
</body>
</html>
