<?php
/**
 * The Plugin Manager installer: nine tables (counters in MEMORY only when the server offers it),
 * 32 settings that never overwrite what the store owner chose, the settings group, both admin
 * pages, the panel description, and an uninstall that leaves nothing behind.
 */

require __DIR__ . '/_bootstrap.php';

define('IS_ADMIN_FLAG', true);
define('DB_PREFIX', 'zen_');
define('TABLE_CONFIGURATION', 'zen_configuration');
define('TABLE_CONFIGURATION_GROUP', 'zen_configuration_group');
define('TABLE_PLUGIN_CONTROL', 'zen_plugin_control');
define('TABLE_ADMIN_PAGES', 'zen_admin_pages');
define('FILENAME_CONFIGURATION', 'configuration');
define('FILENAME_BOT_TRIAGE', 'bot_triage');

$GLOBALS['bt_pages'] = [];
$GLOBALS['bt_activity'] = [];
function zen_register_admin_page($key, $lang, $file, $params, $menu, $display, $sort)
{
    $GLOBALS['bt_pages'][$key] = compact('lang', 'file', 'params', 'menu', 'display');
}
function zen_deregister_admin_pages($keys)
{
    foreach ((array)$keys as $k) {
        unset($GLOBALS['bt_pages'][$k]);
    }
}
function zen_record_admin_activity($message, $severity)
{
    $GLOBALS['bt_activity'][] = [$message, $severity];
}

require __DIR__ . '/stubs/ScriptedInstallerBase.inc';
require bt_plugin_dir() . '/Installer/ScriptedInstaller.php';

/** admin_pages lookups (the manifest's Settings button) answer from the pages registered right now. */
class BtInstallerDb extends BtDb
{
    public function Execute($sql, $limit = null, $cache = false, $cachetime = 0, $remove = false)
    {
        if (stripos($sql, 'FROM zen_admin_pages') !== false && preg_match("~page_key = '([^']+)'~", $sql, $m)) {
            $this->log[] = preg_replace('/\s+/', ' ', trim($sql));
            $page = $GLOBALS['bt_pages'][$m[1]] ?? null;
            return new BtResult($page === null ? [] : [['main_page' => $page['file'], 'page_params' => $page['params']]]);
        }
        return parent::Execute($sql, $limit, $cache, $cachetime, $remove);
    }
}

class BtErrors
{
    public $errors = [];

    public function addError($s, $m, $f = false, $fr = '')
    {
        $this->errors[] = $m;
    }
}

function bt_db($memorySupport, $groupId = 106)
{
    $db = new BtInstallerDb();
    $db->answers = [
        'FROM information_schema.ENGINES' => $memorySupport === null ? [] : [['SUPPORT' => $memorySupport]],
        "configuration_group_title = 'Bot Triage'" => $groupId === 0 ? [] : [['configuration_group_id' => $groupId]],
    ];
    $GLOBALS['db'] = $db;
    $GLOBALS['bt_activity'] = [];
    return $db;
}

$tables = ['bot_triage_counters', 'bot_triage_bans', 'bot_triage_events', 'bot_triage_deferrals', 'bot_triage_signups', 'bot_triage_messages', 'bot_triage_ipinfo',
    'bot_triage_block_sources', 'bot_triage_block_ranges'];
