<?php
/**
 * Competitor prices for the Game Catalog admin page, read from gameservercheck.com.
 *
 * The site has an index of games (https://gameservercheck.com/en/gameserver) and one page per
 * game (.../rent-<name>-server) that lists what each hoster charges. Prices are in euros, per
 * player slot or per GB of RAM. Only per-slot prices can be compared with ours.
 * Pages are cached for a few hours so searching does not hit the site on every click.
 */

const COMPETITOR_BASE_URL = 'https://gameservercheck.com';
const COMPETITOR_INDEX_PATH = '/en/gameserver';
const COMPETITOR_CACHE_SECONDS = 21600;
// Conversion to dollars. Competitor prices are information only, so a rough dated rate is enough.
// Change the rate and the date here; every comparison shows the date it used.
const COMPETITOR_EUR_TO_USD = 1.08;
const COMPETITOR_RATE_DATE = '2026-12-01';

/** Download a page of the price site, from the cache when it is fresh. Returns '' on failure. */
function competitor_fetch(string $path): string
{
    $dir = sys_get_temp_dir() . '/gse_competitor_cache';
    @mkdir($dir, 0700, true);
    $file = $dir . '/' . md5($path) . '.html';
    if (is_file($file) && (time() - filemtime($file)) < COMPETITOR_CACHE_SECONDS) {
        return (string)file_get_contents($file);
    }
    $ch = curl_init(COMPETITOR_BASE_URL . $path);
    curl_setopt_array($ch, array(
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_USERAGENT => 'Mozilla/5.0 (compatible; GSE-Panel price check)',
    ));
    $html = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($code !== 200 || !is_string($html) || $html === '') {
        // An old copy is better than nothing when the site is down.
        return is_file($file) ? (string)file_get_contents($file) : '';
    }
    @file_put_contents($file, $html);
    return $html;
}

/** The games on the index page: array of array('slug' => 'rent-rust-server', 'name' => 'RUST'). */
function competitor_parse_index(string $html): array
{
    $games = array();
    $pattern = '#href="/en/gameserver/(rent-[a-z0-9-]+)"(.*?)_name">([^<]+)<#s';
    if (preg_match_all($pattern, $html, $found, PREG_SET_ORDER)) {
        foreach ($found as $m) {
            // The lazy match must not run into the next tile.
            if (strpos($m[2], 'href="/en/gameserver/rent-') !== false) {
                continue;
            }
            $games[$m[1]] = array('slug' => $m[1], 'name' => trim(html_entity_decode($m[3], ENT_QUOTES, 'UTF-8')));
        }
    }
    return array_values($games);
}

/** Games whose name contains every word typed in the search box. */
function competitor_find_games(array $index, string $query): array
{
    $words = preg_split('/[\s\-_]+/', strtolower(trim($query)), -1, PREG_SPLIT_NO_EMPTY);
    if (!$words) {
        return array();
    }
    $hits = array();
    foreach ($index as $game) {
        $name = strtolower($game['name'] . ' ' . $game['slug']);
        $all = true;
        foreach ($words as $word) {
            if (strpos($name, $word) === false) {
                $all = false;
                break;
            }
        }
        if ($all) {
            $hits[] = $game;
        }
    }
    return $hits;
}

/**
 * The hoster offers on a game page. The page carries its data as escaped JSON, so each offer
 * is found by its "hosterSlug" key and the fields after it are read until the next offer starts.
 * Returns rows of array('hoster', 'game', 'slots_min', 'slots_max', 'price', 'sale_price', 'currency', 'per', 'platform',
 * 'period', 'ram_gb', 'location', 'source', 'collected'). $game, $source and $collected describe the page the rows came from.
 * The site lists monthly prices only, so the period is always monthly; RAM and location are kept only when the page gives them.
 */
