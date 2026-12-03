<?php
// Catalog > Extras: what a customer can buy besides a game server, in one tab with two views.
// "One-time options" are the ticks on the order page (and the months discount); "Services" are the other
// things sold, such as custom development, with their requests. Each view is the page it always was.
$extrasView = ((string)($_GET['s'] ?? '') === 'services') ? 'services' : 'options';
$extrasLink = function (string $key): string {
    return 'home.php?m=billing&amp;p=billing&amp;s=' . rawurlencode($key);
};
?>
<h2>Extras</h2>
<p class="muted">
  <?php if ($extrasView === 'options'): ?>
    <strong>One-time options</strong> | <a href="<?php echo $extrasLink('services'); ?>">Services</a>
  <?php else: ?>
    <a href="<?php echo $extrasLink('order_options'); ?>">One-time options</a> | <strong>Services</strong>
  <?php endif; ?>
</p>
<?php
include __DIR__ . '/' . ($extrasView === 'services' ? 'admin_services.php' : 'admin_order_options.php');
