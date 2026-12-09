<?php require_once __DIR__ . '/includes/storefront_host.php'; billing_require_storefront_host(); ?>
<?php require_once __DIR__ . '/includes/brand.php'; ?>
<?php
/* Confirms a new account's email (link from the sign-up email), or sends a new link to a signed-in account. */
session_name("gameserverpanel_web");
session_start();
require_once(__DIR__ . '/bootstrap.php');
require_once(__DIR__ . '/includes/account_verification.php');

$db = billing_get_db();
$prefix = (string)($table_prefix ?? '');
$message = '';
$error = '';
if (!$db) {
    $error = 'This page is temporarily unavailable.';
} elseif (isset($_GET['token'])) {
    $error = billing_verification_confirm($db, $prefix, (string)$_GET['token']) > 0 ? '' : 'This link is not valid or has expired. Sign in to ask for a new one.';
    $message = $error === '' ? 'Thank you, your email address is confirmed. You can now order servers.' : '';
} elseif (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && isset($_POST['resend'])) {
    $userId = (int)($_SESSION['website_user_id'] ?? 0);
    if ($userId <= 0) {
        $error = 'Please sign in first.';
    } elseif (!billing_rate_allowed($db, $prefix, 'verify_resend', (string)$userId, 3, 3600)) {
        $error = 'We already sent several links in the last hour. Please check your inbox and spam folder.';
    } else {
        $stmt = $db->prepare("SELECT users_login, users_email, COALESCE(users_email_verified, 1) AS verified FROM `{$prefix}users` WHERE user_id = ?");
        $stmt->bind_param('i', $userId);
        $stmt->execute();
        $user = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$user || (int)$user['verified'] === 1) {
            $message = 'Your email address is already confirmed.';
        } elseif (billing_verification_send($db, $prefix, $userId, (string)$user['users_email'], (string)$user['users_login']) === 'sent') {
            $message = 'A new confirmation link is on its way to ' . $user['users_email'] . '.';
        } else {
            $error = 'The email could not be sent. Please try again later or contact support.';
        }
    }
}
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Confirm email - <?php echo billing_brand_e('name'); ?></title>
<?php include(__DIR__ . '/includes/theme_head.php'); ?>
</head>
<body>
<?php include(__DIR__ . '/includes/top.php'); include(__DIR__ . '/includes/menu.php'); ?>
<main class="container-wide pad-40">
  <h1>Confirm your email</h1>
  <section class="panel">
    <?php if ($message !== '') echo '<div class="alert alert-success">' . htmlspecialchars($message, ENT_QUOTES, 'UTF-8') . '</div>'; ?>
    <?php if ($error !== '') echo '<div class="alert alert-error">' . htmlspecialchars($error, ENT_QUOTES, 'UTF-8') . '</div>'; ?>
    <?php if (!empty($_SESSION['website_user_id'])): ?>
    <form method="post" action="<?php echo htmlspecialchars(billing_url('verify_email.php'), ENT_QUOTES, 'UTF-8'); ?>">
      <button type="submit" name="resend" value="1" class="gsw-btn">Send me a new confirmation link</button>
    </form>
    <?php endif; ?>
  </section>
</main>
<?php include(__DIR__ . '/includes/footer.php'); ?>
</body>
</html>
