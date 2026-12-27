<?php
/**
 * Bot Triage -- Tools > Bot Triage.
 *
 * Tabs: Status (what's set up and what's missing), Activity (refusals and would-refusals),
 * Bans (lift one), Lists (whitelist, block list, .htaccess lines), Signups (every create-account
 * attempt), Suspect Accounts (no orders, few logins, flagged at signup or many saved addresses; export, then remove).
 *
 * Reached only as index.php?cmd=bot_triage, which loads the admin bootstrap first; the guard below
 * answers an empty 404 if this file is requested directly on a server that ignores zc_plugins'
 * .htaccess. Every change is a POST carrying the admin securityToken with action= in the URL, the
 * combination core's init_sessions.php checks.
 *
 * @package  BotTriage
 * @license  https://www.gnu.org/licenses/old-licenses/gpl-2.0.html GNU General Public License v2.0
 */

if (!defined('IS_ADMIN_FLAG')) {
    http_response_code(404);
    exit;
}
require 'includes/application_top.php';
if (!class_exists('BotTriage', false)) {
    require_once __DIR__ . '/../shared/BotTriage.php';
}
// English for any wording a translation leaves out (Zen Cart 1.5.8 and 2.0 have no fallback).
BotTriage::defineMissing(__DIR__ . '/includes/languages/english/lang.bot_triage.php');
BotTriage::defineTables();

$btH = static function ($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
};
// For href / formaction values from zen_href_link(), which in the admin already returns '&amp;'.
// Escaping that again sent '&amp;tab=lists' to the server, so every tab button opened Status (and
// the Settings button hit a core fatal). Decoding first escapes exactly once, whatever core did.
$btHref = static function ($url) {
    return htmlspecialchars(htmlspecialchars_decode((string)$url, ENT_QUOTES), ENT_QUOTES, 'UTF-8');
};
// A visitor's address, as a link to Hurricane Electric's free lookup page (bgp.he.net), which shows
// the AS number and owner of the network it belongs to: what the Lists tab's Networks field takes.
// The address leaves the store only when the owner clicks. Anything that isn't a single address
// (empty, a range) stays plain text.
$btIp = static function ($ip) use ($btH) {
    $ip = (string)$ip;
    if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
        return $btH($ip);
    }
    return '<a class="bt-ip" href="https://bgp.he.net/ip/' . rawurlencode($ip) . '" target="_blank" rel="noopener noreferrer" aria-label="'
        . $btH(sprintf(BT_LOOKUP_LINK, $ip) . ' ' . BT_NEW_WINDOW) . '">' . $btH($ip) . '</a>';
};
$btTab =isset($_GET['tab']) && in_array($_GET['tab'], ['status', 'activity', 'bans', 'lists', 'signups', 'suspects'], true) ? $_GET['tab'] : 'status';
$btAction = isset($_GET['action']) && is_string($_GET['action']) ? $_GET['action'] : '';
$btUrl = static function ($tab, $extra = '') {
    return zen_href_link(FILENAME_BOT_TRIAGE, 'tab=' . $tab . ($extra !== '' ? '&' . $extra : ''));
};
$btIsPost = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';

// ---------------------------------------------------------------- actions (POST only)

if ($btIsPost && $btAction === 'unban') {
    $btKey = trim(BotTriage::reqString($_POST['k'] ?? ''));
    if ($btKey !== '' && strlen($btKey) <= 45) {
        BotTriage::q("DELETE FROM " . TABLE_BOT_TRIAGE_BANS . " WHERE k = '" . BotTriage::esc($btKey) . "' LIMIT 1");
        BotTriage::q("DELETE FROM " . TABLE_BOT_TRIAGE_COUNTERS . " WHERE k = '" . BotTriage::esc($btKey) . "' LIMIT 1");
        $messageStack->add_session(sprintf(BT_UNBANNED, $btH($btKey)), 'success');
    }
    zen_redirect($btUrl('bans'));
}

// The Status tab's way out for an owner the storefront turned away: the admin is never refused,
// so add the address this admin request comes from to the whitelist (an IPv6 address as its /64,
// the same block a ban covers, since phones and home routers change the rest of the address) and
// lift any ban on it. The address is the server's view of this request, never anything posted.
// Refused when Bot Triage is off (its real-visitor step hasn't run, so the address may be a
// proxy's) or when the address is a proxy's: a Cloudflare edge, or one of the trusted proxies.
// Whitelisting a proxy would let every visitor behind it through.
$btMeProblem = static function (string $ip): string {
    if (!BotTriage::enabled()) {
        return BT_MODE_OFF;
    }
    if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
        return BT_NO_ADDRESS;
    }
    if (BotTriage::isProxy($ip)) {
        return BT_WHITELIST_ME_PROXY;
    }
    return '';
};
if ($btIsPost && $btAction === 'whitelist_me') {
    $btMe = BotTriage::clientIp();
    $btWhy = $btMeProblem($btMe);
    if ($btWhy !== '') {
        $messageStack->add_session($btWhy, 'error');
        zen_redirect($btUrl('status'));
    }
    $btMeKey = BotTriage::key($btMe);
    $btList = BotTriage::listSetting('BOT_TRIAGE_WHITELIST');
    if (BotTriage::ipInList($btMe, $btList)) {
        $messageStack->add_session(sprintf(BT_ALREADY_WHITELISTED, htmlspecialchars($btMe, ENT_QUOTES, 'UTF-8')), 'caution');
        zen_redirect($btUrl('status'));
    }
    $btList[] = $btMeKey;
    $db->Execute(
        "UPDATE " . TABLE_CONFIGURATION . " SET configuration_value = '" . $db->prepare_input(implode("\n", array_unique($btList))) . "', last_modified = NOW()
          WHERE configuration_key = 'BOT_TRIAGE_WHITELIST' LIMIT 1"
    );
    BotTriage::q("DELETE FROM " . TABLE_BOT_TRIAGE_BANS . " WHERE k = '" . BotTriage::esc($btMeKey) . "' LIMIT 1");
    BotTriage::q("DELETE FROM " . TABLE_BOT_TRIAGE_COUNTERS . " WHERE k = '" . BotTriage::esc($btMeKey) . "' LIMIT 1");
    zen_record_admin_activity('Bot Triage: own address added to the whitelist.', 'info');
    $messageStack->add_session(sprintf(BT_WHITELISTED_ME, htmlspecialchars($btMeKey, ENT_QUOTES, 'UTF-8')), 'success');
    zen_redirect($btUrl('status'));
}

