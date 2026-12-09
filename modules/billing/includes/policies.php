<?php
/**
 * Refund and performance policies: the rules, the snapshot and the wording.
 *
 * No database and no network in this file, so the admin page, the cancellation flow, the daily job,
 * the storefront text and the tests all use the same rules.
 *
 * An administrator picks one refund preset and one performance preset in Billing > Settings.
 * When a customer orders, the chosen presets are copied onto the invoice and then the order (the
 * "snapshot"). Everything after that reads the snapshot, never the live settings, so changing a
 * preset later never changes an existing customer's terms.
 *
 * Today's rule (cancel with a refund: everything in the first 30 days, then the unused part of the
 * term) is the "prorated" refund preset with 30 full-refund days. It is the default, so nothing
 * changes until an administrator picks another preset.
 */
require_once __DIR__ . '/../classes/RefundCalculator.php';

/** Every refund preset: label shown to the administrator, and "rule" = the amount can be worked out by the panel. */
function policy_refund_presets(): array
{
    return array(
        'none' => array('label' => 'No refunds', 'rule' => false, 'days' => 0),
        'guarantee_7' => array('label' => '7-day guarantee', 'rule' => true, 'days' => 7),
        'guarantee_14' => array('label' => '14-day guarantee', 'rule' => true, 'days' => 14),
        'guarantee_30' => array('label' => '30-day guarantee', 'rule' => true, 'days' => 30),
        'prorated' => array('label' => 'Prorated refund', 'rule' => true, 'days' => 0),
        'manual' => array('label' => 'Manual administrator review', 'rule' => false, 'days' => 0),
    );
}

/** Every performance preset. */
function policy_performance_presets(): array
{
    return array(
        'none' => 'No guarantee',
        'manual' => 'Manual review',
        'auto' => 'Automatic compensation where measurable',
    );
}

/** The settings used until an administrator changes them. They keep today's behaviour. */
function policy_defaults(): array
{
    return array(
        'refund_preset' => 'prorated',
        'refund_full_days' => 30,
        'refund_auto' => 0,
        'performance_preset' => 'none',
        'performance_target_pct' => 99.0,
    );
}

/** Makes any input (a form, a database row) into valid settings. A bad value becomes the default. */
function policy_clean(array $in): array
{
    $out = policy_defaults();
    if (isset($in['refund_preset']) && isset(policy_refund_presets()[$in['refund_preset']])) {
        $out['refund_preset'] = (string)$in['refund_preset'];
    }
    if (isset($in['refund_full_days'])) {
        $out['refund_full_days'] = max(0, min(365, (int)$in['refund_full_days']));
    }
    $out['refund_auto'] = empty($in['refund_auto']) ? 0 : 1;
    if (isset($in['performance_preset']) && isset(policy_performance_presets()[$in['performance_preset']])) {
        $out['performance_preset'] = (string)$in['performance_preset'];
    }
    if (isset($in['performance_target_pct']) && is_numeric($in['performance_target_pct'])) {
        $out['performance_target_pct'] = max(50.0, min(99.99, round((float)$in['performance_target_pct'], 2)));
    }
    return $out;
}

/** Copies the settings into the snapshot stored on an invoice and its order. */
function policy_snapshot_build(array $settings, int $now): array
{
    $s = policy_clean($settings);
    return array(
        'version' => 1,
        'taken_at' => date('Y-m-d H:i:s', $now),
        'refund' => array('preset' => $s['refund_preset'], 'full_days' => $s['refund_full_days'], 'auto' => $s['refund_auto']),
        'performance' => array('preset' => $s['performance_preset'], 'target_pct' => $s['performance_target_pct']),
    );
}

/**
 * Reads a stored snapshot. An order made before snapshots existed has none: it gets today's rule
 * (prorated, 30 full-refund days, admin approval, no performance promise), marked legacy. It never
 * gets the live settings, because those were not the terms it was bought under.
 */
