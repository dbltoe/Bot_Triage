<?php
/**
 * Blocked countries and networks (BotTriage::parseCodes, range16, rebuildBlockRanges, blockedBy,
 * syncBlocks) against a fake database that evaluates the lookup the way MySQL does: the merged
 * ranges the rebuild INSERTs are kept, and "ip_from <= X'..' ORDER BY ip_from DESC LIMIT 1" is
 * answered by comparing the 16-byte strings byte by byte, as a BINARY(16) column compares.
 *
 * Run with: listed (default) | removed
 *
 * Nothing here downloads anything: every listed code already has its stored source, so syncBlocks
 * never reaches fetchBlockSource().
 */

require __DIR__ . '/_bootstrap.php';

$mode = $argv[1] ?? 'listed';
define('IS_ADMIN_FLAG', true);
define('DB_PREFIX', 'zen_');
define('BOT_TRIAGE_STATUS', 'true');
// "removed": PH was taken off the setting on the Configuration page, but its ranges are still stored.
define('BOT_TRIAGE_BLOCKED_COUNTRIES', $mode === 'removed' ? 'HK' : 'ph, HK');
define('BOT_TRIAGE_BLOCKED_NETWORKS', 'AS64500 64501');

if (!class_exists('BotTriage', false)) {
    require bt_plugin_dir() . '/shared/BotTriage.php';
}
BotTriage::defineTables();

/** A fake database that keeps the block tables and answers their queries for real. */
class BtBlockDb extends BtDb
{
    /** kind => code => newline-separated prefixes */
    public $sources = [];
    /** kind => list of [from16, to16, code] */
    public $ranges = [];

    public function Execute($sql, $limit = null, $cache = false, $cachetime = 0, $remove = false)
    {
        $flat = preg_replace('/\s+/', ' ', trim($sql));
        $this->log[] = $flat;
        if (preg_match("~^DELETE FROM zen_bot_triage_block_ranges WHERE kind = '(\w+)'$~", $flat, $m)) {
            $this->ranges[$m[1]] = [];
        } elseif (preg_match("~^INSERT INTO zen_bot_triage_block_ranges \(kind, ip_from, ip_to, code\) VALUES (.*)$~", $flat, $m)) {
            preg_match_all("~\('(\w+)', X'([0-9a-f]{32})', X'([0-9a-f]{32})', '([^']*)'\)~", $m[1], $rows, PREG_SET_ORDER);
            foreach ($rows as $r) {
                $this->ranges[$r[1]][] = [hex2bin($r[2]), hex2bin($r[3]), $r[4]];
            }
        } elseif (preg_match("~^SELECT code, ip_to FROM zen_bot_triage_block_ranges WHERE kind = '(\w+)' AND ip_from <= X'([0-9a-f]{32})' ORDER BY ip_from DESC LIMIT 1$~", $flat, $m)) {
            $x = hex2bin($m[2]);
            $best = null;
            foreach ($this->ranges[$m[1]] ?? [] as $r) {
                if (strcmp($r[0], $x) <= 0 && ($best === null || strcmp($r[0], $best[0]) > 0)) {
                    $best = $r;
                }
            }
            return new BtResult($best === null ? [] : [['code' => $best[2], 'ip_to' => $best[1]]]);
        } elseif (preg_match("~^SELECT code, prefixes FROM zen_bot_triage_block_sources WHERE kind = '(\w+)' AND code IN \(([^)]*)\)$~", $flat, $m)) {
            preg_match_all("~'([^']*)'~", $m[2], $codes);
            $out = [];
            foreach ($codes[1] as $c) {
                if (isset($this->sources[$m[1]][$c])) {
                    $out[] = ['code' => $c, 'prefixes' => $this->sources[$m[1]][$c]];
                }
            }
            return new BtResult($out);
        } elseif (preg_match("~^SELECT code FROM zen_bot_triage_block_sources WHERE kind = '(\w+)'$~", $flat, $m)) {
            $out = [];
            foreach (array_keys($this->sources[$m[1]] ?? []) as $c) {
                $out[] = ['code' => (string)$c];
            }
            return new BtResult($out);
        }
        return new BtResult([]);
    }
}

