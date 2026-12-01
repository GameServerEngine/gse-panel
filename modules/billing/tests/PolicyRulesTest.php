<?php
/*
 * Refund and performance policy rules, snapshot and wording. No database, no network.
 * Run: php modules/billing/tests/PolicyRulesTest.php
 */
require_once __DIR__ . '/../includes/policies.php';

$failures = 0;
function pr_check(bool $ok, string $name): void
{
    global $failures;
    echo ($ok ? 'PASS: ' : 'FAIL: ') . $name . "\n";
    if (!$ok) {
        $failures++;
    }
}

$now = strtotime('2026-12-01 12:00:00');
$day = 86400;

// ---- presets exist, as the owner listed them
$refundLabels = array_column(policy_refund_presets(), 'label');
pr_check($refundLabels === array('No refunds', '7-day guarantee', '14-day guarantee', '30-day guarantee', 'Prorated refund', 'Manual administrator review'), 'six refund presets');
pr_check(array_values(policy_performance_presets()) === array('No guarantee', 'Manual review', 'Automatic compensation where measurable'), 'three performance presets');

// ---- defaults keep today's behaviour: prorated, 30 full days, approval needed, no performance promise
$default = policy_snapshot_build(policy_defaults(), $now);
pr_check($default['refund']['preset'] === 'prorated' && $default['refund']['full_days'] === 30 && $default['refund']['auto'] === 0, 'default refund is prorated, 30 days, no automatic payment');
pr_check($default['performance']['preset'] === 'none', 'default performance promises nothing');
$start = date('Y-m-d H:i:s', $now - 10 * $day);
$end = date('Y-m-d H:i:s', $now + 20 * $day);
$bought = date('Y-m-d H:i:s', $now - 10 * $day);
$quote = policy_refund_quote($default, 30.00, $start, $end, $bought, $now);
pr_check($quote['amount'] === RefundCalculator::calculate(30.00, $start, $end, $now, 30), 'default policy gives exactly what the old RefundCalculator gave (inside 30 days)');
pr_check($quote['amount'] === 30.0, 'inside the first 30 days the whole term is refunded');
$lateStart = date('Y-m-d H:i:s', $now - 40 * $day);
$lateEnd = date('Y-m-d H:i:s', $now + 20 * $day);
$late = policy_refund_quote($default, 60.00, $lateStart, $lateEnd, $lateStart, $now);
pr_check($late['amount'] === RefundCalculator::calculate(60.00, $lateStart, $lateEnd, $now, 30) && $late['amount'] === 20.0, 'after 30 days the unused third is refunded, as before');
pr_check(!policy_refund_is_automatic($default), 'default needs an administrator');

// ---- every refund preset
function pr_snapshot(string $preset, int $auto = 0, int $fullDays = 30): array
{
    return policy_snapshot_build(array('refund_preset' => $preset, 'refund_full_days' => $fullDays, 'refund_auto' => $auto), 0);
}
$q = policy_refund_quote(pr_snapshot('none'), 30.0, $start, $end, $bought, $now);
pr_check($q['amount'] === 0.0 && $q['how'] === 'rule', 'no refunds pays nothing');
$q = policy_refund_quote(pr_snapshot('manual'), 30.0, $start, $end, $bought, $now);
pr_check($q['how'] === 'review', 'manual preset leaves the amount to an administrator');
foreach (array(7, 14, 30) as $days) {
    $inside = date('Y-m-d H:i:s', $now - ($days - 1) * $day);
    $outside = date('Y-m-d H:i:s', $now - ($days + 1) * $day);
    $snap = pr_snapshot('guarantee_' . $days);
    pr_check(policy_refund_quote($snap, 30.0, $inside, $end, $inside, $now)['amount'] === 30.0, $days . '-day guarantee refunds in full inside the window');
    pr_check(policy_refund_quote($snap, 30.0, $outside, $end, $outside, $now)['amount'] === 0.0, $days . '-day guarantee refunds nothing after the window');
}
// The guarantee runs from the first purchase, not from a later renewal term.
$renewalStart = date('Y-m-d H:i:s', $now - 2 * $day);
$firstPurchase = date('Y-m-d H:i:s', $now - 90 * $day);
pr_check(policy_refund_quote(pr_snapshot('guarantee_30'), 30.0, $renewalStart, $end, $firstPurchase, $now)['amount'] === 0.0, 'a renewal does not restart the guarantee');

