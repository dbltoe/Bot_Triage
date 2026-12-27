<?php
/**
 * The signup rules (auto.bot_triage_signup.php), driven through the notifier the way core's
 * create_account.php and Customer::create() drive them, against a fake database.
 *
 * Run with: enforce (default) | watch | relaxed | disabled | blocked | quiet
 *
 * Settings are constants, so each mode runs in its own process; the default run starts the others
 * and folds their results into its own.
 */

require __DIR__ . '/_bootstrap.php';

$mode = $argv[1] ?? 'enforce';
define('IS_ADMIN_FLAG', false);
define('DB_PREFIX', 'zen_');
define('BOT_TRIAGE_STATUS', $mode === 'disabled' ? 'false' : 'true');
define('BOT_TRIAGE_MODE', $mode === 'watch' ? 'watch' : 'enforce');
define('BOT_TRIAGE_SIGNUP_NETWORK', $mode === 'relaxed' ? 'off' : 'refuse');
define('BOT_TRIAGE_SIGNUP_MAX_PER_IP', $mode === 'relaxed' ? '0' : '3');
define('BOT_TRIAGE_SIGNUP_MAX_PER_NETWORK', $mode === 'relaxed' ? '0' : '10');
define('BOT_TRIAGE_SIGNUP_MIN_SECONDS', $mode === 'relaxed' ? '0' : '3');
define('BOT_TRIAGE_SIGNUP_QUIET', $mode === 'quiet' ? 'true' : 'false');
define('BOT_TRIAGE_WHITELIST', '20.0.0.99');
define('EXCLUDE_ADMIN_IP_FOR_MAINTENANCE', 'your IP (ADMIN), 20.0.0.98');
// "blocked": a country and a network listed, for signups only (the default Applies To).
define('BOT_TRIAGE_BLOCKED_COUNTRIES', $mode === 'blocked' ? 'PH' : '');
define('BOT_TRIAGE_BLOCKED_NETWORKS', $mode === 'blocked' ? 'AS64500' : '');
// No ABUSEIPDB_API_KEY: the shipped list alone decides, and nothing leaves the machine.

require bt_plugin_dir() . '/catalog/includes/classes/observers/auto.bot_triage_signup.php';
$lang = require bt_plugin_dir() . '/catalog/includes/languages/english/extra_definitions/lang.bot_triage.php';

// The real shipped list (core_check uses a small synthetic one instead).
const HOME = '203.0.113.5';    // TEST-NET-3: reserved for documentation, never anyone's network
const HOSTING = '20.0.0.1';    // Microsoft Azure

section("the shipped list (mode: $mode)");
check(HOME . ' is not a hosting network and ' . HOSTING . ' is', !BotTriage::inDatacenterList(HOME) && BotTriage::inDatacenterList(HOSTING) && BotTriage::inDatacenterList('20.0.0.99'));

/**
 * One create-account attempt: the validation notifier with the form's $error, then (if the form
 * passed) Customer::create()'s notifier with the new id. Returns [error, db, messages].
 * $formShownAgo: seconds since the form was shown in this session; null = never shown.
 * $antiSpam: the form's own spam flag, which core and OPC set (to '') before the notifier; null =
 * a form that has none. Like core, a raised flag ('spam') creates no account.
 */