$keys = ['BOT_TRIAGE_STATUS', 'BOT_TRIAGE_MODE', 'BOT_TRIAGE_PROXY_MODE', 'BOT_TRIAGE_PROXY_CUSTOM', 'BOT_TRIAGE_BURST_LIMIT',
    'BOT_TRIAGE_MINUTE_LIMIT', 'BOT_TRIAGE_AJAX_LIMIT', 'BOT_TRIAGE_AJAX_MINUTE_LIMIT', 'BOT_TRIAGE_BAN_MINUTES', 'BOT_TRIAGE_ON_LIMIT', 'BOT_TRIAGE_PASS_MINUTES',
    'BOT_TRIAGE_WHITELIST', 'BOT_TRIAGE_BLOCKLIST', 'BOT_TRIAGE_BLOCKED_COUNTRIES', 'BOT_TRIAGE_BLOCKED_COUNTRIES_SCOPE',
    'BOT_TRIAGE_BLOCKED_NETWORKS', 'BOT_TRIAGE_BLOCKED_NETWORKS_SCOPE', 'BOT_TRIAGE_BUYNOW_GUARD', 'BOT_TRIAGE_GUEST_CART_LINES', 'BOT_TRIAGE_SIGNUP_NETWORK',
    'BOT_TRIAGE_SIGNUP_MAX_PER_IP', 'BOT_TRIAGE_SIGNUP_MAX_PER_NETWORK', 'BOT_TRIAGE_MESSAGE_MAX_PER_IP', 'BOT_TRIAGE_MESSAGE_MAX_PER_NETWORK', 'BOT_TRIAGE_ABUSEIPDB_LOOKUP', 'BOT_TRIAGE_ABUSEIPDB_REPORT',
    'BOT_TRIAGE_ABUSEIPDB_REPORT_CAP', 'BOT_TRIAGE_KEEP_DAYS', 'BOT_TRIAGE_SIGNUP_KEEP_DAYS', 'BOT_TRIAGE_SECRET'];

/** The value an INSERT IGNORE gives a key (the third quoted value in the VALUES list). */
function bt_inserted_value(array $inserts, $key)
{
    foreach ($inserts as $sql) {
        if (preg_match("~VALUES \('(?:[^'\\\\]|\\\\.)*', '" . preg_quote($key, '~') . "', '((?:[^'\\\\]|\\\\.)*)'~", $sql, $m)) {
            return stripslashes($m[1]);
        }
    }
    return null;
}

section('install, MEMORY available');
$db = bt_db('YES');
$ok = (new ScriptedInstaller($db, new BtErrors()))->doInstall();
check('install succeeds', $ok === true);
$creates = $db->matching('CREATE TABLE IF NOT EXISTS');
check('nine tables, each CREATE TABLE IF NOT EXISTS', count($creates) === 9);
foreach ($tables as $t) {
    check("$t is created through its TABLE_ constant (with the store's prefix)", count($db->matching('CREATE TABLE IF NOT EXISTS zen_' . $t . ' (')) === 1);
}
$counter = $db->matching('CREATE TABLE IF NOT EXISTS zen_bot_triage_counters')[0] ?? '';
check('counters in MEMORY, with a BTREE index for the range clean-up', strpos($counter, 'ENGINE=MEMORY') !== false && strpos($counter, 'USING BTREE') !== false);
check('counters hold all four windows: page 10 s and minute, ajax 10 s and minute', preg_match('~b_start.*b_count.*m_start.*m_count.*a_start.*a_count.*am_start INT.*am_count SMALLINT~', $counter) === 1);
check('no old counters table found, so nothing is dropped', $db->matching('DROP') === []);
check('every other table is InnoDB', count(array_filter($creates, static function ($s) {
    return strpos($s, 'ENGINE=InnoDB') !== false;
})) === 8);
$messages = $db->matching('CREATE TABLE IF NOT EXISTS zen_bot_triage_messages')[0] ?? '';
check('the message counts hold the address, network, form and time, and nothing about the message or its sender',
    preg_match('~\(\s*id INT.*ip_key VARCHAR\(45\).*network VARCHAR.*form VARCHAR.*created_at DATETIME.*KEY idx_bt_network \(network, created_at\)~', $messages) === 1
    && preg_match('~email|name|enquiry|phone~i', $messages) === 0);
$ranges = $db->matching('CREATE TABLE IF NOT EXISTS zen_bot_triage_block_ranges')[0] ?? '';
check('blocked-country/network ranges are 16-byte addresses keyed for "last range starting at or below"',
    preg_match('~ip_from BINARY\(16\) NOT NULL,\s*ip_to BINARY\(16\) NOT NULL,.*PRIMARY KEY \(kind, ip_from\)~s', $ranges) === 1);
$deferrals = $db->matching('CREATE TABLE IF NOT EXISTS zen_bot_triage_deferrals')[0] ?? '';
check('the deferrals table has the columns AbuseIPDB reads (ip, decision, reason, occurred_at, defer_count)',
    preg_match('~\(\s*ip VARCHAR.*decision VARCHAR.*reason VARCHAR.*occurred_at DATETIME.*defer_count INT~', $deferrals) === 1);