// ---- automatic only for preset rules with the switch on
pr_check(policy_refund_is_automatic(pr_snapshot('prorated', 1)), 'prorated + switch on is automatic');
pr_check(policy_refund_is_automatic(pr_snapshot('guarantee_14', 1)), 'guarantee + switch on is automatic');
pr_check(!policy_refund_is_automatic(pr_snapshot('prorated', 0)), 'switch off is never automatic');
pr_check(!policy_refund_is_automatic(pr_snapshot('manual', 1)), 'manual review is never automatic');
pr_check(!policy_refund_is_automatic(pr_snapshot('none', 1)), 'no refunds is never automatic');

// ---- bad input becomes the default
$clean = policy_clean(array('refund_preset' => 'free money', 'performance_preset' => 'x', 'refund_full_days' => 9999, 'performance_target_pct' => 'abc'));
pr_check($clean['refund_preset'] === 'prorated' && $clean['performance_preset'] === 'none' && $clean['refund_full_days'] === 365 && $clean['performance_target_pct'] === 99.0, 'unknown presets and numbers are cleaned');

// ---- the snapshot is a copy: reading it back never uses the live settings
$stored = policy_snapshot_json(pr_snapshot('guarantee_7', 1));
$read = policy_snapshot_read($stored);
pr_check($read['refund']['preset'] === 'guarantee_7' && $read['refund']['auto'] === 1 && $read['legacy'] === false, 'a stored snapshot reads back as it was');
$legacy = policy_snapshot_read(null);
pr_check($legacy['legacy'] === true && $legacy['refund']['preset'] === 'prorated' && $legacy['refund']['full_days'] === 30 && $legacy['performance']['preset'] === 'none', 'an order with no snapshot gets today\'s rule');
pr_check(policy_snapshot_read('not json')['legacy'] === true, 'a damaged snapshot is treated as legacy');

// ---- what counts as a refundable payment
$good = array('method' => 'paypal', 'status' => 'paid', 'txid' => '5O190127TN364715T', 'amount' => 10, 'currency' => 'USD');
pr_check(policy_payment_refund_problem($good) === '', 'a PayPal capture can be refunded');
pr_check(policy_payment_refund_problem(array_merge($good, array('method' => 'stripe'))) !== '', 'Stripe is not refunded automatically');
pr_check(policy_payment_refund_problem(array_merge($good, array('method' => 'manual'))) !== '', 'a manual payment is not refunded automatically');
pr_check(policy_payment_refund_problem(array_merge($good, array('txid' => 'manual-admin-invoice-7'))) !== '', 'a made-up id is refused');
pr_check(policy_payment_refund_problem(array_merge($good, array('txid' => ''))) !== '', 'no capture id is refused');
pr_check(policy_payment_refund_problem(array_merge($good, array('status' => 'unpaid'))) !== '', 'an unpaid invoice is refused');
pr_check(policy_payment_refund_problem(array_merge($good, array('currency' => ''))) !== '', 'no currency is refused');

// ---- never more than was paid
pr_check(policy_refund_cap(50.0, 30.0, 0.0) === 30.0, 'the cap is what was paid');
pr_check(policy_refund_cap(30.0, 30.0, 12.5) === 17.5, 'the cap leaves out what was already refunded');
pr_check(policy_refund_cap(30.0, 30.0, 40.0) === 0.0 && policy_refund_cap(-5.0, 30.0, 0.0) === 0.0, 'the cap is never negative');