if ($btIsPost && $btAction === 'save_lists') {
    $btSkipped = [];
    foreach (['BOT_TRIAGE_WHITELIST' => 'whitelist', 'BOT_TRIAGE_BLOCKLIST' => 'blocklist'] as $btCfg => $btField) {
        $btClean = [];
        foreach (preg_split('/[\s,;]+/', html_entity_decode(BotTriage::reqString($_POST[$btField] ?? ''), ENT_QUOTES, 'UTF-8')) ?: [] as $btEntry) {
            if ($btEntry === '') {
                continue;
            }
            if (BotTriage::validEntry($btEntry)) {
                $btClean[] = $btEntry;
            } else {
                $btSkipped[] = $btEntry;
            }
        }
        $db->Execute(
            "UPDATE " . TABLE_CONFIGURATION . " SET configuration_value = '" . $db->prepare_input(implode("\n", array_unique($btClean))) . "', last_modified = NOW()
              WHERE configuration_key = '" . $btCfg . "' LIMIT 1"
        );
    }
    zen_record_admin_activity('Bot Triage: whitelist / block list saved.', 'info');
    $messageStack->add_session(BT_SAVED_LISTS, 'success');
    if ($btSkipped !== []) {
        $messageStack->add_session(sprintf(BT_SKIPPED_ENTRIES, $btH(implode(', ', array_slice(array_unique($btSkipped), 0, 20)))), 'warning');
    }
    zen_redirect($btUrl('lists'));
}

if ($btIsPost && ($btAction === 'save_blocks' || $btAction === 'refresh_blocks')) {
    @set_time_limit(300);   // each listed country or network is two downloads
    $btSaveCfg = static function ($key, $value) use ($db) {
        $db->Execute(
            "UPDATE " . TABLE_CONFIGURATION . " SET configuration_value = '" . $db->prepare_input($value) . "', last_modified = NOW()
              WHERE configuration_key = '" . $db->prepare_input($key) . "' LIMIT 1"
        );
    };
    if ($btAction === 'save_blocks') {
        $btSkipped = [];
        foreach (['country' => 'BOT_TRIAGE_BLOCKED_COUNTRIES', 'network' => 'BOT_TRIAGE_BLOCKED_NETWORKS'] as $btKind => $btCfg) {
            [$btCodes, $btBad] = BotTriage::parseCodes(html_entity_decode(BotTriage::reqString($_POST[$btKind . '_codes'] ?? ''), ENT_QUOTES, 'UTF-8'), $btKind);
            $btSkipped = array_merge($btSkipped, $btBad);
            $btSaveCfg($btCfg, implode(', ', $btKind === 'country' ? $btCodes : array_map(static function ($c) {
                return 'AS' . $c;
            }, $btCodes)));
            $btScope = ($_POST[$btKind . '_scope'] ?? '') === 'storewide' ? 'storewide' : 'signups';
            $btSaveCfg($btCfg . '_SCOPE', $btScope);
        }
        if ($btSkipped !== []) {
            $messageStack->add_session(sprintf(BT_SKIPPED_CODES, $btH(implode(', ', array_slice(array_unique($btSkipped), 0, 20)))), 'warning');
        }
    }
    // The settings were just written: read them back fresh, not from this request's constants.
    $btFresh = $db->Execute(
        "SELECT configuration_key, configuration_value FROM " . TABLE_CONFIGURATION . "
          WHERE configuration_key IN ('BOT_TRIAGE_BLOCKED_COUNTRIES', 'BOT_TRIAGE_BLOCKED_NETWORKS')"
    );
    $btValues = [];
    foreach ($btFresh as $btRow) {
        $btValues[$btRow['configuration_key']] = (string)$btRow['configuration_value'];
    }
    $btFailed = [];
    foreach (['country' => 'BOT_TRIAGE_BLOCKED_COUNTRIES', 'network' => 'BOT_TRIAGE_BLOCKED_NETWORKS'] as $btKind => $btCfg) {
        foreach (BotTriage::syncBlocks($btKind, $btAction === 'refresh_blocks', $btValues[$btCfg] ?? '') as $btCode => $btWhy) {
            $btFailed[] = BotTriage::blockLabel($btKind, $btCode) . ': ' . $btWhy;
        }
    }
    zen_record_admin_activity('Bot Triage: blocked countries / networks ' . ($btAction === 'save_blocks' ? 'saved' : 'refreshed') . '.', 'info');
    $messageStack->add_session($btAction === 'save_blocks' ? BT_SAVED_BLOCKS : BT_REFRESHED_BLOCKS, 'success');
    if ($btFailed !== []) {
        $messageStack->add_session(sprintf(BT_BLOCK_FAILED, $btH(implode('; ', $btFailed))), 'error');
    }
    zen_redirect($btUrl('lists'));
}

