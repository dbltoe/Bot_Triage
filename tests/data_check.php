<?php
/**
 * The shipped hosting-network list (shared/data/datacenters.php) and iCloud Private Relay list
 * (shared/data/relays.php), read through
 * BotTriage::inDatacenterList() as a signup would read it. The other harnesses swap in a small
 * fake list; this one checks the real one that ships.
 *
 *   - the zencart/zencart#8073 account flood (AS43444, added by hand 2026-12-03) is on it;
 *   - home and mobile carriers are not.
 */

require __DIR__ . '/_bootstrap.php';

define('IS_ADMIN_FLAG', false);
if (!class_exists('BotTriage', false)) {
    require bt_plugin_dir() . '/shared/BotTriage.php';
}

section('shipped hosting-network list');
$list = BotTriage::data('datacenters');
check('the list loads, with IPv4 ranges and IPv6 prefixes', count($list['v4'] ?? []) > 20000 && count($list['v6'] ?? []) > 1000);
$sorted = true;
foreach ($list['v4'] as $i => $r) {
    if ($r[0] > $r[1] || ($i > 0 && $r[0] <= $list['v4'][$i - 1][1])) {
        $sorted = false;
        break;
    }
}
check('IPv4 ranges are sorted and do not overlap (the lookup is a binary search)', $sorted);
$head = (string)file_get_contents(bt_plugin_dir() . '/shared/data/datacenters.php', false, null, 0, 4096);
check('its header credits both MIT lists and carries the MIT permission notice',
    strpos($head, 'Copyright (c) X4B') !== false && strpos($head, 'Copyright (c) Brian Hamachek') !== false
    && strpos($head, 'The above copyright notice and this permission notice shall be included') !== false);

foreach (['166.88.178.33', '166.88.178.139'] as $ip) {
    check("$ip (AS43444, the zencart#8073 flood) is a hosting network", BotTriage::inDatacenterList($ip));
}
check('45.135.1.10 (another AS43444 prefix) is a hosting network', BotTriage::inDatacenterList('45.135.1.10'));

// Home and mobile carriers: Comcast, AT&T, Verizon, T-Mobile, Charter, PLDT.
foreach (['73.15.1.1', '99.1.1.1', '71.191.1.1', '172.56.1.1', '24.28.1.1', '112.198.1.1'] as $ip) {
    check("$ip (a home or mobile carrier) is not a hosting network", !BotTriage::inDatacenterList($ip));
}

section('shipped iCloud Private Relay list (GitHub issue #3)');
$relays = BotTriage::data('relays');
check('the list loads, with IPv4 and IPv6 ranges', count($relays['v4'] ?? []) > 300 && count($relays['v6'] ?? []) > 1000);
$ordered = static function (array $ranges, callable $cmp): bool {
    foreach ($ranges as $i => $r) {
        if ($cmp($r[0], $r[1]) > 0 || ($i > 0 && $cmp($r[0], $ranges[$i - 1][1]) <= 0)) {
            return false;
        }
    }
    return true;
};
check('IPv4 ranges are integers, sorted, not overlapping', $ordered($relays['v4'], static function ($a, $b) {
    return is_int($a) && is_int($b) ? $a <=> $b : 99;
}));
check('IPv6 ranges are 32-character hex strings, sorted, not overlapping', $ordered($relays['v6'], static function ($a, $b) {
    return preg_match('~^[0-9a-f]{32}$~', $a) && preg_match('~^[0-9a-f]{32}$~', $b) ? strcmp($a, $b) : 99;
}));
// Relay exits inside hosting networks (Akamai AS36183), from Apple's list, 2026-12-09.
foreach (['172.224.226.1', '172.224.226.97', '172.225.7.255', '2a02:26f7:b069:4000::1', '2a02:26f7:b543:4000::1'] as $ip) {
    check("$ip (an iCloud Private Relay exit) is on the hosting list but is skipped as a relay",
        BotTriage::inDatacenterList($ip) && BotTriage::isPrivacyRelay($ip) && BotTriage::isDatacenter($ip) === '');
}
check('the address just past a single-address relay range is not a relay', !BotTriage::isPrivacyRelay('172.225.8.0'));
foreach (['166.88.178.33', '20.0.0.1', '73.15.1.1', '2001:db8::5'] as $ip) {
    check("$ip is not a relay", !BotTriage::isPrivacyRelay($ip));
}
check('the #8073 flood is still a hosting network', BotTriage::isDatacenter('166.88.178.33') === 'list');

// An all-digit hex range must compare as a string, not a number (PHP compares numeric strings
// numerically, which would lose precision at 32 digits).
$prop = new ReflectionProperty('BotTriage', 'dataCache');
if (PHP_VERSION_ID < 80100) {
    $prop->setAccessible(true);   // needed before 8.1, deprecated in 8.5
}
$saved = $prop->getValue();
$prop->setValue(null, ['relays' => ['v4' => [], 'v6' => [['20010000000000000000000000000000', '20010000000000000000000000000fff']]]] + $saved);
check('an all-digit IPv6 range is matched exactly', BotTriage::isPrivacyRelay('2001::ff') && !BotTriage::isPrivacyRelay('2001::1000') && !BotTriage::isPrivacyRelay('2000:ffff::1'));
$prop->setValue(null, $saved);

bt_done('shipped list');