function competitor_parse_offers(string $html, string $game = '', string $source = '', string $collected = ''): array
{
    $text = str_replace('\\"', '"', $html);
    $rows = array();
    if (!preg_match_all('/"hosterSlug":"[^"]+"/', $text, $starts, PREG_OFFSET_CAPTURE)) {
        return $rows;
    }
    $count = count($starts[0]);
    for ($i = 0; $i < $count; $i++) {
        $from = $starts[0][$i][1];
        $to = $i + 1 < $count ? $starts[0][$i + 1][1] : $from + 9000;
        $chunk = substr($text, $from, min($to - $from, 9000));
        $field = function (string $key, string $valuePattern) use ($chunk) {
            return preg_match('/"' . $key . '":' . $valuePattern . '/', $chunk, $m) ? $m[1] : null;
        };
        $price = $field('price', '([0-9.]+)');
        $per = $field('pricePer', '"([A-Za-z]+)"');
        if ($price === null || $per === null) {
            continue;
        }
        $rows[] = array(
            'hoster' => (string)$field('hosterName', '"([^"]*)"'),
            'slots_min' => (int)$field('slotsMin', '([0-9]+)'),
            'slots_max' => (int)$field('slotsMax', '([0-9]+)'),
            'price' => (float)$price,
            'sale_price' => $field('discountedPrice', '([0-9.]+)') !== null ? (float)$field('discountedPrice', '([0-9.]+)') : null,
            'currency' => (string)($field('currency', '"([A-Z]+)"') ?? 'EUR'),
            'per' => strtoupper($per),
            'platform' => (string)$field('platform', '"([^"]*)"'),
            'game' => $game,
            'period' => 'monthly',
            'ram_gb' => $field('ram', '([0-9.]+)') !== null ? (float)$field('ram', '([0-9.]+)') : null,
            'location' => (string)$field('location', '"([^"]*)"'),
            'source' => $source,
            'collected' => $collected !== '' ? $collected : date('Y-m-d'),
        );
    }
    usort($rows, function ($a, $b) {
        return $a['price'] <=> $b['price'];
    });
    return $rows;
}

/** An amount in dollars, or null when we have no rate for the currency. */
function competitor_to_usd(float $amount, string $currency): ?float
{
    if ($currency === 'USD') {
        return $amount;
    }
    if ($currency === 'EUR') {
        return round($amount * COMPETITOR_EUR_TO_USD, 4);
    }
    return null;
}

/** True when a competitor row can be compared with a PC per-slot monthly price of ours (spec section 17). */
function competitor_is_comparable(array $row): bool
{
    return $row['per'] === 'SLOT'
        && strtoupper($row['platform']) === 'PC'
        && ($row['period'] ?? 'monthly') === 'monthly'
        && competitor_to_usd(1.0, (string)$row['currency']) !== null;
}

/**
 * The comparable rows with their dollar price added as usd, cheapest first. Console, per-RAM and
 * unknown-currency offers are left out because they are not the same product as ours.
 */
function competitor_comparable_rows(array $rows): array
{
    $out = array();
    foreach ($rows as $row) {
        if (competitor_is_comparable($row)) {
            $row['usd'] = competitor_to_usd((float)$row['price'], (string)$row['currency']);
            $out[] = $row;
        }
    }
    usort($out, function ($a, $b) {
        return $a['usd'] <=> $b['usd'];
    });
    return $out;
}

/** Lowest, typical (median) and highest comparable price in dollars; null for each when nothing is comparable. */
function competitor_range(array $rows): array
{
    $prices = array_column(competitor_comparable_rows($rows), 'usd');
    $count = count($prices);
    if ($count === 0) {
        return array('count' => 0, 'lowest' => null, 'typical' => null, 'highest' => null);
    }
    $middle = intdiv($count, 2);
    $typical = $count % 2 === 1 ? $prices[$middle] : ($prices[$middle - 1] + $prices[$middle]) / 2;
    return array('count' => $count, 'lowest' => $prices[0], 'typical' => round($typical, 4), 'highest' => $prices[$count - 1]);
}

/**
 * Everything the admin page shows for one game page: the rows, the cheapest comparable offer and the price range.
 * This is information only. There is no suggested price here: the suggested price comes from our own cost and
 * margin, and the administrator decides whether to compete.
 */
function competitor_summary(array $rows): array
{
    $comparable = competitor_comparable_rows($rows);
    return array(
        'rows' => $rows,
        'lowest' => $comparable ? $comparable[0] : null,
        'range' => competitor_range($rows),
        'rate_date' => COMPETITOR_RATE_DATE,
    );
}
