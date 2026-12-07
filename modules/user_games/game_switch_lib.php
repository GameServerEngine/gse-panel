<?php
/*
 * Game switch - rules without database or agent access, so they can be tested alone.
 * The switch itself is in game_switch.php.
 */

// A customer may change the game of one server once in this many seconds. Admins have no limit.
const GAME_SWITCH_CUSTOMER_INTERVAL = 86400;
// Install size used when nothing is known about the new game.
const GAME_SWITCH_DEFAULT_GAME_GB = 20;
// Room kept free on the game disk on top of the new game.
const GAME_SWITCH_MARGIN_GB = 5;
// Each install estimate is raised by this share for files the game writes on first start.
const GAME_SWITCH_GROWTH = 0.2;

// Paid time is kept by value: what is left of the term at the old daily price buys days at
// the new daily price. A dearer game shortens the term, a cheaper one lengthens it.
// Without a price on either side (a free or hand-made server) the end does not change.
function game_switch_new_end_ts($now, $end, $old_daily, $new_daily)
{
    $now = (int)$now;
    $end = (int)$end;
    if ($old_daily <= 0 || $new_daily <= 0 || $end <= $now)
        return $end;
    $value = ($end - $now) * (float)$old_daily;
    return $now + (int)round($value / (float)$new_daily);
}

// KiB of free disk needed before the new game installs (the old game is still on the disk then).
// $req_gb and $staging_gb come from the placement requirements an admin set; $measured_bytes is
// the largest folder of this game measured on any machine. Each may be NULL or 0 when unknown.
function game_switch_needed_kb($req_gb, $staging_gb, $measured_bytes)
{
    if ((float)$req_gb > 0)
        $gb = (float)$req_gb + max(0.0, (float)$staging_gb);
    elseif ((float)$measured_bytes > 0)
        $gb = (float)$measured_bytes / 1073741824;
    else
        $gb = GAME_SWITCH_DEFAULT_GAME_GB;
    $gb = $gb * (1 + GAME_SWITCH_GROWTH) + GAME_SWITCH_MARGIN_GB;
    return (int)ceil($gb * 1048576);
}

// Seconds a customer still has to wait before the next switch (0 when allowed).
// $times are the start times of this server's switches that count.
function game_switch_customer_wait($times, $now)
{
    $wait = 0;
    foreach ((array)$times as $t) {
        $left = (int)$t + GAME_SWITCH_CUSTOMER_INTERVAL - (int)$now;
        if ($left > $wait)
            $wait = $left;
    }
    return $wait;
}

function game_switch_clamp_slots($slots, $min, $max)
{
    $min = max(1, (int)$min);
    $max = max($min, (int)$max);
    return max($min, min($max, (int)$slots));
}

// The catalog period name (daily, monthly, yearly) for a locked order period.
function game_switch_catalog_period($period)
{
    $p = strtolower(trim((string)$period));
    if ($p === 'day' || $p === 'daily')
        return 'daily';
    if ($p === 'year' || $p === 'yearly')
        return 'yearly';
    return 'monthly';
}

// Human text for a span of seconds, rounded to hours ("3 days 4 hours", "5 hours").
function game_switch_span_text($seconds)
{
    $neg = $seconds < 0;
    $hours = (int)round(abs((int)$seconds) / 3600);
    $days = intdiv($hours, 24);
    $hours = $hours % 24;
    $parts = array();
    if ($days > 0)
        $parts[] = $days . ' day' . ($days === 1 ? '' : 's');
    if ($hours > 0 || empty($parts))
        $parts[] = $hours . ' hour' . ($hours === 1 ? '' : 's');
    return ($neg ? '-' : '') . implode(' ', $parts);
}
