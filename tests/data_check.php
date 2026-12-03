<?php
/**
 * The shipped hosting-network list itself (shared/data/datacenters.php), read through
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

foreach (['166.88.178.33', '166.88.178.139'] as $ip) {
    check("$ip (AS43444, the zencart#8073 flood) is a hosting network", BotTriage::inDatacenterList($ip));
}
check('45.135.1.10 (another AS43444 prefix) is a hosting network', BotTriage::inDatacenterList('45.135.1.10'));

// Home and mobile carriers: Comcast, AT&T, Verizon, T-Mobile, Charter, PLDT.
foreach (['73.15.1.1', '99.1.1.1', '71.191.1.1', '172.56.1.1', '24.28.1.1', '112.198.1.1'] as $ip) {
    check("$ip (a home or mobile carrier) is not a hosting network", !BotTriage::inDatacenterList($ip));
}

bt_done('shipped list');
