<?php
/**
 * The daily limits on Contact Us and Ask a Question (auto.bot_triage_messages.php), driven the way
 * core's two header_php.php files drive them: they set $error and $antiSpam at global scope, notify
 * ..._CAPTCHA_CHECK, and, only when the message is really going out, notify ..._ACTION.
 *
 * Run with: enforce (default) | watch | off | disabled | iponly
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
define('BOT_TRIAGE_WHITELIST', '203.0.113.99');
define('EXCLUDE_ADMIN_IP_FOR_MAINTENANCE', 'your IP (ADMIN), 203.0.113.98');
// The enforce run leaves both undefined, as on a store whose files are newer than its settings: 5 and 20.
if ($mode === 'off') {
    define('BOT_TRIAGE_MESSAGE_MAX_PER_IP', '0');
    define('BOT_TRIAGE_MESSAGE_MAX_PER_NETWORK', '0');
} elseif ($mode === 'iponly') {
    define('BOT_TRIAGE_MESSAGE_MAX_PER_IP', '2');
    define('BOT_TRIAGE_MESSAGE_MAX_PER_NETWORK', '0');
}

require bt_plugin_dir() . '/catalog/includes/classes/observers/auto.bot_triage_messages.php';
$lang = require bt_plugin_dir() . '/catalog/includes/languages/english/extra_definitions/lang.bot_triage.php';
const HOME = '203.0.113.5';

/**
 * One message, as core handles it. $valid: core's own checks of the name, email and text, which run
 * after the notifier. Returns [sent, error, db, messages].
 */
function bt_message($ip, $byIp = 0, $byNet = 0, $form = 'CONTACT_US', $valid = true, $error = false, $antiSpam = '', array $failures = [])
{
    $db = new BtDb();
    $db->answers['SELECT SUM(ip_key ='] = [['by_ip' => (string)$byIp, 'by_net' => (string)$byNet]];
    $db->failures = $failures;
    $GLOBALS['db'] = $db;
    $GLOBALS['messageStack'] = new BtMessageStack();
    $GLOBALS['error'] = $error;
    $GLOBALS['antiSpam'] = $antiSpam;
    $_SERVER['REMOTE_ADDR'] = $ip;
    unset($_SERVER['BOT_TRIAGE_CLIENT_IP']);
    $_POST = ['contactname' => 'Pat', 'email' => 'pat@example.invalid', 'enquiry' => 'Where is my order?'];
    BotTriage::$storageFailed = false;
    base::$observers = [];
    new zcObserverBotTriageMessages();
    $notifier = new BtNotifier();
    $notifier->notify('NOTIFY_' . $form . '_CAPTCHA_CHECK', $_POST);
    $sent = false;
    if ($valid && $GLOBALS['error'] === false && $GLOBALS['antiSpam'] === '') {
        $notifier->notify('NOTIFY_' . $form . '_ACTION', 0);
        $sent = true;
    }
    return [$sent, $GLOBALS['error'], $db, $GLOBALS['messageStack']->messages];
}

function bt_counted(BtDb $db)
{
    return $db->matching('INSERT INTO zen_bot_triage_messages');
}