$inserts = $db->matching('INSERT IGNORE INTO zen_configuration ');
check('32 settings, each INSERT IGNORE so a saved value survives', count($inserts) === 32);
check('the message limits install at 5 per address and 20 per network',
    bt_inserted_value($inserts, 'BOT_TRIAGE_MESSAGE_MAX_PER_IP') === '5' && bt_inserted_value($inserts, 'BOT_TRIAGE_MESSAGE_MAX_PER_NETWORK') === '20');
check('no country or network is blocked at install, and both lists apply to signups only until the owner says otherwise',
    bt_inserted_value($inserts, 'BOT_TRIAGE_BLOCKED_COUNTRIES') === '' && bt_inserted_value($inserts, 'BOT_TRIAGE_BLOCKED_NETWORKS') === ''
    && bt_inserted_value($inserts, 'BOT_TRIAGE_BLOCKED_COUNTRIES_SCOPE') === 'signups' && bt_inserted_value($inserts, 'BOT_TRIAGE_BLOCKED_NETWORKS_SCOPE') === 'signups');
foreach ($keys as $k) {
    check("$k is created once", count(array_filter($inserts, static function ($s) use ($k) {
        return strpos($s, "'" . $k . "'") !== false;
    })) === 1);
}
check('it installs switched on, in WATCH mode', bt_inserted_value($inserts, 'BOT_TRIAGE_STATUS') === 'true' && bt_inserted_value($inserts, 'BOT_TRIAGE_MODE') === 'watch');
check('reporting to AbuseIPDB is OFF by default', bt_inserted_value($inserts, 'BOT_TRIAGE_ABUSEIPDB_REPORT') === 'false');
check('forwarded headers are never believed by default (proxy none)', bt_inserted_value($inserts, 'BOT_TRIAGE_PROXY_MODE') === 'none');
check('the limits are the S8 defaults: 20 / 60, ajax 60 / 120, ban 30 minutes',
    bt_inserted_value($inserts, 'BOT_TRIAGE_BURST_LIMIT') === '20' && bt_inserted_value($inserts, 'BOT_TRIAGE_MINUTE_LIMIT') === '60'
    && bt_inserted_value($inserts, 'BOT_TRIAGE_AJAX_LIMIT') === '60' && bt_inserted_value($inserts, 'BOT_TRIAGE_AJAX_MINUTE_LIMIT') === '120'
    && bt_inserted_value($inserts, 'BOT_TRIAGE_BAN_MINUTES') === '30');
check('the guest cart limit is off by default', bt_inserted_value($inserts, 'BOT_TRIAGE_GUEST_CART_LINES') === '0');
$secret = (string)bt_inserted_value($inserts, 'BOT_TRIAGE_SECRET');
check('the human-check key is 48 random hex characters, masked in the list view',
    preg_match('~^[0-9a-f]{48}$~', $secret) === 1 && strpos($db->matching("'BOT_TRIAGE_SECRET'")[0] ?? '', "'zen_cfg_password_display'") !== false);
