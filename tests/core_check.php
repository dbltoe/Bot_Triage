<?php
/**
 * Bot Triage -- unit checks of the shared core that need no database: list parsing, address
 * matching, counting keys, the real-visitor step (spike S2's scenarios), the shipped-list lookup
 * and the human-check cookie. Run: php tests/core_check.php  (any PHP 7.4 to 8.5)
 */
error_reporting(-1);
ini_set('display_errors', '1');
define('IS_ADMIN_FLAG', false);
define('DB_PREFIX', 'zen_');
define('BOT_TRIAGE_STATUS', 'true');
define('BOT_TRIAGE_PROXY_MODE', 'custom');
define('BOT_TRIAGE_PROXY_CUSTOM', "10.0.0.0/8\n 2400:cb00::/32 , not-an-ip");
define('BOT_TRIAGE_WHITELIST', '203.0.113.0/24, 2001:db8::1');
define('BOT_TRIAGE_SECRET', 'test-secret-123');
// Zen Cart's own list: its install text, two addresses, a trusted proxy (10/8 above) and a Cloudflare edge.
define('EXCLUDE_ADMIN_IP_FOR_MAINTENANCE', 'your IP (ADMIN), 198.51.100.45 2001:db8:5::9,10.1.2.3,173.245.48.7');
// The newest version folder, as _bootstrap.php's bt_plugin_dir() picks it.
$btCores = glob(__DIR__ . '/../zc_plugins/BotTriage/v*/shared/BotTriage.php');
usort($btCores, static function ($a, $b) {
    return version_compare(basename(dirname($a, 2)), basename(dirname($b, 2)));
});
require end($btCores);

$pass = 0;
$fail = 0;
$check = static function ($label, $got, $want) use (&$pass, &$fail) {
    if ($got === $want) {
        $pass++;
        return;
    }
    $fail++;
    echo "FAIL $label: got " . var_export($got, true) . ', want ' . var_export($want, true) . "\n";
};

// validEntry / listSetting
$check('valid v4', BotTriage::validEntry('192.0.2.1'), true);
$check('valid v6 cidr', BotTriage::validEntry('2001:db8::/32'), true);
$check('invalid cidr bits', BotTriage::validEntry('192.0.2.0/33'), false);
$check('invalid text', BotTriage::validEntry('abc'), false);
$check('list drops junk', BotTriage::listSetting('BOT_TRIAGE_PROXY_CUSTOM'), ['10.0.0.0/8', '2400:cb00::/32']);

// ipInList
$wl = BotTriage::listSetting('BOT_TRIAGE_WHITELIST');
$check('v4 in /24', BotTriage::ipInList('203.0.113.77', $wl), true);
$check('v4 outside', BotTriage::ipInList('203.0.114.1', $wl), false);
$check('v6 exact', BotTriage::ipInList('2001:db8:0:0::1', $wl), true);
$check('v6 not listed', BotTriage::ipInList('2001:db8::2', $wl), false);
$check('odd bits', BotTriage::ipInList('10.255.0.1', ['10.128.0.0/9']), true);
$check('odd bits outside', BotTriage::ipInList('10.127.0.1', ['10.128.0.0/9']), false);
$check('bad ip', BotTriage::ipInList('nope', $wl), false);

// key / network
$check('key v4', BotTriage::key('198.51.100.7'), '198.51.100.7');
$check('key v6 /64', BotTriage::key('2001:db8:aa:bb:1:2:3:4'), '2001:db8:aa:bb::/64');
$check('network v4', BotTriage::network('198.51.100.7'), '198.51.100.0/24');
$check('network v6', BotTriage::network('2001:db8:aa:bb::1'), '2001:db8:aa::/48');

// resolveClientIp (custom proxy 10.0.0.0/8): spike S2 scenarios
$scenario = static function (array $server) {
    foreach (['REMOTE_ADDR', 'HTTP_X_FORWARDED_FOR', 'HTTP_CLIENT_IP', 'HTTP_CF_CONNECTING_IP', 'BOT_TRIAGE_CLIENT_IP', 'BOT_TRIAGE_PEER_IP'] as $k) {
        unset($_SERVER[$k]);
    }
    foreach ($server as $k => $v) {
        $_SERVER[$k] = $v;
    }
    BotTriage::resolveClientIp();
    return [$_SERVER['BOT_TRIAGE_CLIENT_IP'], $_SERVER['REMOTE_ADDR'], $_SERVER['HTTP_X_FORWARDED_FOR'] ?? null, $_SERVER['HTTP_CLIENT_IP'] ?? null];
};
$check('direct, forged XFF dropped', $scenario(['REMOTE_ADDR' => '203.0.113.5', 'HTTP_X_FORWARDED_FOR' => '66.249.66.1', 'HTTP_CLIENT_IP' => '1.2.3.4']), ['203.0.113.5', '203.0.113.5', null, null]);
$check('proxy chain from right', $scenario(['REMOTE_ADDR' => '10.0.0.2', 'HTTP_X_FORWARDED_FOR' => '6.6.6.6, 198.51.100.9, 10.0.0.3']), ['198.51.100.9', '198.51.100.9', '198.51.100.9', null]);
$check('proxy, garbage hop stops walk', $scenario(['REMOTE_ADDR' => '10.0.0.2', 'HTTP_X_FORWARDED_FOR' => 'junk']), ['10.0.0.2', '10.0.0.2', null, null]);
$check('custom mode ignores CF header', $scenario(['REMOTE_ADDR' => '10.0.0.2', 'HTTP_CF_CONNECTING_IP' => '198.51.100.20']), ['10.0.0.2', '10.0.0.2', null, null]);
$check('runs once per request', (static function () use ($scenario) {
    $scenario(['REMOTE_ADDR' => '203.0.113.5']);
    $_SERVER['REMOTE_ADDR'] = '9.9.9.9';
    BotTriage::resolveClientIp();
    return BotTriage::clientIp();
})(), '203.0.113.5');

