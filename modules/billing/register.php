<?php require_once __DIR__ . '/includes/brand.php'; ?>
<?php
session_name("gameserverpanel_web");
session_start();
require_once(__DIR__ . '/bootstrap.php');

require_once(__DIR__ . '/includes/abuse_protection.php');
require_once(__DIR__ . '/includes/account_verification.php');

$db = @mysqli_connect($db_host, $db_user, $db_pass, $db_name, isset($db_port) ? (int)$db_port : null);
$prefix = (string)($table_prefix ?? '');
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $username = trim((string)($_POST['username'] ?? ''));
    $password = (string)($_POST['password'] ?? '');
    $email = trim((string)($_POST['email'] ?? ''));
    if (!$db) {
        $error = 'Registration is temporarily unavailable because the storefront database is not configured.';
    } elseif (!billing_rate_allowed($db, $prefix, 'register_ip', billing_client_ip(), 3, 3600)) {
        $error = 'Too many accounts were created from your network in the last hour. Please try again later.';
    } elseif (!billing_turnstile_passes($db, $prefix)) {
        $error = 'Please complete the check below the form and try again.';
    } elseif ($username === '' || $password === '' || $email === '') {
        $error = 'All fields are required.';
    } elseif (!preg_match('/^[A-Za-z0-9_.-]{3,32}$/', $username)) {
        $error = 'Usernames are 3 to 32 letters, digits, dots, dashes or underscores.';
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $error = 'Please enter a valid email address.';
    } elseif (strlen($password) < 8) {
        $error = 'Please use a password of at least 8 characters.';
    } else {
        $md5pw = md5($password);
        $modern = password_hash($password, PASSWORD_DEFAULT);
        $res = $db->query("SHOW COLUMNS FROM {$prefix}users LIKE 'users_pass_hash'");
        $has_shadow = $res && $res->num_rows > 0;
        if ($has_shadow) {
            $stmt = $db->prepare("INSERT INTO {$prefix}users (users_login, users_passwd, users_pass_hash, users_email, users_role) VALUES (?, ?, ?, ?, 'user')");
            $stmt->bind_param('ssss', $username, $md5pw, $modern, $email);
        } else {
            $stmt = $db->prepare("INSERT INTO {$prefix}users (users_login, users_passwd, users_email, users_role) VALUES (?, ?, ?, 'user')");
            $stmt->bind_param('sss', $username, $md5pw, $email);
        }
        if ($stmt && $stmt->execute()) {
            $newUserId = (int)$stmt->insert_id;
            $verify = billing_verification_start($db, $prefix, $newUserId, $email, $username);
            header('Location: ' . billing_url('login.php') . '?registered=' . ($verify === 'sent' ? 'verify' : '1'));
            exit;
        }
        $error = 'Could not create the account. That username may already be taken.';
    }
}
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Register - <?php echo billing_brand_e('name'); ?></title>
  <link rel="icon" type="image/png" sizes="32x32" href="<?php echo htmlspecialchars(billing_url('images/brand/favicon-32x32.png'), ENT_QUOTES, 'UTF-8'); ?>">
<?php include(__DIR__ . '/includes/theme_head.php'); ?>
</head>
<body>
<?php include(__DIR__ . '/includes/top.php'); include(__DIR__ . '/includes/menu.php'); ?>
<main class="container-wide pad-40">
  <p class="gsw-section-eyebrow">Create Account</p>
  <h1>Register</h1>
  <p>Create a <?php echo billing_brand_e('name'); ?> account to order servers, manage invoices, and access the control panel workflow.</p>

  <section class="panel">
    <?php if (!empty($error)) echo '<div class="alert alert-error">'.htmlspecialchars($error, ENT_QUOTES, 'UTF-8').'</div>'; ?>
    <form method="post" action="<?php echo htmlspecialchars(billing_url('register.php'), ENT_QUOTES, 'UTF-8'); ?>">
      <div class="form-group">
        <label for="username">Username</label>
        <input type="text" id="username" name="username" required>
      </div>
      <div class="form-group">
        <label for="email">Email</label>
        <input type="email" id="email" name="email" required>
      </div>
      <div class="form-group">
        <label for="password">Password</label>
        <input type="password" id="password" name="password" required>
      </div>
      <?php echo $db ? billing_turnstile_widget($db, $prefix) : ''; ?>
      <button type="submit" class="gsw-btn">Register</button>
    </form>
  </section>
</main>
<?php include(__DIR__ . '/includes/footer.php'); ?>
</body>
</html>
