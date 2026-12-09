<?php require_once __DIR__ . '/includes/storefront_host.php'; billing_require_storefront_host(); ?>
<?php require_once __DIR__ . '/includes/brand.php'; ?>
<?php
// Start a separate session for the website
session_name("gameserverpanel_web");
session_start();

// Include database configuration
require_once(__DIR__ . '/bootstrap.php');
require_once(__DIR__ . '/includes/abuse_protection.php');

// Variables from config.inc.php (helps IDEs understand scope)
/** @var string $db_host Database host */
/** @var string $db_user Database user */
/** @var string $db_pass Database password */
/** @var string $db_name Database name */
/** @var string $table_prefix Table prefix for database tables */

// Logger function
function logger($logtext){
    file_put_contents(__DIR__ . "/logfile.txt", $logtext . PHP_EOL, FILE_APPEND);
}

$message = '';
$error = '';

// Create database connection. Public rendering must remain nonfatal when missing.
$db = billing_get_db();
if (!$db) {
    $error = 'Password reset is temporarily unavailable because the storefront database is not configured in this environment.';
}

// Process password reset request
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['request_reset'])) {
    $identifier = trim($_POST['identifier'] ?? '');

    if (!$db) {
        $error = 'Password reset is temporarily unavailable because the storefront database is not configured in this environment.';
    } elseif (empty($identifier)) {
        $error = 'Please enter your username or email address.';
    } elseif (!billing_rate_allowed($db, (string)$table_prefix, 'reset_ip', billing_client_ip(), 5, 3600)
        || !billing_rate_allowed($db, (string)$table_prefix, 'reset_id', strtolower($identifier), 3, 3600)) {
        $error = 'Too many reset requests. Please wait an hour and try again.';
    } elseif (!billing_turnstile_passes($db, (string)$table_prefix)) {
        $error = 'Please complete the check below the form and try again.';
    } else {
        // Sanitize input
        $identifier = mysqli_real_escape_string($db, $identifier);

        // Check if it's an email or username
        $query = "SELECT user_id, users_login, users_email FROM {$table_prefix}users
                  WHERE users_login = '$identifier' OR users_email = '$identifier' LIMIT 1";
        $result = mysqli_query($db, $query);

        if ($result && mysqli_num_rows($result) === 1) {
            $user = mysqli_fetch_assoc($result);

            // Generate reset token
            $token = bin2hex(random_bytes(32));
            $expires = date('Y-m-d H:i:s', strtotime('+1 hour'));

            // Check if password_reset_tokens table exists
            $table_check = mysqli_query($db, "SHOW TABLES LIKE '{$table_prefix}password_reset_tokens'");
            if (!$table_check || mysqli_num_rows($table_check) === 0) {
                // Create table if it doesn't exist
                $create_table = "CREATE TABLE IF NOT EXISTS {$table_prefix}password_reset_tokens (
                    id INT AUTO_INCREMENT PRIMARY KEY,
                    user_id INT NOT NULL,
                    token VARCHAR(64) NOT NULL,
                    expires DATETIME NOT NULL,
                    used TINYINT(1) DEFAULT 0,
                    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                    INDEX idx_token (token),
                    INDEX idx_user_id (user_id)
                )";
                mysqli_query($db, $create_table);
            }

            // Delete any existing tokens for this user
            $stmt = $db->prepare("DELETE FROM {$table_prefix}password_reset_tokens WHERE user_id = ?");
            $stmt->bind_param('i', $user['user_id']);
            $stmt->execute();
            $stmt->close();

            // Insert new token
            $stmt = $db->prepare("INSERT INTO {$table_prefix}password_reset_tokens (user_id, token, expires) VALUES (?, ?, ?)");
            $stmt->bind_param('iss', $user['user_id'], $token, $expires);
            $stmt->execute();
            $stmt->close();

            // Email the link through the panel's SMTP settings. The link is never shown on the page:
            // only the owner of the mailbox may reset the password.
            require_once __DIR__ . '/includes/mailer.php';
            $reset_link = billing_public_url('reset_password.php') . '?token=' . urlencode($token);
            $email_body = "Hello {$user['users_login']},\n\n"
                        . "You requested a password reset. Open the link below to choose a new password:\n\n"
                        . "{$reset_link}\n\n"
                        . "This link expires in 1 hour.\n\n"
                        . "If you did not request this, ignore this email; your password stays the same.";
            $email_sent = billing_send_mail((string)$user['users_email'], 'Password reset request', $email_body);
            logger("Password reset requested for user: {$user['users_login']} (email sent: " . ($email_sent ? 'yes' : 'no') . ")");
            $message = "If an account exists with that username or email, password reset instructions have been sent.";
        } else {
            // For security, don't reveal if user exists or not
            $message = "If an account exists with that username or email, password reset instructions have been sent.";
            logger("Password reset requested for unknown identifier: $identifier");
        }
    }
}

// The bot check is drawn from settings, so read it before the connection closes.
$turnstile_html = $db ? billing_turnstile_widget($db, (string)$table_prefix) : '';
billing_maybe_close_db($db);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Forgot Password - <?php echo billing_brand_e('name'); ?></title>
<?php include(__DIR__ . '/includes/theme_head.php'); ?>
</head>
<body>
    <?php include(__DIR__ . '/includes/top.php'); ?>
    <?php include(__DIR__ . '/includes/menu.php'); ?>
    <div class="content">
    <div class="reset-container">
        <div class="reset-header">
            <h1>Forgot Password</h1>
            <p>Enter your username or email to reset your password</p>
        </div>

        <?php if (!empty($error)): ?>
            <div class="alert alert-error"><?php echo htmlspecialchars($error); ?></div>
        <?php endif; ?>

        <?php if (!empty($message)): ?>
            <div class="alert alert-success"><?php echo $message; ?></div>
        <?php endif; ?>

        <form method="POST" action="<?php echo htmlspecialchars(billing_url('forgot_password.php'), ENT_QUOTES, 'UTF-8'); ?>">
            <div class="form-group">
                <label for="identifier">Username or Email</label>
                <input type="text" id="identifier" name="identifier" required autofocus>
            </div>

            <?php echo $turnstile_html; ?>
            <button type="submit" name="request_reset" class="btn-submit">Request Password Reset</button>
        </form>

        <div class="footer-links">
            <a href="<?php echo htmlspecialchars(billing_url('login.php'), ENT_QUOTES, 'UTF-8'); ?>">Back to Login</a> |
            <a href="<?php echo htmlspecialchars(billing_url('index.php'), ENT_QUOTES, 'UTF-8'); ?>">Home</a>
        </div>
    </div>
    </div>
<?php include(__DIR__ . '/includes/footer.php'); ?>
</body>
</html>