if ($btIsPost && ($btAction === 'export' || $btAction === 'remove')) {
    $btIds = [];
    foreach ((array)($_POST['cid'] ?? []) as $btId) {
        if ((int)$btId > 0) {
            $btIds[] = (int)$btId;
        }
    }
    if ($btIds === []) {
        $messageStack->add_session(BT_NOTHING_SELECTED, 'caution');
        zen_redirect($btUrl('suspects'));
    }
    // Always save the list first: the removal step never runs without its export.
    $btRows = $db->Execute(
        "SELECT c.customers_id, c.customers_firstname, c.customers_lastname, c.customers_email_address, c.customers_telephone,
                ci.customers_info_date_account_created, ci.customers_info_number_of_logons, s.ip, s.network, s.datacenter, s.verdict, s.reason,
                (SELECT COUNT(*) FROM " . TABLE_ADDRESS_BOOK . " ab WHERE ab.customers_id = c.customers_id) AS addresses
           FROM " . TABLE_CUSTOMERS . " c
           LEFT JOIN " . TABLE_CUSTOMERS_INFO . " ci ON ci.customers_info_id = c.customers_id
           LEFT JOIN " . TABLE_BOT_TRIAGE_SIGNUPS . " s ON s.customers_id = c.customers_id
          WHERE c.customers_id IN (" . implode(',', $btIds) . ")"
    );
    $btDir = defined('DIR_FS_LOGS') ? DIR_FS_LOGS : DIR_FS_CATALOG . 'logs';
    // The file is named from one of two fixed words, never from the request value.
    $btFileKind = ($btAction === 'remove') ? 'remove' : 'export';
    $btFile = rtrim($btDir, '/') . '/bot_triage_' . $btFileKind . '_' . date('Ymd_His') . '.csv';
    $btFh = fopen($btFile, 'w');
    $btExported = 0;
    if ($btFh !== false) {
        fputcsv($btFh, ['customers_id', 'firstname', 'lastname', 'email', 'telephone', 'created', 'logons', 'signup_ip', 'network', 'datacenter', 'verdict', 'reason', 'addresses'], ',', '"', '');
        foreach ($btRows as $btRow) {
            // Names and emails are whatever the signup typed: a cell starting with = + - @ (or a
            // tab or return) would run as a formula in a spreadsheet, so it's quoted as text.
            fputcsv($btFh, array_map(static function ($btCell) {
                $btCell = (string)$btCell;
                return ($btCell !== '' && strpos("=+-@\t\r", $btCell[0]) !== false) ? "'" . $btCell : $btCell;
            }, array_values($btRow)), ',', '"', '');   // explicit separators: PHP 8.4+ deprecates the default escape
            $btExported++;
        }
        fclose($btFh);
    }
    $btShort = str_replace(DIR_FS_CATALOG, '', $btFile);
    if ($btAction === 'export' || $btFh === false) {
        $messageStack->add_session(sprintf(BT_EXPORTED, $btExported, $btH($btShort)), $btFh === false ? 'error' : 'success');
        zen_redirect($btUrl('suspects'));
    }
    if (!class_exists('Customer')) {
        require_once DIR_FS_CATALOG . DIR_WS_CLASSES . 'Customer.php';
    }
    $btRemoved = 0;
    foreach ($btIds as $btId) {
        // Only accounts that still have no orders: the list is checked again at removal time.
        $btOrders = $db->Execute("SELECT COUNT(*) AS n FROM " . TABLE_ORDERS . " WHERE customers_id = " . $btId);
        if ((int)$btOrders->fields['n'] > 0) {
            continue;
        }
        // Zen Cart's own delete leaves the account's mail in the email archive (the welcome email,
        // carrying whatever name the bot typed). email_archive has no customer id, so it's matched
        // by the account's address; an account with orders never gets here.
        $btEmail = $db->Execute("SELECT customers_email_address FROM " . TABLE_CUSTOMERS . " WHERE customers_id = " . $btId . " LIMIT 1");
        if ($btEmail->EOF) {
            // The account is already gone (removed in another tab, say). Zen Cart 3.0.0's Customer
            // class dies with a TypeError when asked to delete an account that isn't there.
            continue;
        }
        if (!$btEmail->EOF && $btEmail->fields['customers_email_address'] !== '') {
            $db->Execute("DELETE FROM " . TABLE_EMAIL_ARCHIVE . " WHERE email_to_address = '" . BotTriage::esc((string)$btEmail->fields['customers_email_address']) . "'");
        }
        // Zen Cart 3.0.0's Customer class (strict types) dies with a TypeError when it loads an
        // account whose default address isn't one of its own: it repairs the default with the id
        // as a string. The account is about to be deleted, so point the default at one of its
        // addresses first.
        $db->Execute(
            "UPDATE " . TABLE_CUSTOMERS . " c
                SET c.customers_default_address_id = (SELECT MIN(ab.address_book_id) FROM " . TABLE_ADDRESS_BOOK . " ab WHERE ab.customers_id = c.customers_id)
              WHERE c.customers_id = " . $btId . "
                AND EXISTS (SELECT 1 FROM " . TABLE_ADDRESS_BOOK . " ab2 WHERE ab2.customers_id = c.customers_id)
                AND NOT EXISTS (SELECT 1 FROM " . TABLE_ADDRESS_BOOK . " ab3 WHERE ab3.customers_id = c.customers_id AND ab3.address_book_id = c.customers_default_address_id)"
        );
        $btCustomer = new Customer($btId);
        $btCustomer->delete(false, false);
        $btRemoved++;
    }
    zen_record_admin_activity('Bot Triage: removed ' . $btRemoved . ' suspect account(s); list saved to ' . $btShort, 'warning');
    $messageStack->add_session(sprintf(BT_REMOVED, $btRemoved, $btH($btShort)), 'success');
    zen_redirect($btUrl('suspects'));
}

// ---------------------------------------------------------------- data for the page