function policy_snapshot_read($stored): array
{
    $data = is_array($stored) ? $stored : json_decode((string)$stored, true);
    if (is_array($data) && isset($data['refund']['preset'], $data['performance']['preset'])) {
        $clean = policy_clean(array(
            'refund_preset' => $data['refund']['preset'],
            'refund_full_days' => $data['refund']['full_days'] ?? 30,
            'refund_auto' => $data['refund']['auto'] ?? 0,
            'performance_preset' => $data['performance']['preset'],
            'performance_target_pct' => $data['performance']['target_pct'] ?? 99,
        ));
        $snapshot = policy_snapshot_build($clean, strtotime((string)($data['taken_at'] ?? '')) ?: 0);
        $snapshot['taken_at'] = (string)($data['taken_at'] ?? '');
        $snapshot['legacy'] = false;
        return $snapshot;
    }
    $snapshot = policy_snapshot_build(policy_defaults(), 0);
    $snapshot['taken_at'] = '';
    $snapshot['legacy'] = true;
    return $snapshot;
}

/** The snapshot as the text stored in the database. */
function policy_snapshot_json(array $snapshot): string
{
    return (string)json_encode($snapshot, JSON_UNESCAPED_SLASHES);
}

// ---------------------------------------------------------------------------------------------
// Refunds
// ---------------------------------------------------------------------------------------------

/**
 * What the agreed refund policy says about a cancellation made now.
 *   $paid         what the customer paid for the current term
 *   $termStart    start and end of that term
 *   $purchasedAt  when the customer first paid (the guarantee window starts here)
 * Returns array(amount, how, text):
 *   how 'rule'   the amount follows from the preset (it may be 0)
 *   how 'review' an administrator decides; amount is only a suggestion (the prorated amount)
 */
function policy_refund_quote(array $snapshot, float $paid, string $termStart, string $termEnd, string $purchasedAt, int $now): array
{
    $preset = $snapshot['refund']['preset'];
    $fullDays = (int)$snapshot['refund']['full_days'];
    $paid = max(0.0, $paid);
    $prorated = RefundCalculator::calculate($paid, $termStart, $termEnd, $now, $fullDays);

    if ($preset === 'manual') {
        return array('amount' => $prorated, 'how' => 'review', 'text' => 'Manual review: an administrator decides the amount.');
    }
    if ($preset === 'none') {
        return array('amount' => 0.0, 'how' => 'rule', 'text' => 'No refunds under the agreed policy.');
    }
    if ($preset === 'prorated') {
        return array('amount' => $prorated, 'how' => 'rule', 'text' => 'Prorated: full refund in the first ' . $fullDays . ' days, then the unused part of the term.');
    }
    // Guarantee presets: the whole payment inside the window, nothing after it.
    $days = policy_refund_presets()[$preset]['days'];
    $bought = strtotime($purchasedAt);
    $inWindow = $bought !== false && $now >= $bought && $now <= $bought + $days * 86400;
    return array(
        'amount' => $inWindow ? $paid : 0.0,
        'how' => 'rule',
        'text' => $inWindow ? $days . '-day guarantee: inside the window, full refund.' : $days . '-day guarantee: the window has passed.',
    );
}

/** Whether the snapshot lets the panel pay a refund without an administrator (the switch is on and the amount follows a rule). */
function policy_refund_is_automatic(array $snapshot): bool
{
    $preset = $snapshot['refund']['preset'];
    return !empty($snapshot['refund']['auto']) && policy_refund_presets()[$preset]['rule'];
}

/**
 * Whether this payment can be refunded automatically. Returns '' when it can, otherwise the reason
 * (shown to the administrator, and the request goes to the review queue).
 *   $payment keys: method, txid, status, amount, currency
 * Only a PayPal capture is accepted: the refund is made against that capture id. A payment marked
 * paid by hand has a made-up id and cannot be refunded through PayPal.
 */