// shipped-list lookup: inject a list through the private cache
$ref = new ReflectionProperty('BotTriage', 'dataCache');
if (PHP_VERSION_ID < 80100) {
    $ref->setAccessible(true);   // needed before PHP 8.1; deprecated in 8.5
}
$ref->setValue(null, [
    'datacenters' => ['v4' => [[ip2long('5.0.0.0'), ip2long('5.0.255.255')], [ip2long('45.95.147.0'), ip2long('45.95.147.255')]], 'v6' => ['2a0b:4140::/32']],
    'crawlers' => ['googlebot' => ['66.249.64.0/19'], 'bingbot' => ['157.55.39.0/24']],
]);
$check('dc v4 hit low', BotTriage::inDatacenterList('5.0.0.1'), true);
$check('dc v4 hit high', BotTriage::inDatacenterList('45.95.147.10'), true);
$check('dc v4 gap', BotTriage::inDatacenterList('20.0.0.1'), false);
$check('dc v6 hit', BotTriage::inDatacenterList('2a0b:4140:1::5'), true);
$check('dc v6 miss', BotTriage::inDatacenterList('2001:db8::5'), false);
$check('crawler google', BotTriage::crawler('66.249.66.1'), 'googlebot');
$check('crawler none', BotTriage::crawler('8.8.8.8'), '');

// human-check cookie
$exp = time() + 600;
$_COOKIE['bt_pass'] = BotTriage::signPass(BotTriage::key('198.51.100.7'), $exp);
$check('cookie valid', BotTriage::passCookieValid('198.51.100.7'), true);
$check('cookie other address', BotTriage::passCookieValid('198.51.100.8'), false);
$_COOKIE['bt_pass'] = $exp . '.' . str_repeat('0', 64);
$check('cookie forged', BotTriage::passCookieValid('198.51.100.7'), false);
$_COOKIE['bt_pass'] = BotTriage::signPass(BotTriage::key('198.51.100.7'), time() - 1);
$check('cookie expired', BotTriage::passCookieValid('198.51.100.7'), false);
$_COOKIE['bt_pass'] = BotTriage::signPass(BotTriage::key('2001:db8:aa:bb::1'), $exp);
$check('cookie same /64', BotTriage::passCookieValid('2001:db8:aa:bb::99'), true);
// Zen Cart's Down For Maintenance (exclude this IP-Address) list exempts whole addresses, never a proxy's.
$check('the install text on the maintenance list is dropped', BotTriage::listSetting('EXCLUDE_ADMIN_IP_FOR_MAINTENANCE'), ['198.51.100.45', '2001:db8:5::9', '10.1.2.3', '173.245.48.7']);
$check('an address on the maintenance list is exempt', BotTriage::exempt('198.51.100.45'), true);
$check('an IPv6 address on it is exempt, however it is written', BotTriage::exempt('2001:0db8:5:0::9'), true);
$check('part of a listed address is not a match', BotTriage::exempt('198.51.100.4'), false);
$check('an address holding a listed one is not a match', BotTriage::exempt('198.51.100.45.1'), false);
$check('a trusted proxy on it is not exempt', BotTriage::exempt('10.1.2.3'), false);
$check('a Cloudflare edge on it is not exempt', BotTriage::exempt('173.245.48.7'), false);
$check('the whitelist still exempts', BotTriage::exempt('203.0.113.9'), true);
$check('a whitelisted address is not reported as on the maintenance list', BotTriage::onMaintenanceList('203.0.113.9'), false);
$check('anyone else is not exempt', BotTriage::exempt('192.0.2.1'), false);

// A request value sent as a list counts as empty, with nothing logged.
$btWarned = [];
set_error_handler(static function ($no, $str) use (&$btWarned) { $btWarned[] = $str; return true; });
$_COOKIE['bt_pass'] = ['x', 'y'];
$check('cookie sent as a list: not valid', BotTriage::passCookieValid('198.51.100.7'), false);
$check('reqString keeps text', BotTriage::reqString('abc'), 'abc');
$check('reqString: a list is empty', BotTriage::reqString(['a']), '');
$check('reqString: a list takes the default', BotTriage::reqString(['a'], '/'), '/');
$check('reqString: a missing value is empty', BotTriage::reqString(null), '');
restore_error_handler();
$check('a list-valued cookie logs nothing', $btWarned, []);
unset($_COOKIE['bt_pass']);

// English for wording a translation leaves out: missing keys defined, defined ones left alone.
define('BT_TEST_ALREADY', 'translated');
$btLangFile = tempnam(sys_get_temp_dir(), 'btl');
file_put_contents($btLangFile, "<?php return ['BT_TEST_ALREADY' => 'english', 'BT_TEST_MISSING' => 'english %s'];");
BotTriage::defineMissing($btLangFile);
$check('defineMissing defines a key the translation left out', defined('BT_TEST_MISSING') ? constant('BT_TEST_MISSING') : null, 'english %s');
$check('defineMissing leaves a translated key alone', BT_TEST_ALREADY, 'translated');
BotTriage::defineMissing($btLangFile . '.gone');
$check('defineMissing ignores a missing file', true, true);
unlink($btLangFile);

if ($fail > 0) {
    echo "FAIL: $fail of " . ($pass + $fail) . " core checks failed\n";
    exit(1);
}
echo "PASS: $pass core checks\n";
exit(0);
