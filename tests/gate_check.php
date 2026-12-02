<?php
/**
 * The storefront gate (init_bot_triage_gate.php) against a fake database: what it counts, and
 * what it decides from the counts it reads back.
 *
 * Run with: watch (default) | enforce-ajax-minute | enforce-page | enforce-banned | enforce-country
 *           | country-watch | country-signups
 *
 * In watch mode the gate never stops the request, so every scenario runs in this process. In
 * enforce mode a refusal ends the request with exit, so each enforce scenario runs in a child
 * process that prints its page and, on the way out, the statements it sent.
 */

require __DIR__ . '/_bootstrap.php';

$mode = $argv[1] ?? 'watch';
define('IS_ADMIN_FLAG', false);
define('DB_PREFIX', 'zen_');
define('BOT_TRIAGE_STATUS', 'true');
define('BOT_TRIAGE_MODE', in_array($mode, ['watch', 'country-watch', 'country-signups'], true) ? 'watch' : 'enforce');
define('BOT_TRIAGE_ON_LIMIT', 'refuse');
// Blocked countries: none in the main run (the install default); PH in the country runs.
define('BOT_TRIAGE_BLOCKED_COUNTRIES', in_array($mode, ['country-watch', 'country-signups', 'enforce-country'], true) ? 'PH' : '');
define('BOT_TRIAGE_BLOCKED_COUNTRIES_SCOPE', $mode === 'country-signups' ? 'signups' : 'storewide');
define('BOT_TRIAGE_WHITELIST', '198.51.100.0/24');
define('BOT_TRIAGE_BLOCKLIST', '192.0.2.66');
define('BOT_TRIAGE_SECRET', 'gate-check-secret');
// The limits are left to their defaults: 20 / 60 pages, 60 / 120 ajax.php.

const VISITOR = '203.0.113.5';

/**
 * One request through the gate. $counts is the counter row the database "reads back" after the
 * write; $expires a ban's expiry (0 = none); $block the blocked-ranges row the lookup finds ([] =
 * none); $seenThisHour whether this address was already recorded for that block in the last hour.
 * Returns the fake database.
 */
function bt_gate($ip, $ajax, array $counts = [], $expires = 0, array $block = [], $seenThisHour = false)
{
    $db = new BtDb();
    if ($block !== []) {
        $db->answers['FROM zen_bot_triage_block_ranges'] = [$block];
    }
    if ($seenThisHour) {
        $db->answers['SELECT 1 FROM zen_bot_triage_events'] = [['1' => '1']];
    }
    $row = array_merge(['b_count' => 1, 'm_count' => 1, 'a_count' => 0, 'am_count' => 0], $counts);
    $row['expires'] = $expires ?: null;
    $db->answers['SELECT c.b_count, c.m_count, c.a_count, c.am_count, b.expires'] = [$row];
    $GLOBALS['db'] = $db;
    $_SERVER['REMOTE_ADDR'] = $ip;
    $_SERVER['SCRIPT_NAME'] = $ajax ? '/ajax.php' : '/index.php';
    $_SERVER['REQUEST_URI'] = $ajax ? '/ajax.php?act=x&method=y' : '/index.php?main_page=index';
    $_SERVER['REQUEST_METHOD'] = 'GET';
    unset($_SERVER['BOT_TRIAGE_CLIENT_IP']);
    include bt_plugin_dir() . '/catalog/includes/init_includes/init_bot_triage_gate.php';
    return $db;
}

/** The counter write, without the random housekeeping DELETEs. */
function bt_counter_write(BtDb $db)
{
    return $db->matching('INSERT INTO zen_bot_triage_counters')[0] ?? '';
}

function bt_events(BtDb $db)
{
    return $db->matching('INSERT INTO zen_bot_triage_events');
}