$db2 = bt_db('YES');
(new ScriptedInstaller($db2, new BtErrors()))->doInstall();
check('a second install generates a different key (and INSERT IGNORE keeps the first)', bt_inserted_value($db2->matching('INSERT IGNORE INTO zen_configuration '), 'BOT_TRIAGE_SECRET') !== $secret);
check('the metadata UPDATEs never touch configuration_value', array_filter($db->matching('UPDATE zen_configuration SET'), static function ($s) {
    return stripos($s, 'configuration_value') !== false;
}) === []);
check('every setting title is Title Case (each word capitalized, short words aside)', (static function () use ($inserts) {
    foreach ($inserts as $sql) {
        preg_match("~VALUES \('((?:[^'\\\\]|\\\\.)*)'~", $sql, $m);
        foreach (preg_split('~[\s(]+~', stripslashes($m[1])) as $w) {
            if ($w !== '' && ctype_lower($w[0]) && !in_array($w, ['a', 'an', 'and', 'as', 'at', 'by', 'for', 'from', 'in', 'is', 'of', 'on', 'or', 'per', 'the', 'to', 'ajax.php'], true)) {
                echo "          not Title Case: {$m[1]}\n";
                return false;
            }
        }
    }
    return true;
})());
check('the group already existed, so no second group is made', $db->matching('INSERT INTO zen_configuration_group') === []);
check('Configuration > Bot Triage is registered with this group', ($GLOBALS['bt_pages']['configBotTriage'] ?? []) == ['lang' => 'BOX_CONFIGURATION_BOT_TRIAGE', 'file' => 'FILENAME_CONFIGURATION', 'params' => 'gID=106', 'menu' => 'configuration', 'display' => 'Y']);
check('Tools > Bot Triage is registered', ($GLOBALS['bt_pages']['toolsBotTriage'] ?? []) == ['lang' => 'BOX_TOOLS_BOT_TRIAGE', 'file' => 'FILENAME_BOT_TRIAGE', 'params' => '', 'menu' => 'tools', 'display' => 'Y']);
check('the ReadMe page is not registered (reached by cmd, gated by its own superuser check)', !isset($GLOBALS['bt_pages']['botTriageReadme']) && count($GLOBALS['bt_pages']) === 2);
$saved = $db->matching('UPDATE zen_plugin_control SET description');
check('the panel description is saved once, for this plugin only', count($saved) === 1 && strpos($saved[0], "WHERE unique_key = 'BotTriage' LIMIT 1") !== false);
check('after the pages are registered, so it has the Settings button for this group', isset($saved[0]) && strpos($saved[0], '>Settings</a>') !== false && strpos($saved[0], 'index.php?cmd=configuration&amp;gID=106') !== false);
check('the admin activity log says it starts in Watch mode', count(array_filter($GLOBALS['bt_activity'], static function ($a) {
    return strpos($a[0], 'Watch mode') !== false;
})) === 1);

section('install, MEMORY not offered');
foreach (['NO' => 'NO', 'DISABLED' => 'DISABLED', 'no engine row' => null] as $label => $support) {
    $db = bt_db($support);
    (new ScriptedInstaller($db, new BtErrors()))->doInstall();
    check("counters fall back to InnoDB ($label)", strpos($db->matching('CREATE TABLE IF NOT EXISTS zen_bot_triage_counters')[0] ?? '', 'ENGINE=InnoDB') !== false);
}
$db = bt_db('DEFAULT');
(new ScriptedInstaller($db, new BtErrors()))->doInstall();
check('DEFAULT support counts as available', strpos($db->matching('CREATE TABLE IF NOT EXISTS zen_bot_triage_counters')[0] ?? '', 'ENGINE=MEMORY') !== false);

section('first install on a store without the group');
class BtFreshDb extends BtInstallerDb
{
    public $groupMade = false;

    public function Execute($sql, $limit = null, $cache = false, $cachetime = 0, $remove = false)
    {
        if (stripos($sql, 'INSERT INTO zen_configuration_group') !== false) {
            $this->groupMade = true;
            $this->answers["configuration_group_title = 'Bot Triage'"] = [['configuration_group_id' => 77]];
        }
        return parent::Execute($sql, $limit, $cache, $cachetime, $remove);
    }
}
$db = new BtFreshDb();
$db->answers = ['FROM information_schema.ENGINES' => [['SUPPORT' => 'YES']]];
$GLOBALS['db'] = $db;
(new ScriptedInstaller($db, new BtErrors()))->doInstall();
check('the group is created once, with plain SQL', $db->groupMade && count($db->matching('INSERT INTO zen_configuration_group')) === 1);
check('its sort order is set to its own id, as core does', count($db->matching('UPDATE zen_configuration_group SET sort_order = 77 WHERE configuration_group_id = 77')) === 1);
check('the settings go in the new group', count($db->matching(', 77, ')) >= 24 && ($GLOBALS['bt_pages']['configBotTriage']['params'] ?? '') === 'gID=77');