function policy_payment_refund_problem(array $payment): string
{
    if (strtolower((string)($payment['method'] ?? '')) !== 'paypal') {
        return 'The payment was not made with PayPal.';
    }
    if (strtolower((string)($payment['status'] ?? '')) !== 'paid') {
        return 'The invoice is not marked paid.';
    }
    if (!preg_match('/^[A-Za-z0-9]{10,30}$/', (string)($payment['txid'] ?? ''))) {
        return 'There is no PayPal capture id on the payment.';
    }
    if ((float)($payment['amount'] ?? 0) <= 0) {
        return 'No amount was paid.';
    }
    if (!preg_match('/^[A-Za-z]{3}$/', (string)($payment['currency'] ?? ''))) {
        return 'The payment has no currency.';
    }
    return '';
}

/** The most a refund may be: what was paid minus what was already refunded. Never below 0. */
function policy_refund_cap(float $amount, float $paid, float $alreadyRefunded): float
{
    return round(max(0.0, min($amount, $paid - $alreadyRefunded)), 2);
}

// ---------------------------------------------------------------------------------------------
// Performance
// ---------------------------------------------------------------------------------------------

/**
 * How many status samples a finished day needs before the panel trusts its uptime figure.
 * The poller asks each agent once every (agents x interval) seconds, so a full day holds
 * 86400 / (agents x interval) samples. Less than half of that means the poller itself was down.
 */
function policy_min_day_samples(int $agentCount, int $intervalSeconds): int
{
    $perAgent = max(1, $agentCount) * max(1, $intervalSeconds);
    return (int)floor(86400 / $perAgent / 2);
}

/**
 * What the performance policy says about one finished day of one machine.
 *   $day  array(samples, up_samples) from status_day
 * Returns array(result, seconds, uptime_pct, text). result is one of
 *   'skip'        the policy promises nothing
 *   'unmeasured'  there is too little data and nothing suggests an outage: record nothing
 *   'ok'          the day met the target
 *   'compensate'  automatic: add `seconds` to the service
 *   'review'      an administrator decides (manual preset, or the data is too thin to trust)
 */
function policy_outage_decision(array $snapshot, array $day, int $minSamples, int $daySeconds = 86400): array
{
    $preset = $snapshot['performance']['preset'];
    $target = (float)$snapshot['performance']['target_pct'];
    $samples = (int)($day['samples'] ?? 0);
    $up = min($samples, (int)($day['up_samples'] ?? 0));
    $none = array('result' => 'skip', 'seconds' => 0, 'uptime_pct' => 100.0, 'text' => '');
    if ($preset === 'none') {
        return $none;
    }
    if ($samples <= 0) {
        return array('result' => 'unmeasured', 'seconds' => 0, 'uptime_pct' => 0.0, 'text' => 'No samples that day.');
    }
    $uptime = round($up / $samples * 100, 2);
    $downSeconds = (int)ceil(($samples - $up) / $samples * $daySeconds / 60) * 60;
    $enoughData = $samples >= $minSamples;
    if ($uptime >= $target) {
        $result = 'ok';
    } elseif ($preset === 'manual' || !$enoughData) {
        $result = 'review';
    } else {
        $result = 'compensate';
    }
    $text = 'Measured ' . $uptime . '% up from ' . $samples . ' samples' . ($enoughData ? '.' : ' (too few to trust automatically).');
    return array('result' => $result, 'seconds' => $result === 'ok' ? 0 : $downSeconds, 'uptime_pct' => $uptime, 'text' => $text);
}

// ---------------------------------------------------------------------------------------------
// Wording. Every sentence about refunds or uptime on the storefront comes from these functions.
// ---------------------------------------------------------------------------------------------

/** A short title for a homepage tile or trust card. */
function policy_refund_headline(array $refund): string
{
    $preset = (string)$refund['preset'];
    if (strpos($preset, 'guarantee_') === 0) {
        return policy_refund_presets()[$preset]['days'] . '-day money back';
    }
    if ($preset === 'prorated') {
        return 'Cancel any time';
    }
    if ($preset === 'manual') {
        return 'Refunds reviewed by people';
    }
    return 'Clear terms';
}