$btSettingsLink = '';
$btPage = $db->Execute("SELECT page_params FROM " . TABLE_ADMIN_PAGES . " WHERE page_key = 'configBotTriage' LIMIT 1");
if (!$btPage->EOF) {
    $btSettingsLink = zen_href_link(FILENAME_CONFIGURATION, $btPage->fields['page_params']);
}
$btPluginRow = static function ($key) use ($db) {
    $row = $db->Execute("SELECT status, version FROM " . TABLE_PLUGIN_CONTROL . " WHERE unique_key = '" . $db->prepare_input($key) . "' LIMIT 1");
    return $row->EOF ? null : ['status' => (int)$row->fields['status'], 'version' => (string)$row->fields['version']];
};
?>
<!doctype html>
<html <?php echo HTML_PARAMS; ?>>
<head>
<?php require DIR_WS_INCLUDES . 'admin_html_head.php'; ?>
<style>
  /* WCAG 2.2 AAA contrast (7:1) for every color pair this page sets, at rest and on hover/focus/press.
     Admin Bootstrap 3's own button colors are 4.56:1 (primary), 3.96:1 (danger), 1.95:1 (warning). */
  .bt-tabs a { margin: 0 4px 4px 0; }
  .bt-table td, .bt-table th { vertical-align: top; }
  .bt-ok { color: #0a5c2b; font-weight: bold; }    /* 8.14:1 on white, 7.74:1 on a striped row */
  .bt-warn { color: #8a1c00; font-weight: bold; }  /* 9.35:1 on white, 8.88:1 on a striped row */
  .bt-pre { white-space: pre; overflow-x: auto; font-family: monospace; font-size: inherit; color: #333; background: #f6f6f6; padding: 8px; border: 1px solid #ccc; border-radius: 0; }  /* 11.69:1 */
  .bt-admin .btn-primary,
  .bt-admin .btn-primary:focus,
  .bt-admin .btn-primary.focus { color: #fff; background-color: #1f4e79; border-color: #173a5a; }  /* 8.66:1 */
  .bt-admin .btn-primary:hover,
  .bt-admin .btn-primary:active,
  .bt-admin .btn-primary.active,
  .bt-admin .btn-primary:active:hover,
  .bt-admin .btn-primary:active:focus,
  .bt-admin .btn-primary.active:hover,
  .bt-admin .btn-primary.active:focus { color: #fff; background-color: #173a5a; border-color: #0f2a42; }  /* 11.74:1 */
  .bt-admin .btn-danger,
  .bt-admin .btn-danger:focus,
  .bt-admin .btn-danger.focus { color: #fff; background-color: #9b1c1c; border-color: #7a1515; }  /* 8.15:1 */
  .bt-admin .btn-danger:hover,
  .bt-admin .btn-danger:active,
  .bt-admin .btn-danger:active:hover,
  .bt-admin .btn-danger:active:focus { color: #fff; background-color: #7a1515; border-color: #5c1010; }  /* 10.79:1 */
  .bt-admin a:focus-visible,
  .bt-admin .btn:focus-visible,
  .bt-admin input:focus-visible,
  .bt-admin select:focus-visible,
  .bt-admin textarea:focus-visible,
  .bt-admin [tabindex="0"]:focus-visible { outline: 3px solid #1f4e79; outline-offset: 2px; }
  .bt-sr { position: absolute; width: 1px; height: 1px; padding: 0; margin: -1px; overflow: hidden; clip: rect(0, 0, 0, 0); white-space: nowrap; border: 0; }
  /* WCAG 2.5.5 Target Size (AAA): every button, link, checkbox and menu is at least 44 x 44 px. */
  .bt-admin .btn { display: inline-flex; align-items: center; justify-content: center; min-height: 44px; min-width: 44px; vertical-align: middle; }
  .bt-admin td a:not(.btn) { display: inline-flex; align-items: center; justify-content: center; min-height: 44px; min-width: 44px; }
  .bt-admin select.form-control { min-height: 44px; }
  .bt-hit { display: inline-flex; align-items: center; justify-content: center; min-height: 44px; min-width: 44px; margin: 0; cursor: pointer; }
  .bt-hit input[type="checkbox"] { width: 20px; height: 20px; margin: 0; cursor: pointer; }
  /* Status: two columns at 14px, line height 1.5 (WCAG 1.4.8); one column below 992px. */
  .bt-status { columns: 2; column-gap: 40px; font-size: 14px; line-height: 1.5; color: #333; margin: 0 0 20px; }
  .bt-status-item { break-inside: avoid; display: grid; grid-template-columns: minmax(0, 2fr) minmax(0, 3fr); align-items: baseline; gap: 0 16px; padding: 6px 0; border-bottom: 1px solid #ccc; }
  .bt-status dt { font-weight: bold; }
  .bt-status dd { margin: 0; }
  .bt-status-note { display: block; }
  .bt-lib { display: inline-flex; align-items: center; min-height: 44px; vertical-align: middle; color: #0b3d91; text-decoration: underline; }  /* 10.04:1 */
  .bt-lib:hover, .bt-lib:focus { color: #072a66; text-decoration: underline; }  /* 13.71:1 */
  @media (max-width: 991px) { .bt-status { columns: 1; } }
</style>
</head>
<body>
<?php require DIR_WS_INCLUDES . 'header.php'; ?>
<main class="container-fluid bt-admin">
  <h1><?php echo HEADING_TITLE; ?></h1>
  <p>
    <?php
    if (!BotTriage::enabled()) {
        echo '<span class="bt-warn">' . BT_MODE_OFF . '</span>';
    } elseif (BotTriage::enforcing()) {
        echo '<span class="bt-ok">' . BT_MODE_ENFORCE . '</span>';
    } else {
        echo '<span class="bt-warn">' . BT_MODE_WATCH . '</span>';
    }
    if ($btSettingsLink !== '') {
        echo ' <a class="btn btn-default btn-sm" href="' . $btHref($btSettingsLink) . '">' . BT_BUTTON_SETTINGS . '</a>';
    }
    ?>
  </p>
  <nav class="bt-tabs" aria-label="<?php echo $btH(BT_TABS_LABEL); ?>">
    <?php
    foreach (['status' => BT_TAB_STATUS, 'activity' => BT_TAB_ACTIVITY, 'bans' => BT_TAB_BANS, 'lists' => BT_TAB_LISTS, 'signups' => BT_TAB_SIGNUPS, 'suspects' => BT_TAB_SUSPECTS] as $btId => $btLabel) {
        echo '<a class="btn ' . ($btId === $btTab ? 'btn-primary" aria-current="page' : 'btn-default') . '" href="' . $btHref($btUrl($btId)) . '">' . $btLabel . '</a>';
    }
    ?>
  </nav>
<?php
// A table that may scroll sideways on a narrow screen: a named region that takes keyboard focus,
// so it can be scrolled without a mouse.
$btTableOpen = static function ($label) use ($btH) {
    return '<div class="table-responsive" role="region" tabindex="0" aria-label="' . $btH($label) . '"><table class="table table-striped bt-table">';
};
// Column headings; one given as [text] is read out by screen readers but not shown (a column of
// buttons or checkboxes).
$btCols = static function (array $cols) use ($btH) {
    $out = '<thead><tr>';
    foreach ($cols as $col) {
        $out .= '<th scope="col">' . (is_array($col) ? '<span class="bt-sr">' . $btH($col[0]) . '</span>' : $btH($col)) . '</th>';
    }
    return $out . '</tr></thead>';
};
// ---------------------------------------------------------------- Status
if ($btTab === 'status') {
    $btRows = [];
    $btMode = (string)BotTriage::cfg('BOT_TRIAGE_PROXY_MODE', 'none');
    $btRows[] = ['Proxy in Front of This Store', $btH($btMode), ''];
    $btMe = BotTriage::clientIp();
    $btWhy = $btMeProblem($btMe);
    if ($btWhy === BT_WHITELIST_ME_PROXY) {
        $btMeNote = BT_WHITELIST_ME_PROXY;
    } elseif ($btWhy !== '') {
        $btMeNote = '';
    } elseif (BotTriage::ipInList($btMe, BotTriage::listSetting('BOT_TRIAGE_WHITELIST'))) {
        $btMeNote = BT_ON_WHITELIST;
    } elseif (BotTriage::onMaintenanceList($btMe)) {
        $btMeNote = BT_ON_MAINTENANCE_LIST;
    } else {
        $btMeNote = zen_draw_form('bt_whitelist_me', FILENAME_BOT_TRIAGE, 'tab=status&action=whitelist_me', 'post')
            . '<button type="submit" class="btn btn-default btn-sm">' . BT_BUTTON_WHITELIST_ME . '</button> '
            . BT_WHITELIST_ME_HELP . '</form>';
    }
    $btRows[] = ['Your Address as Bot Triage Sees It', $btH($btMe) . (isset($_SERVER['BOT_TRIAGE_PEER_IP']) ? ' (through proxy ' . $btH($_SERVER['BOT_TRIAGE_PEER_IP']) . ')' : ''), $btMeNote];
    if (defined('TRUSTED_PROXIES')) {
        $btTp = TRUSTED_PROXIES;
        $btTpEmpty = is_array($btTp) ? $btTp === [] : trim((string)$btTp) === '';
        if ($btMode !== 'none' && $btTpEmpty) {
            $btRows[] = ['Zen Cart TRUSTED_PROXIES', '<span class="bt-warn">empty</span>', 'This Zen Cart decides the visitor address itself, before plugins load. Behind a proxy, add your proxy\'s addresses to TRUSTED_PROXIES in includes/configure.php (and admin/includes/configure.php if you have one), or order addresses and Who\'s Online will show the proxy. Bot Triage\'s own checks already use the right address.'];
        } else {
            $btRows[] = ['Zen Cart TRUSTED_PROXIES', $btTpEmpty ? 'empty' : 'set', ''];
        }
    }
    // Every plugin this tab names links to its Plugins Library page (a new window, so the admin stays open).
    // On screen it reads "Plugins Library" beside the result; its full name says which plugin and that
    // it opens a new window.
    $btLib = static function ($name, $slug) use ($btH) {
        return '<a class="bt-lib" href="https://www.zen-cart.com/plugins/' . $slug . '" target="_blank" rel="noopener noreferrer" aria-label="'
            . $btH(sprintf(BT_LIBRARY_LINK, $name) . ' ' . BT_NEW_WINDOW) . '">' . BT_LIBRARY_TEXT . '</a>';
    };
    // The other plugins' rows are kept apart and listed last, together, at the foot of the second column.
    $btPlugins = [];
    $btAbuse = $btPluginRow('AbuseIPDB');
    if ($btAbuse === null || $btAbuse['status'] !== 1) {
        $btPlugins[] = ['AbuseIPDB Plugin', 'not installed', 'Recommended alongside Bot Triage (Zen Cart 2.2.2 and later): reputation and country blocking.', $btLib('AbuseIPDB', 'abuseipdb-vb2371')];
    } else {
        $btDefer = BotTriage::on('ABUSEIPDB_EXTERNAL_TRIAGE_DEFER');
        $btOwner = class_exists('AbuseIpdbDeferralHelper', false) && defined('AbuseIpdbDeferralHelper::OWNER') ? AbuseIpdbDeferralHelper::OWNER : '';
        $btPlugins[] = ['AbuseIPDB Plugin', $btH($btAbuse['version']) . ', key ' . (BotTriage::abuseIpdbKey() !== '' ? 'set' : '<span class="bt-warn">not set</span>'), '', $btLib('AbuseIPDB', 'abuseipdb-vb2371')];
        $btPlugins[] = ['AbuseIPDB "Defer to External Triage"', $btDefer ? '<span class="bt-ok">on</span>' : '<span class="bt-warn">off</span>',
            ($btOwner !== 'BotTriage' ? '<span class="bt-warn">Another plugin provides the companion class, so Bot Triage stands back.</span> ' : '') . ($btDefer ? '' : 'Turn it on (Configuration, AbuseIPDB) so AbuseIPDB skips lookups for visitors Bot Triage has already handled.')];
    }
    $btPlugins[] = ['Cloudflare Turnstile Keys', BotTriage::turnstileKeys() !== [] ? '<span class="bt-ok">set</span>' : 'not set',
        BotTriage::turnstileKeys() !== [] ? '' : 'Without the free Cloudflare Turnstile plugin and its keys, a crossed limit is refused instead of sent to the human check.', $btLib('Cloudflare Turnstile', 'cloudflare-turnstile')];
    $btFraud = $btPluginRow('FraudScreen');
    $btPlugins[] = ['Fraud Screen Plugin', ($btFraud !== null && $btFraud['status'] === 1) ? 'installed' : 'not installed', 'Card testing at checkout is Fraud Screen\'s job, not Bot Triage\'s.', $btLib('Fraud Screen', 'fraud-screen')];
    // Access Blocker is found by its Plugin Manager entry or, for a copy installed before it was an
    // encapsulated plugin, by its own settings.
    $btAccess = $btPluginRow('AccessBlocker');
    $btAccessOn = ($btAccess !== null && $btAccess['status'] === 1) || defined('ACCESSBLOCK_VERSION');
    $btAccessVersion = $btAccess !== null && $btAccess['status'] === 1 ? $btAccess['version'] : (defined('ACCESSBLOCK_VERSION') ? (string)ACCESSBLOCK_VERSION : '');
    $btPlugins[] = ['Access Blocker Plugin',
        $btAccessOn ? $btH(trim('installed ' . $btAccessVersion)) . (defined('ACCESSBLOCK_ENABLED') ? ', ' . (ACCESSBLOCK_ENABLED === 'true' ? 'enabled' : 'disabled') : '') : 'not installed',
        'Not needed for country or network blocking: Bot Triage\'s Lists tab does that, with no key.',
        $btLib('Access Blocker', 'access-blocker-a-pseudo-recaptcha-vb2237')];
    foreach (['country' => 'Blocked Countries', 'network' => 'Blocked Networks'] as $btKind => $btLabel) {
        $btCodes = BotTriage::blockCodes($btKind);
        if ($btCodes === []) {
            $btRows[] = [$btLabel, 'none', ''];
            continue;
        }
        $btMissing = [];
        foreach ($btCodes as $btCode) {
            $btHave = $db->Execute("SELECT 1 FROM " . TABLE_BOT_TRIAGE_BLOCK_SOURCES . " WHERE kind = '$btKind' AND code = '" . $db->prepare_input($btCode) . "' LIMIT 1");
            if ($btHave->EOF) {
                $btMissing[] = BotTriage::blockLabel($btKind, $btCode);
            }
        }
        $btRows[] = [$btLabel, $btH(implode(', ', array_map(static function ($c) use ($btKind) {
            return $btKind === 'country' ? $c : 'AS' . $c;
        }, $btCodes))) . ' (' . (BotTriage::blockScope($btKind) === 'storewide' ? 'whole storefront' : 'signups only') . ')',
            $btMissing === [] ? '' : '<span class="bt-warn">Not downloaded, so not blocked: ' . $btH(implode(', ', $btMissing)) . '. On the Lists tab, check that each code is right (a country\'s two letters, or a network\'s AS number), then press Save and Download.</span>'];
    }
    $btRows[] = ['Prevent Spider Sessions', $btH(BotTriage::cfg('SESSION_BLOCK_SPIDERS', '?')), ''];
    $btZc = (defined('PROJECT_VERSION_MAJOR') ? PROJECT_VERSION_MAJOR : '') . '.' . (defined('PROJECT_VERSION_MINOR') ? PROJECT_VERSION_MINOR : '');
    $btRows[] = ['Core buy_now Referer Guard', version_compare(preg_replace('/[^0-9.]/', '', $btZc), '2.2.1', '>=') ? 'in core (2.2.1+)' : 'provided by Bot Triage', ''];
    $btNews = (string)BotTriage::cfg('ACCOUNT_NEWSLETTER_STATUS', '1');
    $btRows[] = ['Newsletter Checkbox at Signup', $btNews === '2' ? '<span class="bt-warn">pre-checked</span>' : 'not pre-checked',
        $btNews === '2' ? 'Set Configuration, Customer Details, Show Newsletter Checkbox to 1 (Display Unchecked): bot accounts otherwise join your mailing list, and pre-checked boxes break some regulations.' : ''];
    $btRows[] = ['Web Server', $btH($_SERVER['SERVER_SOFTWARE'] ?? 'unknown'), ''];
    $btEngine = $db->Execute("SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '" . $db->prepare_input(TABLE_BOT_TRIAGE_COUNTERS) . "' LIMIT 1");
    $btRows[] = ['Counter Table', $btEngine->EOF ? '?' : $btH($btEngine->fields['ENGINE']), ''];
    // The storefront's own tables. They fall behind the files when a newer copy is uploaded over an
    // install of the same version (Plugin Manager then never runs the upgrade), and the storefront
    // notes any query of its that failed (BotTriage::q()), rewriting the note every 10 minutes
    // while it lasts.
    $btColumns = $db->Execute("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '" . $db->prepare_input(TABLE_BOT_TRIAGE_COUNTERS) . "'");
    $btHave = [];
    foreach ($btColumns as $btColumn) {
        $btHave[] = strtolower((string)($btColumn['COLUMN_NAME'] ?? ''));
    }
    $btMissingColumns = array_diff(['k', 'b_start', 'b_count', 'm_start', 'm_count', 'a_start', 'a_count', 'am_start', 'am_count'], $btHave);
    $btNoteFile = BotTriage::storageNoteFile();
    $btNote = ($btNoteFile !== '' && is_file($btNoteFile) && (int)filemtime($btNoteFile) > time() - 86400) ? trim((string)file_get_contents($btNoteFile)) : '';
    $btReinstall = 'In Modules, Plugin Manager, Uninstall Bot Triage and Install it again (uninstalling also removes its settings and records).';
    if ($btMissingColumns !== []) {
        $btRows[] = ['Storage Tables', '<span class="bt-warn">out of date</span>', 'Bot Triage\'s tables are older than its files, which happens when a newer copy is uploaded over an install of the same version. The storefront lets every visitor through unchecked until this is fixed. ' . $btReinstall];
    } elseif ($btNote !== '') {
        $btRows[] = ['Storage Tables', '<span class="bt-warn">a query failed</span>', 'In the last 24 hours a storefront query of Bot Triage\'s failed, and visitors were let through unchecked while it lasted. The latest: <code>' . $btH($btNote) . '</code> If it names a missing table or column: ' . $btReinstall];
    } else {
        $btRows[] = ['Storage Tables', '<span class="bt-ok">working</span>', ''];
    }
    $btCrawlers = 0;
    foreach (BotTriage::data('crawlers') as $btList) {
        $btCrawlers += is_array($btList) ? count($btList) : 0;
    }
    $btDc = BotTriage::data('datacenters');
    $btRows[] = ['Shipped Lists', $btCrawlers . ' search-engine ranges, ' . (count($btDc['v4'] ?? []) + count($btDc['v6'] ?? [])) . ' hosting-network ranges',
        ($btCrawlers === 0 ? '<span class="bt-warn">The search-engine list is empty, so no crawler is exempt.</span>' : '')];
    $btRows = array_merge($btRows, $btPlugins);
    // A two-column list (one column on a narrow screen), so the whole status fits on one screen:
    // each check, its result with the plugin's Plugins Library link beside it, then what to do.
    echo '<dl class="bt-status">';
    foreach ($btRows as $btR) {
        echo '<div class="bt-status-item"><dt>' . $btH($btR[0]) . '</dt><dd><span class="bt-status-result">' . $btR[1]
            . (isset($btR[3]) ? ' <span aria-hidden="true">&middot;</span> ' . $btR[3] : '') . '</span>'
            . ($btR[2] !== '' ? '<span class="bt-status-note">' . $btR[2] . '</span>' : '') . '</dd></div>';
    }
    echo '</dl>';
}

// ---------------------------------------------------------------- Activity
if ($btTab === 'activity') {
    $btSummary = $db->Execute(
        "SELECT event, reason, COUNT(*) AS n, COUNT(DISTINCT ip_key) AS keys_n FROM " . TABLE_BOT_TRIAGE_EVENTS . "
          WHERE created_at > DATE_SUB(NOW(), INTERVAL 1 DAY) GROUP BY event, reason ORDER BY n DESC"
    );
    echo '<h2>Last 24 Hours</h2>' . $btTableOpen('Last 24 Hours') . $btCols(['Event', 'Reason', 'Count', 'Addresses']) . '<tbody>';
    if ($btSummary->EOF) {
        echo '<tr><td colspan="4">' . BT_NONE . '</td></tr>';
    }
    foreach ($btSummary as $btRow) {
        echo '<tr><td>' . $btH($btRow['event']) . '</td><td>' . $btH($btRow['reason']) . '</td><td>' . (int)$btRow['n'] . '</td><td>' . (int)$btRow['keys_n'] . '</td></tr>';
    }
    echo '</tbody></table></div>';
    $btEvents = $db->Execute("SELECT * FROM " . TABLE_BOT_TRIAGE_EVENTS . " ORDER BY id DESC LIMIT 200");
    echo '<h2>Latest 200</h2>' . $btTableOpen('Latest 200') . $btCols(['When', 'Event', 'Reason', 'Address', 'Detail', 'Page', 'User Agent']) . '<tbody>';
    if ($btEvents->EOF) {
        echo '<tr><td colspan="7">' . BT_NONE . '</td></tr>';
    }
    foreach ($btEvents as $btRow) {
        echo '<tr><td>' . $btH($btRow['created_at']) . '</td><td>' . $btH($btRow['event']) . '</td><td>' . $btH($btRow['reason']) . '</td><td>' . $btIp($btRow['ip'])
            . '</td><td>' . $btH($btRow['detail']) . '</td><td>' . $btH(substr($btRow['page'], 0, 80)) . '</td><td>' . $btH(substr($btRow['user_agent'], 0, 80)) . '</td></tr>';
    }
    echo '</tbody></table></div>';
}

// ---------------------------------------------------------------- Bans
if ($btTab === 'bans') {
    $btBans = $db->Execute("SELECT * FROM " . TABLE_BOT_TRIAGE_BANS . " WHERE expires > " . time() . " ORDER BY expires DESC LIMIT 500");
    echo $btTableOpen(BT_TAB_BANS) . $btCols(['Address', 'Reason', 'Until', 'Hits', [BT_COL_ACTION]]) . '<tbody>';
    if ($btBans->EOF) {
        echo '<tr><td colspan="5">' . BT_NONE . '</td></tr>';
    }
    foreach ($btBans as $btRow) {
        echo '<tr><td>' . $btH($btRow['k']) . '</td><td>' . $btH($btRow['reason']) . '</td><td>' . $btH(date('Y-m-d H:i:s', (int)$btRow['expires'])) . '</td><td>' . (int)$btRow['hits'] . '</td><td>'
            . zen_draw_form('bt_unban', FILENAME_BOT_TRIAGE, 'tab=bans&action=unban', 'post')
            . zen_draw_hidden_field('k', $btRow['k'])
            . '<button type="submit" class="btn btn-default btn-sm">' . BT_BUTTON_UNBAN . '<span class="bt-sr"> ' . $btH(sprintf(BT_FOR, $btRow['k'])) . '</span></button></form></td></tr>';
    }
    echo '</tbody></table></div>';
}

// ---------------------------------------------------------------- Lists
if ($btTab === 'lists') {
    echo zen_draw_form('bt_lists', FILENAME_BOT_TRIAGE, 'tab=lists&action=save_lists', 'post');
    // Each heading is also the field's label (a label inside the heading), and the line under it
    // is the field's description.
    echo '<div class="row"><div class="col-sm-6"><h2><label for="bt-whitelist">Whitelist</label></h2><p id="bt-whitelist-help">Never counted, checked or refused. ' . BT_MAINTENANCE_LIST_HELP . '</p>'
        . '<textarea name="whitelist" id="bt-whitelist" aria-describedby="bt-whitelist-help" rows="10" class="form-control">' . $btH(implode("\n", BotTriage::listSetting('BOT_TRIAGE_WHITELIST'))) . '</textarea></div>'
        . '<div class="col-sm-6"><h2><label for="bt-blocklist">Block List</label></h2><p id="bt-blocklist-help">Always refused (enforce mode).</p>'
        . '<textarea name="blocklist" id="bt-blocklist" aria-describedby="bt-blocklist-help" rows="10" class="form-control">' . $btH(implode("\n", BotTriage::listSetting('BOT_TRIAGE_BLOCKLIST'))) . '</textarea></div></div>'
        . '<p style="margin-top:10px"><button type="submit" class="btn btn-primary">' . BT_BUTTON_SAVE_LISTS . '</button></p></form>';
    $btBlock = BotTriage::listSetting('BOT_TRIAGE_BLOCKLIST');
    if ($btBlock !== []) {
        $btLines = "# Bot Triage block list (blocks at the web server, before PHP runs)\n<RequireAll>\n    Require all granted\n";
        foreach ($btBlock as $btEntry) {
            $btLines .= '    Require not ip ' . $btEntry . "\n";
        }
        $btLines .= "</RequireAll>\n";
        $btOld = "# The same, in the older form for servers that need it\nOrder Allow,Deny\nAllow from all\n";
        foreach ($btBlock as $btEntry) {
            $btOld .= 'Deny from ' . $btEntry . "\n";
        }
        echo '<h2>.htaccess Lines</h2><p>Paste one of these into your store\'s root .htaccess to refuse the block list at the web server, which costs nothing. The first form is Apache 2.4\'s own and LiteSpeed honors it; use the second only on a server that needs it. Bot Triage never edits .htaccess itself.</p>'
            . '<pre class="bt-pre" role="region" tabindex="0" aria-label="' . $btH(BT_HTACCESS_NEW) . '">' . $btH($btLines) . '</pre>'
            . '<pre class="bt-pre" role="region" tabindex="0" aria-label="' . $btH(BT_HTACCESS_OLD) . '">' . $btH($btOld) . '</pre>';
    }

    // Blocked countries and networks: empty unless the owner lists some.
    // Both menus are "Applies To" on screen; a screen reader also hears which list ($for) it's for.
    $btScopeSelect = static function ($name, $value, $for) use ($btH) {
        $out = '<label for="bt-' . $name . '" style="margin-top:6px">' . BT_APPLIES_TO . '<span class="bt-sr"> (' . $btH($for) . ')</span></label><select name="' . $name . '" id="bt-' . $name . '" class="form-control">';
        foreach (['signups' => BT_SCOPE_SIGNUPS, 'storewide' => BT_SCOPE_STOREWIDE] as $btV => $btL) {
            $out .= '<option value="' . $btV . '"' . ($btV === $value ? ' selected' : '') . '>' . $btH($btL) . '</option>';
        }
        return $out . '</select>';
    };
    $btNetworksText = implode(', ', array_map(static function ($c) {
        return 'AS' . $c;
    }, BotTriage::blockCodes('network')));
    echo '<h2>' . BT_HEADING_BLOCKS . '</h2><p>' . BT_BLOCKS_INTRO . '</p>';
    echo zen_draw_form('bt_blocks', FILENAME_BOT_TRIAGE, 'tab=lists&action=save_blocks', 'post');
    echo '<div class="row"><div class="col-sm-6"><h3><label for="bt-country_codes">' . BT_HEADING_COUNTRIES . '</label></h3><p id="bt-country_codes-help">' . BT_COUNTRIES_HELP . '</p>'
        . '<textarea name="country_codes" id="bt-country_codes" aria-describedby="bt-country_codes-help" rows="3" class="form-control">' . $btH(implode(', ', BotTriage::blockCodes('country'))) . '</textarea>'
        . $btScopeSelect('country_scope', BotTriage::blockScope('country'), BT_HEADING_COUNTRIES) . '</div>'
        . '<div class="col-sm-6"><h3><label for="bt-network_codes">' . BT_HEADING_NETWORKS . '</label></h3><p id="bt-network_codes-help">' . BT_NETWORKS_HELP . '</p>'
        . '<textarea name="network_codes" id="bt-network_codes" aria-describedby="bt-network_codes-help" rows="3" class="form-control">' . $btH($btNetworksText) . '</textarea>'
        . $btScopeSelect('network_scope', BotTriage::blockScope('network'), BT_HEADING_NETWORKS) . '</div></div>'
        . '<p style="margin-top:10px"><button type="submit" class="btn btn-primary">' . BT_BUTTON_SAVE_BLOCKS . '</button></p></form>';

    $btStored = [];
    foreach ($db->Execute("SELECT kind, code, name, ranges, fetched_at FROM " . TABLE_BOT_TRIAGE_BLOCK_SOURCES . " ORDER BY kind, code") as $btRow) {
        $btStored[$btRow['kind'] . ':' . $btRow['code']] = $btRow;
    }
    $btCountryNames = [];
    if (BotTriage::blockCodes('country') !== []) {
        $btIn = "'" . implode("','", array_map([$db, 'prepare_input'], BotTriage::blockCodes('country'))) . "'";
        foreach ($db->Execute("SELECT countries_iso_code_2, countries_name FROM " . TABLE_COUNTRIES . " WHERE countries_iso_code_2 IN ($btIn)") as $btRow) {
            $btCountryNames[$btRow['countries_iso_code_2']] = $btRow['countries_name'];
        }
    }
    $btListed = [];
    foreach (['country', 'network'] as $btKind) {
        foreach (BotTriage::blockCodes($btKind) as $btCode) {
            $btListed[] = [$btKind, $btCode];
        }
    }
    if ($btListed !== []) {
        echo $btTableOpen(BT_HEADING_BLOCKS) . $btCols([BT_COL_LISTED, BT_COL_NAME, BT_COL_APPLIES, BT_COL_RANGES, BT_COL_DOWNLOADED]) . '<tbody>';
        foreach ($btListed as [$btKind, $btCode]) {
            $btRow = $btStored[$btKind . ':' . $btCode] ?? null;
            $btName = $btKind === 'country' ? ($btCountryNames[$btCode] ?? ($btRow['name'] ?? '')) : ($btRow['name'] ?? '');
            echo '<tr><td>' . $btH(BotTriage::blockLabel($btKind, $btCode)) . '</td><td>' . $btH($btName) . '</td><td>'
                . $btH(BotTriage::blockScope($btKind) === 'storewide' ? BT_SCOPE_STOREWIDE : BT_SCOPE_SIGNUPS) . '</td><td>'
                . ($btRow === null ? '<span class="bt-warn">' . BT_NOT_DOWNLOADED . '</span>' : (int)$btRow['ranges']) . '</td><td>'
                . $btH($btRow['fetched_at'] ?? '') . '</td></tr>';
        }
        echo '</tbody></table></div>';
        echo zen_draw_form('bt_refresh', FILENAME_BOT_TRIAGE, 'tab=lists&action=refresh_blocks', 'post')
            . '<p><button type="submit" class="btn btn-default" aria-describedby="bt-refresh-help">' . BT_BUTTON_REFRESH_BLOCKS . '</button> <span id="bt-refresh-help">' . BT_REFRESH_HELP . '</span></p></form>';
    }
}

// ---------------------------------------------------------------- Signups
if ($btTab === 'signups') {
    $btSign = $db->Execute("SELECT * FROM " . TABLE_BOT_TRIAGE_SIGNUPS . " ORDER BY id DESC LIMIT 300");
    echo '<p>' . BT_SIGNUPS_HELP . '</p>';
    echo $btTableOpen(BT_TAB_SIGNUPS) . $btCols(['When', 'Verdict', 'Reason', 'Customer', 'Email', 'Address', 'Range', 'Hosting']) . '<tbody>';
    if ($btSign->EOF) {
        echo '<tr><td colspan="8">' . BT_NONE . '</td></tr>';
    }
    foreach ($btSign as $btRow) {
        $btCid = (int)$btRow['customers_id'];
        echo '<tr><td>' . $btH($btRow['created_at']) . '</td><td>' . $btH($btRow['verdict']) . '</td><td>' . $btH($btRow['reason']) . '</td><td>'
            . ($btCid > 0 ? '<a href="' . $btHref(zen_href_link(FILENAME_CUSTOMERS, 'cID=' . $btCid . '&action=edit')) . '"><span class="bt-sr">' . BT_EDIT_CUSTOMER . ' </span>' . $btCid . '</a>' : '')
            . '</td><td>' . $btH($btRow['email']) . '</td><td>' . $btIp($btRow['ip']) . '</td><td>' . $btH($btRow['network']) . '</td><td>' . $btH($btRow['datacenter']) . '</td></tr>';
    }
    echo '</tbody></table></div>';
}

// ---------------------------------------------------------------- Suspect accounts
if ($btTab === 'suspects') {
    // An account that never ordered but saved this many addresses is listed even without a signup
    // record (zencart/zencart#8073: bots filling address books). Core keeps no date on an address,
    // so it's a count, and it also finds accounts made before Bot Triage was installed.
    $btManyAddresses = 3;
    $btSus = $db->Execute(
        "SELECT c.customers_id, c.customers_firstname, c.customers_lastname, c.customers_email_address,
                ci.customers_info_date_account_created AS created, ci.customers_info_number_of_logons AS logons,
                s.ip, s.datacenter, s.verdict, s.reason, COALESCE(ab.n, 0) AS addresses,
                (SELECT COUNT(*) FROM " . TABLE_BOT_TRIAGE_SIGNUPS . " s2
                  WHERE s2.network = s.network AND s2.verdict IN ('accepted','would_refuse','created_elsewhere')
                    AND s2.created_at BETWEEN DATE_SUB(s.created_at, INTERVAL 1 DAY) AND s.created_at) AS burst
           FROM " . TABLE_CUSTOMERS . " c
           LEFT JOIN " . TABLE_BOT_TRIAGE_SIGNUPS . " s ON s.customers_id = c.customers_id
           LEFT JOIN " . TABLE_CUSTOMERS_INFO . " ci ON ci.customers_info_id = c.customers_id
           LEFT JOIN (SELECT customers_id, COUNT(*) AS n FROM " . TABLE_ADDRESS_BOOK . " GROUP BY customers_id) ab ON ab.customers_id = c.customers_id
          WHERE NOT EXISTS (SELECT 1 FROM " . TABLE_ORDERS . " o WHERE o.customers_id = c.customers_id)
            AND COALESCE(ci.customers_info_number_of_logons, 0) <= 2
            AND (s.datacenter <> '' OR s.verdict = 'would_refuse' OR COALESCE(ab.n, 0) >= " . (int)$btManyAddresses . ")
          ORDER BY COALESCE(s.created_at, ci.customers_info_date_account_created) DESC LIMIT 500"
    );
    echo '<p id="bt-suspects-help">Accounts with no orders, two or fewer logins, and a flag: opened from a hosting network, or over the daily signup caps, while Bot Triage was watching; or ' . (int)$btManyAddresses . ' or more saved addresses, which also finds accounts made before Bot Triage was installed. Removing saves a file listing the accounts first, in your logs folder, and skips any account that has ordered in the meantime.</p>';
    echo zen_draw_form('bt_suspects', FILENAME_BOT_TRIAGE, 'tab=suspects&action=export', 'post', 'id="bt-suspects"');
    echo $btTableOpen(BT_TAB_SUSPECTS) . $btCols([[BT_COL_SELECT], 'ID', 'Name', 'Email', 'Created', 'Logins', 'Address', 'Why Listed']) . '<tbody>';
    if ($btSus->EOF) {
        echo '<tr><td colspan="8">' . BT_NONE . '</td></tr>';
    }
    foreach ($btSus as $btRow) {
        $btWhy = [];
        // NULL when Bot Triage has no signup record for the account.
        if ((string)$btRow['datacenter'] !== '') {
            $btWhy[] = 'hosting network (' . $btRow['datacenter'] . ')';
        }
        if ($btRow['verdict'] === 'would_refuse') {
            $btWhy[] = (strpos((string)$btRow['reason'], '_cap') !== false ? 'over a signup cap: ' : 'would have been refused: ') . $btRow['reason'];
        }
        if ((int)$btRow['burst'] > 3) {
            $btWhy[] = (int)$btRow['burst'] . ' signups from its network in 24 hours';
        }
        if ((int)$btRow['addresses'] >= $btManyAddresses) {
            $btWhy[] = (int)$btRow['addresses'] . ' saved addresses';
        }
        $btSel = 'bt-cid-' . (int)$btRow['customers_id'];
        // The label wraps the box, so the whole 44 x 44 area ticks it; its words are for screen readers.
        echo '<tr><td><label for="' . $btSel . '" class="bt-hit"><input type="checkbox" name="cid[]" id="' . $btSel . '" value="' . (int)$btRow['customers_id'] . '">'
            . '<span class="bt-sr">' . $btH(sprintf(BT_SELECT_ACCOUNT, (int)$btRow['customers_id'], trim($btRow['customers_firstname'] . ' ' . $btRow['customers_lastname']))) . '</span></label></td><td>' . (int)$btRow['customers_id'] . '</td><td>'
            . $btH($btRow['customers_firstname'] . ' ' . $btRow['customers_lastname']) . '</td><td>' . $btH($btRow['customers_email_address']) . '</td><td>'
            . $btH($btRow['created']) . '</td><td>' . (int)$btRow['logons'] . '</td><td>' . $btIp($btRow['ip']) . '</td><td>' . $btH(implode('; ', $btWhy)) . '</td></tr>';
    }
    echo '</tbody></table></div>';
    echo '<p><button type="submit" class="btn btn-default" aria-describedby="bt-suspects-help">' . BT_BUTTON_EXPORT . '</button> '
        . '<button type="submit" class="btn btn-danger" aria-describedby="bt-suspects-help" formaction="' . $btHref(zen_href_link(FILENAME_BOT_TRIAGE, 'tab=suspects&action=remove')) . '" onclick="return confirm(' . $btH(json_encode(BT_CONFIRM_REMOVE)) . ');">' . BT_BUTTON_REMOVE . '</button></p></form>';
}
?>
</main>
<?php require DIR_WS_INCLUDES . 'footer.php'; ?>
</body>
</html>
<?php require DIR_WS_INCLUDES . 'application_bottom.php'; ?>