if ($mode === 'enforce') {
    section('an ordinary message (enforce mode, 5 per address and 20 per network)');
    [$sent, $error, $db, $messages] = bt_message(HOME);
    check('it is sent, with nothing shown', $sent && $error === false && $messages === []);
    check('it is counted once, with its address, network, form and time', bt_counted($db) === ["INSERT INTO zen_bot_triage_messages (ip_key, network, form, created_at) VALUES ('203.0.113.5', '203.0.113.0/24', 'contact_us', NOW())"]);
    check('nothing about the message or its sender is stored', strpos(implode("\n", $db->log), 'example.invalid') === false && strpos(implode("\n", $db->log), 'Pat') === false
        && strpos(implode("\n", $db->log), 'order') === false);
    check('the count reads this network\'s last 24 hours', count($db->matching("WHERE network = '203.0.113.0/24' AND created_at > DATE_SUB(NOW(), INTERVAL 1 DAY)")) === 1);
    check('no event for an ordinary message', $db->matching('zen_bot_triage_events') === []);

    section('the limits');
    [$sent] = bt_message(HOME, 4, 4);
    check('the 5th from one address is sent', $sent);
    [$sent, $error, $db, $messages] = bt_message(HOME, 5, 5);
    check('the 6th is refused through the form\'s own $error, so core sends nothing', !$sent && $error === true);
    check('the form says so', $messages === [['class' => 'contact', 'message' => $lang['BOT_TRIAGE_MESSAGE_TOO_MANY'], 'type' => 'error']]);
    check('a refused message isn\'t counted', bt_counted($db) === []);
    check('the Activity tab gets message_refused, with the form and the counts', count($db->matching("('message_refused', 'per_address_cap', '203.0.113.5', '203.0.113.5', 'contact_us: 5 from this address, 5 from its network in 24 hours'")) === 1);
    check('and nobody is banned', $db->matching('zen_bot_triage_bans') === []);
    [$sent] = bt_message(HOME, 0, 19);
    check('the 20th from one network is sent', $sent);
    [$sent, $error, $db] = bt_message(HOME, 0, 20);
    check('the 21st is refused (per_network_cap)', !$sent && $error === true && count($db->matching("('message_refused', 'per_network_cap'")) === 1);

    section('Ask a Question');
    [$sent, , $db] = bt_message(HOME, 0, 0, 'ASK_A_QUESTION');
    check('it is counted in the same place, under its own form name', $sent && strpos(bt_counted($db)[0] ?? '', "'ask_a_question', NOW()") !== false);
    [$sent, $error, $db, $messages] = bt_message(HOME, 5, 5, 'ASK_A_QUESTION');
    check('and refused at the same limit, whichever form the earlier ones used', !$sent && $error === true && count($messages) === 1
        && strpos($db->matching('SELECT SUM(ip_key =')[0] ?? 'form', 'form') === false && count($db->matching("'ask_a_question: 5 from")) === 1);

    section('IPv6');
    [, , $db] = bt_message('2001:db8:1:2:aaaa::1');
    check('counted by /64, so changing address inside it doesn\'t help, and by /48 network', strpos(bt_counted($db)[0] ?? '', "'2001:db8:1:2::/64', '2001:db8:1::/48'") !== false
        && count($db->matching("SUM(ip_key = '2001:db8:1:2::/64')")) === 1);

    section('what it leaves alone');
    [$sent, , $db] = bt_message(HOME, 0, 0, 'CONTACT_US', false);
    check('a form core won\'t send (a mistyped email address) doesn\'t use one up', !$sent && bt_counted($db) === []);
    [, $error, $db, $messages] = bt_message(HOME, 9, 9, 'CONTACT_US', true, true);
    check('a form another check already refused is neither judged nor recorded', $error === true && $db->log === [] && $messages === []);
    [$sent, $error, $db, $messages] = bt_message(HOME, 9, 9, 'CONTACT_US', true, false, 'spam');
    check('nor one core took for spam, which it quietly drops', !$sent && $error === false && $db->log === [] && $messages === []);
    foreach (['203.0.113.99' => 'a whitelisted address', '203.0.113.98' => 'an address on Zen Cart\'s maintenance list'] as $ip => $who) {
        [$sent, , $db] = bt_message($ip, 99, 99);
        check("$who is never limited or counted", $sent && $db->log === []);
    }
    [$sent, , $db] = bt_message('not-an-ip', 99, 99);
    check('no usable address: the message goes through', $sent && $db->log === []);

    section('a missing table never stops a message');
    ini_set('error_log', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null');
    [$sent, $error, $db, $messages] = bt_message(HOME, 99, 99, 'CONTACT_US', true, false, '', ['bot_triage_messages' => [1146, "Table 'zen_bot_triage_messages' doesn't exist"]]);
    check('the message is sent, and the page isn\'t stopped', $sent && $error === false && $messages === [] && $db->died === false);
    check('the failure is remembered for the Status tab', BotTriage::$storageFailed === true);

    section('old counts');
    $gate = (string)file_get_contents(bt_plugin_dir() . '/catalog/includes/init_includes/init_bot_triage_gate.php');
    check('the gate\'s housekeeping removes counts older than two days, so a full day is always there to count',
        strpos($gate, 'TABLE_BOT_TRIAGE_MESSAGES . " WHERE created_at < DATE_SUB(NOW(), INTERVAL 2 DAY) LIMIT 500"') !== false);

    foreach (['watch', 'off', 'disabled', 'iponly'] as $other) {
        bt_run_self(__FILE__, $other);
    }
} elseif ($mode === 'watch') {
    section('watch mode');
    [$sent, $error, $db, $messages] = bt_message(HOME, 5, 5);
    check('over the limit: sent, with nothing shown', $sent && $error === false && $messages === []);
    check('recorded as message_would_refuse, and counted', count($db->matching("('message_would_refuse', 'per_address_cap'")) === 1 && count(bt_counted($db)) === 1);
} elseif ($mode === 'off') {
    section('both limits 0');
    [$sent, , $db] = bt_message(HOME, 99, 99);
    check('sent, and nothing is read or stored', $sent && $db->log === []);
} elseif ($mode === 'iponly') {
    section('2 per address, no network limit');
    check('the 3rd from one address is refused', bt_message(HOME, 2, 2)[0] === false);
    check('a network far over 20 is not', bt_message(HOME, 1, 99)[0] === true);
} else {
    section('Bot Triage switched off');
    [$sent, , $db] = bt_message(HOME, 99, 99);
    check('sent, and nothing is read or stored', $sent && $db->log === []);
}

bt_done("message limits behave (mode: $mode)");