/** One or two sentences for a tile or trust card. */
function policy_refund_claim(array $refund): string
{
    $preset = (string)$refund['preset'];
    $fullDays = (int)$refund['full_days'];
    if (strpos($preset, 'guarantee_') === 0) {
        $days = policy_refund_presets()[$preset]['days'];
        return 'No strings attached. Cancel within ' . $days . ' days of your first payment and get that payment back.';
    }
    if ($preset === 'prorated') {
        return 'Cancel in the first ' . $fullDays . ' days for a full refund, and later for a refund of the unused time.';
    }
    if ($preset === 'manual') {
        return 'Ask for a refund and our team reviews your request.';
    }
    return 'Read the refund policy before you order.';
}

/** The full refund policy as paragraphs (plain text, one paragraph per array item). */
function policy_refund_paragraphs(array $refund): array
{
    $preset = (string)$refund['preset'];
    $fullDays = (int)$refund['full_days'];
    $lines = array();
    if (strpos($preset, 'guarantee_') === 0) {
        $days = policy_refund_presets()[$preset]['days'];
        $lines[] = 'If you cancel within ' . $days . ' days of your first payment, you get that payment back in full.';
        $lines[] = 'After ' . $days . ' days payments are not refunded. You can still cancel at any time and the service ends when the time you paid for runs out.';
    } elseif ($preset === 'prorated') {
        $lines[] = 'You can ask to cancel at any time. If you cancel within ' . $fullDays . ' days of the start of your current term, you get a full refund of that term.';
        $lines[] = 'After that you get a refund for the unused part of the term, worked out by the day.';
    } elseif ($preset === 'manual') {
        $lines[] = 'You can ask for a refund at any time. Our team reviews each request and decides the amount.';
    } else {
        $lines[] = 'Payments are not refundable. You can cancel at any time and the service ends when the time you paid for runs out.';
    }
    if (policy_refund_presets()[$preset]['rule'] && !empty($refund['auto'])) {
        $lines[] = 'A refund that follows these rules is sent back to the original PayPal payment automatically. A request we cannot process automatically is reviewed by our team.';
    } elseif ($preset !== 'none') {
        $lines[] = 'Every refund request is checked and approved by our team, then paid back to the original payment.';
    }
    return $lines;
}

/** What the performance policy promises, as one sentence. Empty when it promises nothing. */
function policy_performance_claim(array $performance): string
{
    $preset = (string)$performance['preset'];
    $target = rtrim(rtrim(number_format((float)$performance['target_pct'], 2, '.', ''), '0'), '.');
    if ($preset === 'auto') {
        return 'If the machine that hosts your server is measured below ' . $target . '% available on a day, the measured downtime is added to your service time.';
    }
    if ($preset === 'manual') {
        return 'If the machine that hosts your server is measured below ' . $target . '% available on a day, our team reviews a service credit.';
    }
    return '';
}

/** The performance policy as paragraphs for the policy page. */
function policy_performance_paragraphs(array $performance): array
{
    $claim = policy_performance_claim($performance);
    if ($claim === '') {
        return array('We do not offer a performance or uptime guarantee.');
    }
    return array(
        $claim,
        'Availability is measured by the panel, which asks the machine for its status every few minutes. Compensation is extra service time, never money.',
    );
}

/** The sections as HTML for the policy page (every text is escaped). */
function policy_text_html(array $snapshot): string
{
    $html = '';
    foreach (policy_text_sections($snapshot) as $heading => $paragraphs) {
        $html .= '<h2>' . htmlspecialchars($heading, ENT_QUOTES, 'UTF-8') . '</h2>' . "\n";
        foreach ($paragraphs as $paragraph) {
            $html .= '<p>' . htmlspecialchars($paragraph, ENT_QUOTES, 'UTF-8') . '</p>' . "\n";
        }
    }
    return $html;
}

/** The refund and performance sections together, for the policy page and the checkout notice: heading => paragraphs. */
function policy_text_sections(array $snapshot): array
{
    return array(
        'Refunds' => policy_refund_paragraphs($snapshot['refund']),
        'Performance' => policy_performance_paragraphs($snapshot['performance']),
    );
}