section('a database refusal stops the install');
class BtFailingDb extends BtInstallerDb
{
    public function Execute($sql, $limit = null, $cache = false, $cachetime = 0, $remove = false)
    {
        parent::Execute($sql, $limit, $cache, $cachetime, $remove);
        if (stripos($sql, 'CREATE TABLE IF NOT EXISTS zen_bot_triage_events') !== false) {
            return false;
        }
        return new BtResult(stripos($sql, 'information_schema') !== false ? [['SUPPORT' => 'YES']] : []);
    }
}
$db = new BtFailingDb();
$GLOBALS['db'] = $db;
$GLOBALS['bt_pages'] = [];
$ok = (new ScriptedInstaller($db, new BtErrors()))->doInstall();
check('install reports failure', $ok === false);
check('and stops there: no settings, no pages', $db->matching('INSERT IGNORE INTO zen_configuration') === [] && $GLOBALS['bt_pages'] === []);

section('upgrade');
$db = bt_db('YES');
(new ScriptedInstaller($db, new BtErrors()))->doUpgrade('v1.0.0');
check('an upgrade re-runs the idempotent install: tables IF NOT EXISTS, settings INSERT IGNORE', count($db->matching('CREATE TABLE IF NOT EXISTS')) === 9 && count($db->matching('INSERT IGNORE INTO zen_configuration ')) === 32);
check('it drops and deletes nothing', $db->matching('DROP') === [] && $db->matching('DELETE') === []);
$db = bt_db('YES');
(new ScriptedInstaller($db, new BtErrors()))->doUpgrade('v1.0.1');
check('from v1.0.1: the settings 1.1.0 added (Signup Form Seconds, Refuse Signups Quietly) go in, the rest kept by INSERT IGNORE',
    count($db->matching("'BOT_TRIAGE_SIGNUP_MIN_SECONDS'")) >= 1 && count($db->matching("'BOT_TRIAGE_SIGNUP_QUIET'")) >= 1
    && count($db->matching('INSERT IGNORE INTO zen_configuration ')) === 32 && $db->matching('DROP') === []);

section('upgrading while the old version\'s BotTriage class is loaded');
// Plugin Manager's upgrade runs on an admin page that has already loaded the old version's
// shared/BotTriage.php, so the installer must not need anything only the new class knows.
$installerFile = bt_plugin_dir() . '/Installer/ScriptedInstaller.php';
$out = bt_child('require ' . var_export(__DIR__ . '/_bootstrap.php', true) . ';'
    . 'define("IS_ADMIN_FLAG", true); define("DB_PREFIX", "zen_"); define("TABLE_CONFIGURATION", "zen_configuration"); define("TABLE_CONFIGURATION_GROUP", "zen_configuration_group");'
    . 'function zen_register_admin_page() {} function zen_deregister_admin_pages() {}'
    . 'class BotTriage { const VERSION = "1.0.0"; public static function defineTables(): void { if (!defined("TABLE_BOT_TRIAGE_BANS")) { define("TABLE_BOT_TRIAGE_BANS", DB_PREFIX . "bot_triage_bans"); } } }'
    . 'class BtErrors { public function addError($s, $m, $f = false, $fr = "") {} }'
    . 'BotTriage::defineTables();'
    . 'require ' . var_export(__DIR__ . '/stubs/ScriptedInstallerBase.inc', true) . '; require ' . var_export($installerFile, true) . ';'
    . '$db = new BtDb(); $db->answers = ["configuration_group_title" => [["configuration_group_id" => 106]]]; $GLOBALS["db"] = $db;'
    . '$ok = (new ScriptedInstaller($db, new BtErrors()))->doUpgrade("v1.0.0");'
    . '$made = []; foreach ($db->matching("CREATE TABLE IF NOT EXISTS") as $s) { preg_match("~EXISTS (\\S+) ~", $s, $m); $made[] = $m[1]; } sort($made);'
    . 'echo ($ok === true ? "OK " : "FAILED ") . implode(",", $made);');
