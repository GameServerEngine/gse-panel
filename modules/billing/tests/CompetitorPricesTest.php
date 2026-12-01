<?php
require_once __DIR__ . '/../includes/competitor_prices.php';

$index = '<a class="x_tile" href="/en/gameserver/rent-rust-server"><div class="x_name">RUST</div></a>'
    . '<a class="x_tile" href="/en/gameserver/rent-conan-exiles-server"><div class="x_name">Conan Exiles</div></a>';
$games = competitor_parse_index($index);
if (count($games) !== 2 || $games[0]['name'] !== 'RUST' || $games[1]['slug'] !== 'rent-conan-exiles-server') {
    throw new RuntimeException('index not parsed');
}
$hits = competitor_find_games($games, 'conan ex');
if (count($hits) !== 1 || $hits[0]['name'] !== 'Conan Exiles') {
    throw new RuntimeException('search by words failed');
}
if (competitor_find_games($games, '') !== array()) {
    throw new RuntimeException('an empty search must find nothing');
}

// The page data is escaped JSON, like the real site.
$page = '{\"hosterSlug\":\"zap\",\"hosterName\":\"ZAP-Hosting\",\"slotsMin\":24,\"slotsMax\":500,\"price\":0.36,\"discountedPrice\":0.288,\"currency\":\"EUR\",\"pricePer\":\"SLOT\",\"platform\":\"PC\"}'
    . '{\"hosterSlug\":\"ram\",\"hosterName\":\"RamHost\",\"slotsMin\":0,\"slotsMax\":0,\"price\":1.5,\"discountedPrice\":null,\"currency\":\"EUR\",\"pricePer\":\"RAM\",\"platform\":\"PC\"}'
    . '{\"hosterSlug\":\"gp\",\"hosterName\":\"GPORTAL\",\"slotsMin\":20,\"slotsMax\":1000,\"price\":1.01,\"discountedPrice\":0.909,\"currency\":\"EUR\",\"pricePer\":\"SLOT\",\"platform\":\"PC\"}';
$rows = competitor_parse_offers($page);
if (count($rows) !== 3 || $rows[0]['hoster'] !== 'ZAP-Hosting' || $rows[0]['sale_price'] !== 0.288 || $rows[2]['sale_price'] !== null) {
    throw new RuntimeException('offers not parsed: ' . json_encode($rows));
}
$summary = competitor_summary($rows);
if ($summary['lowest']['hoster'] !== 'ZAP-Hosting') {
    throw new RuntimeException('lowest per-slot offer should skip per-RAM prices');
}
if (array_key_exists('suggested', $summary) || function_exists('competitor_suggest_price')) {
    throw new RuntimeException('competitor data must not produce a suggested price (the 10% rule is removed)');
}
// 0.36 EUR = 0.3888 USD and 1.01 EUR = 1.0908 USD: two comparable offers, range lowest..highest, typical in between.
$range = $summary['range'];
if ($range['count'] !== 2 || abs($range['lowest'] - 0.3888) > 0.0001 || abs($range['highest'] - 1.0908) > 0.0001 || abs($range['typical'] - 0.7398) > 0.0001) {
    throw new RuntimeException('range was ' . json_encode($range));
}
// A console offer is cheaper but is not the same product, so it is not comparable and is never the lowest.
$console = array('hoster' => 'G', 'slots_min' => 1, 'slots_max' => 1, 'price' => 0.17,
    'sale_price' => null, 'currency' => 'EUR', 'per' => 'SLOT', 'platform' => 'PS4', 'period' => 'monthly');
$withConsole = array_merge($rows, array($console));
if (competitor_summary($withConsole)['lowest']['hoster'] !== 'ZAP-Hosting' || competitor_range($withConsole)['count'] !== 2) {
    throw new RuntimeException('console prices must not be compared');
}
// A page with only console offers, or only an unknown currency, leaves nothing to compare.
if (competitor_summary(array($console))['lowest'] !== null || competitor_range(array($console))['typical'] !== null) {
    throw new RuntimeException('a page with only console offers has no comparable price');
}
$unknown = array(array('hoster' => 'X', 'price' => 1.0, 'currency' => 'JPY', 'per' => 'SLOT', 'platform' => 'PC', 'period' => 'monthly', 'slots_min' => 1, 'slots_max' => 2));
if (competitor_range($unknown)['count'] !== 0) {
    throw new RuntimeException('a currency without a rate is not comparable');
}
// The stored fields: game, period, source and date are kept on every row.
$stored = competitor_parse_offers($page, 'rent-rust-server', 'https://example.test/rust', '2026-12-01');
if ($stored[0]['game'] !== 'rent-rust-server' || $stored[0]['period'] !== 'monthly' || $stored[0]['source'] !== 'https://example.test/rust' || $stored[0]['collected'] !== '2026-12-01') {
    throw new RuntimeException('research fields were not stored: ' . json_encode($stored[0]));
}
echo "CompetitorPricesTest passed\n";