function bt_signup($ip, $byIp = 0, $byNet = 0, $errorBefore = false, $newId = 42, array $countryRow = [], array $networkRow = [], $formShownAgo = 60, $antiSpam = '')
{
    if ($antiSpam === null) {
        unset($GLOBALS['antiSpam']);
    } else {
        $GLOBALS['antiSpam'] = $antiSpam;
    }
    $_SESSION = $formShownAgo === null ? [] : [BotTriage::FORM_SHOWN_KEY => time() - $formShownAgo];
    $db = new BtDb();
    if ($countryRow !== []) {
        $db->answers["FROM zen_bot_triage_block_ranges WHERE kind = 'country'"] = [$countryRow];
    }
    if ($networkRow !== []) {
        $db->answers["FROM zen_bot_triage_block_ranges WHERE kind = 'network'"] = [$networkRow];
    }
    $db->answers['SELECT SUM(ip ='] = [['by_ip' => (string)$byIp, 'by_net' => (string)$byNet]];
    $GLOBALS['db'] = $db;
    $GLOBALS['messageStack'] = new BtMessageStack();
    $_SERVER['REMOTE_ADDR'] = $ip;
    unset($_SERVER['BOT_TRIAGE_CLIENT_IP']);
    $_SERVER['HTTP_USER_AGENT'] = "Test'Agent";
    $_POST['email_address'] = "o'brien@example.invalid";
    BotTriage::$signupRowId = 0;
    base::$observers = [];
    new zcObserverBotTriageSignup();
    $notifier = new BtNotifier();
    $error = $errorBefore;
    $notifier->notify('NOTIFY_CREATE_ACCOUNT_VALIDATION_CHECK', [], $error);
    if ($error === false && ($GLOBALS['antiSpam'] ?? '') === '') {
        $notifier->notify('NOTIFY_MODULE_CREATE_ACCOUNT_ADDED_CUSTOMER_RECORD', ['customer_id' => $newId, 'customers_firstname' => 'x']);
    }
    return [$error, $db, $GLOBALS['messageStack']->messages];
}

function bt_attempt_row(BtDb $db)
{
    return $db->matching('INSERT INTO zen_bot_triage_signups')[0] ?? '';
}