$want = array_map(static function ($t) {
    return 'zen_' . $t;
}, $tables);
sort($want);
check('every table is still made, with no warning', $out === 'OK ' . implode(',', $want));
if ($out !== 'OK ' . implode(',', $want)) {
    echo '          ' . substr($out, 0, 400) . "\n";
}
check('the installer never uses the BotTriage class', preg_match('~BotTriage::|shared/BotTriage~', (string)preg_replace('~/\*.*?\*/|//[^\n]*~s', '', (string)file_get_contents($installerFile))) === 0);
require_once bt_plugin_dir() . '/shared/BotTriage.php';
preg_match_all("~'(TABLE_BOT_TRIAGE_[A-Z_]+)' => '([a-z_]+)'~", (string)file_get_contents(bt_plugin_dir() . '/shared/BotTriage.php'), $classTables);
check('its table list and names match the class\'s', $classTables[1] !== [] && array_diff($classTables[1], ScriptedInstaller::TABLES) === [] && array_diff(ScriptedInstaller::TABLES, $classTables[1]) === []
    && array_map('constant', $classTables[1]) === array_map(static function ($t) {
        return 'zen_' . $t;
    }, $classTables[2]));

section('a counters table from before the per-minute ajax window');
$columns = static function (array $names) {
    return array_map(static function ($n) {
        return ['COLUMN_NAME' => $n];
    }, $names);
};
$db = bt_db('YES');
$db->answers = ['FROM information_schema.COLUMNS' => $columns(['k', 'b_start', 'b_count', 'm_start', 'm_count', 'a_start', 'a_count'])] + $db->answers;
(new ScriptedInstaller($db, new BtErrors()))->doUpgrade('v1.0.0');
$drop = array_keys(array_filter($db->log, static function ($s) {
    return strpos($s, 'DROP TABLE IF EXISTS zen_bot_triage_counters') !== false;
}));
$create = array_keys(array_filter($db->log, static function ($s) {
    return strpos($s, 'CREATE TABLE IF NOT EXISTS zen_bot_triage_counters') !== false;
}));
check('it is dropped (only running counts) and made again with am_start and am_count', count($drop) === 1 && count($create) === 1 && $drop[0] < $create[0]
    && strpos($db->log[$create[0]], 'am_count') !== false);
check('and no other table is dropped', count($db->matching('DROP')) === 1);
$db = bt_db('YES');
$db->answers = ['FROM information_schema.COLUMNS' => $columns(['k', 'b_start', 'b_count', 'm_start', 'm_count', 'a_start', 'a_count', 'am_start', 'am_count'])] + $db->answers;
(new ScriptedInstaller($db, new BtErrors()))->doUpgrade('v1.0.0');
check('a current counters table is left alone', $db->matching('DROP') === []);

section('uninstall');
check('(both pages are registered going in)', isset($GLOBALS['bt_pages']['configBotTriage'], $GLOBALS['bt_pages']['toolsBotTriage']));
$db = bt_db('YES');
(new ScriptedInstaller($db, new BtErrors()))->doUninstall();
check('the settings and the group are deleted by group id', count($db->matching('DELETE FROM zen_configuration WHERE configuration_group_id = 106')) === 1 && count($db->matching('DELETE FROM zen_configuration_group WHERE configuration_group_id = 106')) === 1);
check('and any BOT_TRIAGE_ setting left outside the group', count($db->matching("DELETE FROM zen_configuration WHERE configuration_key LIKE 'BOT\\_TRIAGE\\_%'")) === 1);
foreach ($tables as $t) {
    check("$t is dropped", count($db->matching('DROP TABLE IF EXISTS zen_' . $t)) === 1);
}
check('both admin pages are deregistered', $GLOBALS['bt_pages'] === []);
$saved = $db->matching('UPDATE zen_plugin_control SET description');
check('the panel description is saved again, now without the Settings button', count($saved) === 1 && strpos($saved[0], 'Settings</a>') === false && strpos($saved[0], '>GitHub</a>') !== false);
$db = bt_db('YES', 0);
(new ScriptedInstaller($db, new BtErrors()))->doUninstall();
check('with the group already gone, it still drops the tables and stray settings', count($db->matching('DROP TABLE IF EXISTS')) === 9 && count($db->matching("configuration_key LIKE 'BOT")) === 1);

bt_done('installer behaves');