function bt_block_db()
{
    $db = new BtBlockDb();
    $db->sources['country'] = [
        'PH' => "203.0.113.0/24\n2001:db8:100::/40\nnot-a-range",
        'HK' => "192.0.2.0/24",
    ];
    $db->sources['network'] = [
        '64500' => "198.51.100.0/24\n203.0.113.128/25",
        '64501' => "198.51.100.0/25\n198.51.100.200/32",   // both inside 64500's /24: merged away
    ];
    $GLOBALS['db'] = $db;
    return $db;
}

if ($mode === 'listed') {
    section('typed lists');
    check('country codes: upper-cased, deduplicated, anything else skipped', BotTriage::parseCodes("ph, HK;ph\nUSA x1 u", 'country') === [['PH', 'HK'], ['USA', 'X1', 'U']]);
    check('networks: "AS64500" or "64500", stored as the number; 0, words and numbers over 32 bits skipped',
        BotTriage::parseCodes('AS64500 64501 as64502 AS0 ASN1 4294967296', 'network') === [['64500', '64501', '64502'], ['AS0', 'ASN1', '4294967296']]);
    check('at most 50 per list', count(BotTriage::parseCodes(implode(',', array_map(static function ($n) {
        return 'AS' . (64500 + $n);
    }, range(1, 60))), 'network')[0]) === 50);
    check('the settings are read the same way', BotTriage::blockCodes('country') === ['PH', 'HK'] && BotTriage::blockCodes('network') === ['64500', '64501']);
    check('both apply to signups unless storewide is chosen', BotTriage::blockScope('country') === 'signups' && BotTriage::blockScope('network') === 'signups');
    check('labels: "country PH", "AS64500"', BotTriage::blockLabel('country', 'PH') === 'country PH' && BotTriage::blockLabel('network', '64500') === 'AS64500');

    section('address ranges as 16 bytes');
    [$f, $t] = BotTriage::range16('203.0.113.0/24');
    check('an IPv4 /24 maps into ::ffff:0:0/96', bin2hex($f) === '00000000000000000000ffffcb007100' && bin2hex($t) === '00000000000000000000ffffcb0071ff');
    [$f, $t] = BotTriage::range16('2001:db8::/32');
    check('an IPv6 /32', bin2hex($f) === '20010db8000000000000000000000000' && bin2hex($t) === '20010db8ffffffffffffffffffffffff');
    [$f, $t] = BotTriage::range16('198.51.100.7');
    check('a single address is its own range', $f === $t && $f === BotTriage::ip16('198.51.100.7'));
    check('host bits in a range are ignored (203.0.113.77/24 = 203.0.113.0/24)', BotTriage::range16('203.0.113.77/24') === BotTriage::range16('203.0.113.0/24'));
    check('nonsense and impossible prefixes are rejected', BotTriage::range16('1.2.3.4/33') === [] && BotTriage::range16('2001:db8::/129') === [] && BotTriage::range16('x/8') === [] && BotTriage::range16('1.2.3.4/-1') === []);
    check('an IPv4 address and its IPv4-mapped IPv6 form are the same 16 bytes', BotTriage::ip16('203.0.113.7') === BotTriage::ip16('::ffff:203.0.113.7'));

    section('the server calling itself');
    $_SERVER['SERVER_ADDR'] = '198.51.100.20';
    check('its own address (SERVER_ADDR) is recognized', BotTriage::isServerItself('198.51.100.20'));
    check('loopback, IPv4 and IPv6, is recognized', BotTriage::isServerItself('127.0.0.1') && BotTriage::isServerItself('::1'));
    check('a visitor is not', !BotTriage::isServerItself('203.0.113.5') && !BotTriage::isServerItself('198.51.100.21'));
    check('nonsense is not', !BotTriage::isServerItself('not an ip') && !BotTriage::isServerItself(''));
    unset($_SERVER['SERVER_ADDR']);
    check('without SERVER_ADDR, a visitor is still not', !BotTriage::isServerItself('203.0.113.5'));

    section('rebuilding the lookup');
    $db = bt_block_db();
    check('countries: 3 ranges (the line that isn\'t a range is skipped)', BotTriage::rebuildBlockRanges('country') === 3);
    check('the old rows are cleared first, for that kind only', ($db->matching("DELETE FROM zen_bot_triage_block_ranges WHERE kind = 'country'")[0] ?? '') !== '' && $db->matching("DELETE FROM zen_bot_triage_block_ranges WHERE kind = 'network'") === []);
    check('networks: ranges inside another are merged into it (4 in, 2 out)', BotTriage::rebuildBlockRanges('network') === 2);
    check('with a list emptied, its kind is cleared and nothing is read', BotTriage::rebuildBlockRanges('network', '') === 0 && $db->ranges['network'] === []);
    BotTriage::rebuildBlockRanges('network');

    section('looking an address up');
    check('203.0.113.7 is in PH', BotTriage::blockedBy('203.0.113.7', 'country') === 'PH');
    check('203.0.113.0 and 203.0.113.255, the edges, are in PH', BotTriage::blockedBy('203.0.113.0', 'country') === 'PH' && BotTriage::blockedBy('203.0.113.255', 'country') === 'PH');
    check('203.0.114.0, one past the edge, is not', BotTriage::blockedBy('203.0.114.0', 'country') === '');
    check('192.0.2.9 is in HK', BotTriage::blockedBy('192.0.2.9', 'country') === 'HK');
    check('an address before every range is not blocked', BotTriage::blockedBy('1.1.1.1', 'country') === '');
    check('IPv6 inside 2001:db8:100::/40 is in PH, just outside is not', BotTriage::blockedBy('2001:db8:1ff:ffff::1', 'country') === 'PH' && BotTriage::blockedBy('2001:db8:200::1', 'country') === '');
    check('an IPv6 address never matches an IPv4 range', BotTriage::blockedBy('cb00:7107::1', 'country') === '');
    check('198.51.100.5, in both networks, is reported as AS64500 (the outer range)', BotTriage::blockedBy('198.51.100.5', 'network') === '64500');
    check('203.0.113.200 is in AS64500 and in PH: each list answers for itself', BotTriage::blockedBy('203.0.113.200', 'network') === '64500' && BotTriage::blockedBy('203.0.113.200', 'country') === 'PH');
    check('203.0.113.100 is in PH but not in AS64500\'s /25', BotTriage::blockedBy('203.0.113.100', 'network') === '');
    check('nothing that isn\'t an address is looked up', BotTriage::blockedBy('not an ip', 'country') === '' && $db->matching("ip_from <= X''") === []);

    section('keeping the stored lists in line with the settings');
    $db = bt_block_db();
    $db->sources['country']['US'] = '198.18.0.0/15';   // stored earlier, no longer listed
    check('nothing to download when every listed code is stored', BotTriage::syncBlocks('country') === []);
    check('a stored country no longer listed is deleted', count($db->matching("DELETE FROM zen_bot_triage_block_sources WHERE kind = 'country' AND code NOT IN ('PH','HK')")) === 1);
    check('and the lookup is rebuilt from the listed ones only', count($db->ranges['country']) === 3);
    $db = bt_block_db();
    check('the list as just saved wins over this request\'s constants', BotTriage::syncBlocks('country', false, 'HK') === [] && count($db->ranges['country']) === 1
        && count($db->matching("code NOT IN ('HK')")) === 1);
    check('an emptied list deletes every stored source of its kind', BotTriage::syncBlocks('network', false, '') === [] && count($db->matching("DELETE FROM zen_bot_triage_block_sources WHERE kind = 'network'")) === 1
        && $db->matching("kind = 'network' AND code NOT IN") === []);

    bt_run_self(__FILE__, 'removed');
} else {
    section('a country taken off the setting before the lookup was rebuilt');
    $db = bt_block_db();
    $db->ranges['country'] = [];
    foreach (['203.0.113.0/24' => 'PH', '192.0.2.0/24' => 'HK'] as $cidr => $code) {
        [$f, $t] = BotTriage::range16($cidr);
        $db->ranges['country'][] = [$f, $t, $code];
    }
    check('its stale ranges no longer block anyone', BotTriage::blockedBy('203.0.113.7', 'country') === '');
    check('a country still listed does', BotTriage::blockedBy('192.0.2.9', 'country') === 'HK');
}

bt_done("blocked countries and networks behave ($mode)");