if ($mode === 'enforce') {
    section('an ordinary signup (enforce mode)');
    [$error, $db] = bt_signup(HOME);
    $row = bt_attempt_row($db);
    check('the form goes through', $error === false);
    check('the attempt is recorded as accepted, with address, network and email', strpos($row, "'accepted', '', ''") !== false && strpos($row, "'203.0.113.5', '203.0.113.0/24', 'o\\'brien@example.invalid'") !== false);
    check('the email and user agent are escaped', strpos($row, "o\\'brien") !== false && strpos($row, "Test\\'Agent") !== false);
    check('it counts only accepted and watched attempts from this network in the last day', count($db->matching("WHERE network = '203.0.113.0/24' AND verdict IN ('accepted', 'would_refuse') AND created_at > DATE_SUB(NOW(), INTERVAL 1 DAY)")) === 1);
    check('the new account is tied to its attempt', count($db->matching('UPDATE zen_bot_triage_signups SET customers_id = 42 WHERE id = 1 LIMIT 1')) === 1);
    check('nothing else is written (no event for an ordinary signup)', $db->matching('zen_bot_triage_events') === []);

    section('from a hosting network');
    [$error, $db, $messages] = bt_signup(HOSTING);
    $row = bt_attempt_row($db);
    check('refused: the form\'s own $error is set, so core writes no account and sends no email', $error === true);
    check('recorded as refused, hosting_network, found in the shipped list', strpos($row, "'refused', 'hosting_network', 'list'") !== false);
    check('the visitor sees the VPN message on the create-account form', $messages === [['class' => 'create_account', 'message' => $lang['BOT_TRIAGE_SIGNUP_REFUSED'], 'type' => 'error']]);
    check('a signup_refused event goes to the Activity tab', count($db->matching("('signup_refused', 'hosting_network'")) === 1);
    check('no caps query is needed once the network decided it', $db->matching('SELECT SUM(ip =') === []);
    check('nothing tries to tie an account to it', $db->matching('UPDATE zen_bot_triage_signups') === []);

    section('the daily caps');
    [$error, $db, $messages] = bt_signup(HOME, 3, 3);
    check('a 4th account from one address in a day is refused (per_address_cap)', $error === true && strpos(bt_attempt_row($db), "'refused', 'per_address_cap'") !== false);
    check('with the "try again tomorrow" message', ($messages[0]['message'] ?? '') === $lang['BOT_TRIAGE_SIGNUP_TOO_MANY']);
    [$error, $db] = bt_signup(HOME, 2, 2);
    check('the 3rd is allowed', $error === false && strpos(bt_attempt_row($db), "'accepted'") !== false);
    [$error, $db] = bt_signup(HOME, 0, 10);
    check('an 11th from one network is refused (per_network_cap)', $error === true && strpos(bt_attempt_row($db), "'refused', 'per_network_cap'") !== false);
    [$error] = bt_signup(HOME, 0, 9);
    check('the 10th is allowed', $error === false);

    section('the form must be shown first (zencart#8073)');
    [$error, $db, $messages] = bt_signup(HOME, 0, 0, false, 42, [], [], null);
    check('a form sent without being shown in this session is refused (form_not_shown)', $error === true && strpos(bt_attempt_row($db), "'refused', 'form_not_shown', ''") !== false);
    check('with the "reload the page" message', $messages === [['class' => 'create_account', 'message' => $lang['BOT_TRIAGE_SIGNUP_RELOAD'], 'type' => 'error']]);
    check('the caps are not counted once it is refused', $db->matching('SELECT SUM(ip =') === []);
    [$error, $db] = bt_signup(HOME, 0, 0, false, 42, [], [], 1);
    check('sent 1 second after it was shown: refused (form_too_fast)', $error === true && strpos(bt_attempt_row($db), "'refused', 'form_too_fast', ''") !== false);
    [$error, $db] = bt_signup(HOME, 0, 0, false, 42, [], [], 3);
    check('sent 3 seconds after: accepted', $error === false && strpos(bt_attempt_row($db), "'accepted'") !== false);
    [$error] = bt_signup('20.0.0.99', 0, 0, false, 42, [], [], null);
    check('a whitelisted address never needs the form shown', $error === false);
    [$error] = bt_signup('20.0.0.98', 0, 0, false, 42, [], [], null);
    check('nor does an address on Zen Cart\'s maintenance list, even on a hosting network', $error === false);
    [$error] = bt_signup('20.0.0.9', 0, 0, false, 42, [], [], null);
    check('part of an address on that list gets no exemption', $error === true);

    section('when the form counts as shown');
    $GLOBALS['db'] = new BtDb();
    base::$observers = [];
    new zcObserverBotTriageSignup();
    $notifier = new BtNotifier();
    $_SESSION = [];
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $notifier->notify('NOTIFY_HEADER_START_CREATE_ACCOUNT');
    check('a GET of the Create Account page notes the time', is_int($_SESSION[BotTriage::FORM_SHOWN_KEY] ?? null) && abs(time() - $_SESSION[BotTriage::FORM_SHOWN_KEY]) <= 1);
    $_SESSION = [BotTriage::FORM_SHOWN_KEY => 1000];
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $notifier->notify('NOTIFY_HEADER_START_CREATE_ACCOUNT');
    check('a POST (the form sent, or shown again after an error) keeps the first time', $_SESSION[BotTriage::FORM_SHOWN_KEY] === 1000);
    $_SESSION = [];
    $notifier->notify('NOTIFY_HEADER_START_CREATE_ACCOUNT');
    check('and a POST never starts one, so posting straight in earns nothing', !isset($_SESSION[BotTriage::FORM_SHOWN_KEY]));
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $notifier->notify('NOTIFY_HEADER_START_LOGIN');
    check('a GET of the Login page (which carries the same form) counts too', is_int($_SESSION[BotTriage::FORM_SHOWN_KEY] ?? null));
    check('noting the time touches no table', $GLOBALS['db']->log === []);
    unset($_SERVER['REQUEST_METHOD']);

    section('what it leaves alone');
    [$error, $db, $messages] = bt_signup(HOSTING, 0, 0, true);
    check('a form core already refused is neither judged nor recorded', $error === true && $db->log === [] && $messages === []);
    [$error, $db] = bt_signup('20.0.0.99', 50, 50);
    check('a whitelisted address is accepted, even on a hosting network and over the caps', $error === false && strpos(bt_attempt_row($db), "'accepted', '', ''") !== false && $db->matching('SELECT SUM') === []);
    [$error, $db] = bt_signup('not-an-ip', 0, 0, false, 0);
    check('no usable address: the check judges and records nothing, and the form goes on', $error === false && $db->log === []);

    section('an account made some other way');
    $db = new BtDb();
    $GLOBALS['db'] = $db;
    $_SERVER['REMOTE_ADDR'] = HOME;
    unset($_SERVER['BOT_TRIAGE_CLIENT_IP']);
    BotTriage::$signupRowId = 0;
    base::$observers = [];
    new zcObserverBotTriageSignup();
    (new BtNotifier())->notify('NOTIFY_MODULE_CREATE_ACCOUNT_ADDED_CUSTOMER_RECORD', ['customer_id' => 77]);
    check('it gets a created_elsewhere row with its customer id (PayPal Express and the like)', strpos(bt_attempt_row($db), "VALUES (77, '203.0.113.5', '203.0.113.0/24', '', 'created_elsewhere'") !== false);

    bt_run_self(__FILE__, 'watch');
    bt_run_self(__FILE__, 'relaxed');
    bt_run_self(__FILE__, 'disabled');
    bt_run_self(__FILE__, 'blocked');
    bt_run_self(__FILE__, 'quiet');

    section('Refuse Signups Quietly off (the install default)');
    [$error] = bt_signup(HOSTING);
    check('a refusal sets the form\'s error and leaves its spam flag alone', $error === true && $GLOBALS['antiSpam'] === '');

    section('nothing listed (the install default)');
    check('no blocked-country or blocked-network lookup is made', bt_signup(HOME)[1]->matching('block_ranges') === []);
} elseif ($mode === 'blocked') {
    section('a blocked country and network, signups only, enforce mode');
    $ph = ['code' => 'PH', 'ip_to' => BotTriage::range16('203.0.113.0/24')[1]];
    [$error, $db, $messages] = bt_signup(HOME, 0, 0, false, 42, $ph);
    check('a signup from the blocked country is refused: no account, no email', $error === true && $db->matching('UPDATE zen_bot_triage_signups SET customers_id') === []);
    check('with the blocked-location message, not the VPN one', $messages === [['class' => 'create_account', 'message' => $lang['BOT_TRIAGE_SIGNUP_BLOCKED'], 'type' => 'error']]);
    check('recorded as refused blocked_country, and the event names the country', strpos(bt_attempt_row($db), "'refused', 'blocked_country', ''") !== false
        && count($db->matching("('signup_refused', 'blocked_country', '203.0.113.5', '203.0.113.5', 'o\\'brien@example.invalid (country PH)'")) === 1);
    check('the daily caps aren\'t even counted once it\'s refused', $db->matching('SELECT SUM(ip =') === []);
    [$error, $db] = bt_signup(HOME, 0, 0, false, 42, [], ['code' => '64500', 'ip_to' => BotTriage::range16('203.0.113.0/24')[1]]);
    check('a signup from the blocked network is refused as blocked_network', $error === true && strpos(bt_attempt_row($db), "'refused', 'blocked_network', ''") !== false
        && count($db->matching("(AS64500)'")) === 1);
    [$error, $db] = bt_signup(HOME, 0, 0, false, 42, ['code' => 'PH', 'ip_to' => BotTriage::range16('203.0.113.0/30')[1]]);
    check('an address past the end of the range found is not blocked', $error === false && strpos(bt_attempt_row($db), "'accepted'") !== false);
    [$error, $db] = bt_signup('20.0.0.99', 0, 0, false, 42, $ph);
    check('the whitelist wins: no lookup, accepted', $error === false && $db->matching('block_ranges') === []);
} elseif ($mode === 'quiet') {
    section('Refuse Signups Quietly on, enforce mode');
    [$error, $db, $messages] = bt_signup(HOSTING);
    check('a refusal raises the form\'s spam flag instead of its error, and says nothing', $error === false && $GLOBALS['antiSpam'] === 'spam' && $messages === []);
    check('so core makes no account and the attempt isn\'t tied to one', $db->matching('UPDATE zen_bot_triage_signups SET customers_id') === []);
    check('still recorded as refused, with its reason', strpos(bt_attempt_row($db), "'refused', 'hosting_network', 'list'") !== false
        && count($db->matching("('signup_refused', 'hosting_network'")) === 1);
    [$error, $db, $messages] = bt_signup(HOME, 0, 0, false, 42, [], [], null);
    check('form not shown: refused the same quiet way', $error === false && $GLOBALS['antiSpam'] === 'spam' && $messages === []
        && strpos(bt_attempt_row($db), "'refused', 'form_not_shown'") !== false);
    [$error, $db, $messages] = bt_signup(HOSTING, 0, 0, false, 42, [], [], 60, null);
    check('a form without the spam flag gets the usual refusal and message instead', $error === true && !array_key_exists('antiSpam', $GLOBALS)
        && $messages === [['class' => 'create_account', 'message' => $lang['BOT_TRIAGE_SIGNUP_REFUSED'], 'type' => 'error']]);
    [$error, $db] = bt_signup(HOME);
    check('an accepted signup leaves the flag alone and gets its account', $error === false && $GLOBALS['antiSpam'] === ''
        && count($db->matching('UPDATE zen_bot_triage_signups SET customers_id = 42')) === 1);
    [$error] = bt_signup(HOSTING, 0, 0, true);
    check('a form core already failed is left alone', $error === true && $GLOBALS['antiSpam'] === '');
} elseif ($mode === 'watch') {
    section('watch mode');
    [$error, $db, $messages] = bt_signup(HOSTING);
    check('a hosting-network signup goes through', $error === false && $messages === []);
    check('recorded as would_refuse, so the Suspect Accounts list can find it', strpos(bt_attempt_row($db), "'would_refuse', 'hosting_network', 'list'") !== false);
    check('a signup_would_refuse event goes to the Activity tab', count($db->matching("('signup_would_refuse', 'hosting_network'")) === 1);
    check('and the account is tied to its attempt', count($db->matching('UPDATE zen_bot_triage_signups SET customers_id = 42')) === 1);
    [$error, $db] = bt_signup(HOME, 3, 3);
    check('over a cap: goes through, recorded as would_refuse', $error === false && strpos(bt_attempt_row($db), "'would_refuse', 'per_address_cap'") !== false);
    [$error, $db] = bt_signup(HOME, 0, 0, false, 42, [], [], null);
    check('form not shown: goes through, recorded as would_refuse', $error === false && strpos(bt_attempt_row($db), "'would_refuse', 'form_not_shown'") !== false);
} elseif ($mode === 'relaxed') {
    section('network check off, caps 0 (no limit)');
    [$error, $db] = bt_signup(HOSTING, 99, 99);
    check('a hosting-network signup far over any cap is accepted', $error === false && strpos(bt_attempt_row($db), "'accepted', '', ''") !== false);
    check('and still recorded, so the Signups tab shows it', count($db->matching('INSERT INTO zen_bot_triage_signups')) === 1);
    [$error] = bt_signup(HOME, 0, 0, false, 42, [], [], null);
    check('Signup Form Seconds 0: a form never shown is accepted', $error === false);
} else {
    section('Bot Triage switched off');
    [$error, $db, $messages] = bt_signup(HOSTING, 99, 99);
    check('nothing is judged, recorded or shown', $error === false && $db->log === [] && $messages === []);
}

bt_done("signup rules behave (mode: $mode)");
