<?php
// The contact details live on the Support page only. This address stays so old links and bookmarks keep working.
require_once __DIR__ . '/billing_bootstrap.php';
header('Location: ' . billing_url('support.php') . '#contact', true, 301);
exit;