/** What the lookup reads back for an address in PH's 203.0.113.0/24. */
function bt_ph_row()
{
    if (!class_exists('BotTriage', false)) {
        require bt_plugin_dir() . '/shared/BotTriage.php';
    }
    return ['code' => 'PH', 'ip_to' => BotTriage::range16('203.0.113.0/24')[1]];
}

if ($mode === 'watch') {
    section('what is counted');
    $db = bt_gate(VISITOR, false);
    $write = bt_counter_write($db);
    check('a page request writes the page windows only', strpos($write, 'b_count = IF(b_start > ') !== false && strpos($write, 'm_count = IF(m_start > ') !== false
        && strpos($write, 'a_count = IF') === false && strpos($write, 'am_count = IF') === false);
    check('a new counter row starts all four windows (page counts 1, ajax 0)', preg_match('~\(k, b_start, b_count, m_start, m_count, a_start, a_count, am_start, am_count\) VALUES \(\'203\.0\.113\.5\', (\d+), 1, \1, 1, \1, 0, \1, 0\)~', $write) === 1);
    $db = bt_gate(VISITOR, true);
    $write = bt_counter_write($db);
    check('an ajax.php call writes both ajax windows only', strpos($write, 'a_count = IF(a_start > ') !== false && strpos($write, 'am_count = IF(am_start > ') !== false
        && strpos($write, 'b_count = IF') === false && strpos($write, 'm_count = IF(m_start') === false);
    check('the ajax windows are 10 seconds and a minute', preg_match('~a_count = IF\(a_start > (\d+) - 10,~', $write) === 1 && preg_match('~am_count = IF\(am_start > (\d+) - 60,~', $write) === 1);
    check('a new row for an ajax call counts 1 in each ajax window and 0 pages', preg_match('~VALUES \(\'203\.0\.113\.5\', (\d+), 0, \1, 0, \1, 1, \1, 1\)~', $write) === 1);

    section('the ajax.php limits (watch mode: recorded, never refused)');
    $db = bt_gate(VISITOR, true, ['a_count' => 61, 'am_count' => 61]);
    $ev = bt_events($db);
    check('crossing 60 in 10 seconds is recorded as would_refuse ajax_limit', count($ev) === 1 && strpos($ev[0], "('would_refuse', 'ajax_limit'") !== false && strpos($ev[0], "'ajax 61 in 10 s, 61 in 60 s'") !== false);
    $db = bt_gate(VISITOR, true, ['a_count' => 30, 'am_count' => 121]);
    $ev = bt_events($db);
    check('a steady pace under it, but over 120 in a minute, is recorded as would_refuse ajax_minute_limit', count($ev) === 1 && strpos($ev[0], "('would_refuse', 'ajax_minute_limit'") !== false && strpos($ev[0], "'ajax 30 in 10 s, 121 in 60 s'") !== false);
    check('120 in a minute is still fine', bt_events(bt_gate(VISITOR, true, ['a_count' => 30, 'am_count' => 120])) === []);
    check('only the crossing is recorded, not every call after it', bt_events(bt_gate(VISITOR, true, ['a_count' => 30, 'am_count' => 122])) === []);
    check('watch mode never bans', bt_gate(VISITOR, true, ['a_count' => 61, 'am_count' => 121])->matching('zen_bot_triage_bans (') === []);
    check('ajax counts never trip the page limits', bt_events(bt_gate(VISITOR, false, ['b_count' => 5, 'm_count' => 5, 'a_count' => 500, 'am_count' => 900])) === []);

    section('the page limits');
    $ev = bt_events(bt_gate(VISITOR, false, ['b_count' => 21, 'm_count' => 21]));
    check('more than 20 in 10 seconds: would_refuse burst_limit', count($ev) === 1 && strpos($ev[0], "('would_refuse', 'burst_limit'") !== false);
    $ev = bt_events(bt_gate(VISITOR, false, ['b_count' => 10, 'm_count' => 61]));
    check('more than 60 in a minute: would_refuse minute_limit', count($ev) === 1 && strpos($ev[0], "('would_refuse', 'minute_limit'") !== false);
    check('20 and 60 are still fine', bt_events(bt_gate(VISITOR, false, ['b_count' => 20, 'm_count' => 60])) === []);

    section('who is never counted');
    check('a whitelisted address touches no table', bt_gate('198.51.100.7', true, ['a_count' => 999])->log === []);
    check('Googlebot, by Google\'s own published list, touches no table', bt_gate('66.249.66.1', false, ['b_count' => 999])->log === []);
    $db = bt_gate('192.0.2.66', false);
    check('a block-listed address is recorded (would_refuse blocklist) and not counted', count($db->matching("('would_refuse', 'blocklist'")) === 1 && bt_counter_write($db) === '');

    section('blocked countries and networks, none listed (the install default)');
    check('no lookup is made at all, so an empty list costs nothing', bt_gate(VISITOR, false)->matching('block_ranges') === []);

    foreach (['enforce-ajax-minute', 'enforce-page', 'enforce-banned', 'enforce-country', 'country-watch', 'country-signups'] as $child) {
        bt_run_self(__FILE__, $child);
    }
} elseif ($mode === 'country-watch') {
    section('a blocked country on the whole storefront, watch mode');
    $db = bt_gate(VISITOR, false, [], 0, bt_ph_row());
    $ev = bt_events($db);
    check('recorded as would_refuse blocked_country, naming the country', count($ev) === 1 && strpos($ev[0], "('would_refuse', 'blocked_country', '203.0.113.5', '203.0.113.5', 'country PH'") !== false);
    check('and not counted toward the rate limits', bt_counter_write($db) === '');
    check('recorded at most once an hour per address', bt_events(bt_gate(VISITOR, false, [], 0, bt_ph_row(), true)) === []);
    // Live run 3 found this: a signup refusal (same address, same reason) suppressed the storefront record.
    check('"once an hour" matches the event as well as the reason, so a signup refusal or a watch-mode record never hides it',
        count($db->matching("SELECT 1 FROM zen_bot_triage_events WHERE ip = '203.0.113.5' AND event = 'would_refuse' AND reason = 'blocked_country' AND created_at > DATE_SUB(NOW(), INTERVAL 1 HOUR) LIMIT 1")) === 1);
    check('the lookup is one read, keyed on the address as 16 bytes', count($db->matching("SELECT code, ip_to FROM zen_bot_triage_block_ranges WHERE kind = 'country' AND ip_from <= X'00000000000000000000ffffcb007105' ORDER BY ip_from DESC LIMIT 1")) === 1);
    $db = bt_gate(VISITOR, false, [], 0, ['code' => 'PH', 'ip_to' => BotTriage::range16('203.0.113.0/30')[1]]);
    check('a range that ends before the address is no match: counted as usual', bt_events($db) === [] && bt_counter_write($db) !== '');
    check('a country found but no longer listed is no match', bt_events(bt_gate(VISITOR, false, [], 0, ['code' => 'HK', 'ip_to' => BotTriage::range16('203.0.113.0/24')[1]])) === []);
    // Live run 3: a storewide block on the server's own country refused the store's own web cron.
    $_SERVER['SERVER_ADDR'] = VISITOR;
    $db = bt_gate(VISITOR, false, [], 0, bt_ph_row());
    unset($_SERVER['SERVER_ADDR']);
    check('the server calling its own store (a web cron) is never refused by the lists, and is still counted', bt_events($db) === [] && bt_counter_write($db) !== '');
    $db = bt_gate('127.0.0.1', false, [], 0, bt_ph_row());
    check('nor is a call over loopback', bt_events($db) === [] && bt_counter_write($db) !== '');
    $_SERVER['SERVER_ADDR'] = '198.51.100.250';
    check('another address on a server with a different address is still refused', count(bt_events(bt_gate(VISITOR, false, [], 0, bt_ph_row()))) === 1);
    unset($_SERVER['SERVER_ADDR']);
    check('a whitelisted address is never looked up', bt_gate('198.51.100.7', false, [], 0, bt_ph_row())->matching('block_ranges') === []);
    check('nor is a search engine (Googlebot, by its published list)', bt_gate('66.249.66.1', false, [], 0, bt_ph_row())->matching('block_ranges') === []);
    check('the network list is empty, so it is never looked up', bt_gate(VISITOR, false)->matching("kind = 'network'") === []);
} elseif ($mode === 'country-signups') {
    section('a blocked country for signups only');
    $db = bt_gate(VISITOR, false, [], 0, bt_ph_row());
    check('the gate never looks it up: browsing and guest checkout are untouched', $db->matching('block_ranges') === [] && bt_events($db) === [] && bt_counter_write($db) !== '');
} else {
    // Enforce: the gate exits on a refusal; report what it wrote as the request ends.
    register_shutdown_function(static function () use ($mode) {
        $db = $GLOBALS['db'];
        $out = ob_get_clean();
        section("enforce mode ($mode)");
        if ($mode === 'enforce-ajax-minute') {
            check('a steady ajax.php pace over 120 a minute is refused with the Too Many Requests page', strpos($out, '<title>Too Many Requests</title>') !== false);
            check('and banned, reason ajax_minute_limit, for 30 minutes', preg_match("~INSERT INTO zen_bot_triage_bans \(k, reason, expires, created_at, hits\) VALUES \('203\.0\.113\.5', 'ajax_minute_limit', (\d+), NOW\(\), 1\)~", implode("\n", $db->log), $m) === 1
                && abs((int)$m[1] - time() - 1800) <= 5);
            check('recorded as refused, and handed to AbuseIPDB as a block', count($db->matching("('refused', 'ajax_minute_limit'")) === 1 && count($db->matching("INSERT INTO zen_bot_triage_deferrals")) === 1);
        } elseif ($mode === 'enforce-page') {
            check('a page burst over 20 is refused', strpos($out, '<title>Too Many Requests</title>') !== false && count($db->matching("'burst_limit', ")) >= 2);
        } elseif ($mode === 'enforce-country') {
            check('a blocked country on the whole storefront gets the plain Not Available page', strpos($out, '<title>Not Available</title>') !== false
                && strpos($out, 'isn&#039;t available from your location or network') !== false && strpos($out, 'Too Many Requests') === false);
            check('recorded as refused blocked_country, with no ban and no count (nothing to wait out)', count($db->matching("('refused', 'blocked_country'")) === 1
                && $db->matching('zen_bot_triage_bans (') === [] && bt_counter_write($db) === '');
            check('and never reported to AbuseIPDB or handed over as a deferral', $db->matching('zen_bot_triage_deferrals') === []);
        } else {
            check('a banned address is refused before anything else is decided', strpos($out, '<title>Too Many Requests</title>') !== false && bt_events($db) === []);   // not any mention: 1 request in 50 also runs housekeeping's DELETE
        }
        bt_done("gate behaves ($mode)");
    });
    ob_start();
    if ($mode === 'enforce-ajax-minute') {
        bt_gate(VISITOR, true, ['a_count' => 30, 'am_count' => 121]);
    } elseif ($mode === 'enforce-page') {
        bt_gate(VISITOR, false, ['b_count' => 21, 'm_count' => 21]);
    } elseif ($mode === 'enforce-country') {
        bt_gate(VISITOR, false, [], 0, bt_ph_row());
    } else {
        bt_gate(VISITOR, false, ['b_count' => 2, 'm_count' => 2], time() + 600);
    }
    ob_end_clean();
    echo "  FAIL  the gate let a refused request through\n";
    echo "FAIL: the request was not stopped ($mode)\n";
    exit(1);
}

bt_done("gate behaves ($mode)");