// ---- performance decisions
function pr_perf(string $preset, float $target = 99.0): array
{
    return policy_snapshot_build(array('performance_preset' => $preset, 'performance_target_pct' => $target), 0);
}
$min = policy_min_day_samples(3, 30);
pr_check($min === 480, 'half a day of samples for 3 agents at 30 s is 480');
$good = policy_outage_decision(pr_perf('auto'), array('samples' => 960, 'up_samples' => 960), $min);
pr_check($good['result'] === 'ok' && $good['seconds'] === 0, 'a full day up needs no compensation');
$bad = policy_outage_decision(pr_perf('auto'), array('samples' => 960, 'up_samples' => 864), $min);
pr_check($bad['result'] === 'compensate' && $bad['uptime_pct'] === 90.0 && $bad['seconds'] === 8640, '90% up compensates the measured 2.4 hours');
$thin = policy_outage_decision(pr_perf('auto'), array('samples' => 100, 'up_samples' => 50), $min);
pr_check($thin['result'] === 'review', 'too few samples with a low figure go to an administrator, never automatic');
$thinOk = policy_outage_decision(pr_perf('auto'), array('samples' => 100, 'up_samples' => 100), $min);
pr_check($thinOk['result'] === 'ok', 'too few samples with nothing wrong record nothing');
pr_check(policy_outage_decision(pr_perf('manual'), array('samples' => 960, 'up_samples' => 864), $min)['result'] === 'review', 'manual preset sends an outage to an administrator');
pr_check(policy_outage_decision(pr_perf('none'), array('samples' => 960, 'up_samples' => 0), $min)['result'] === 'skip', 'no guarantee never compensates');
pr_check(policy_outage_decision(pr_perf('auto'), array('samples' => 0, 'up_samples' => 0), $min)['result'] === 'unmeasured', 'a day with no samples is not measurable');
pr_check(policy_outage_decision(pr_perf('auto', 95.0), array('samples' => 960, 'up_samples' => 912), $min)['result'] === 'ok', 'exactly on the configured target is fine (95%)');

// ---- wording comes from the preset
foreach (policy_refund_presets() as $key => $preset) {
    $refund = pr_snapshot($key)['refund'];
    $all = policy_refund_headline($refund) . ' ' . policy_refund_claim($refund) . ' ' . implode(' ', policy_refund_paragraphs($refund));
    pr_check($all !== '' && ($key === 'none' ? stripos($all, 'money-back') === false : true), 'wording exists for ' . $key . ($key === 'none' ? ' and does not promise money back' : ''));
}
pr_check(stripos(policy_refund_headline(pr_snapshot('guarantee_14')['refund']), '14-day money-back guarantee') === 0, '14-day guarantee says 14 days');
pr_check(strpos(policy_refund_claim(pr_snapshot('prorated', 0, 21)['refund']), '21 days') !== false, 'prorated wording uses the configured full-refund days');
pr_check(strpos(implode(' ', policy_refund_paragraphs(pr_snapshot('prorated', 1)['refund'])), 'automatically') !== false, 'automatic switch is stated');
pr_check(strpos(implode(' ', policy_refund_paragraphs(pr_snapshot('prorated', 0)['refund'])), 'automatically') === false, 'no automatic claim while the switch is off');
pr_check(policy_performance_claim(pr_perf('none')['performance']) === '', 'no guarantee means no uptime sentence');
pr_check(strpos(policy_performance_claim(pr_perf('auto', 99.5)['performance']), '99.5%') !== false, 'automatic wording names the configured target');
pr_check(stripos(policy_performance_claim(pr_perf('auto')['performance']), 'money') === false && stripos(implode(' ', policy_performance_paragraphs(pr_perf('auto')['performance'])), 'never money') !== false, 'compensation is service time, never money');
pr_check(strpos(policy_text_html(pr_snapshot('prorated')), '<h2>Refunds</h2>') !== false, 'policy page html has the refund section');

exit($failures > 0 ? 1 : 0);
