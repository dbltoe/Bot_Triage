<?php
/**
 * Accessibility of the Tools > Bot Triage admin page (WCAG 2.2, AAA contrast where the colors are
 * ours). Core's header, menu, footer and its Bootstrap 3 styles are Zen Cart's, so not checked here;
 * the ReadMe page's checks are in readme_check.php.
 */

require __DIR__ . '/_bootstrap.php';

$PLUGIN = bt_plugin_dir();
$admin = (string)file_get_contents($PLUGIN . '/admin/bot_triage.php');
$lang = require $PLUGIN . '/admin/includes/languages/english/lang.bot_triage.php';

/** WCAG contrast ratio of two #rrggbb / #rgb colors. */
function bt_contrast($a, $b)
{
    $lum = static function ($hex) {
        $hex = ltrim($hex, '#');
        if (strlen($hex) === 3) {
            $hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
        }
        $c = [];
        foreach ([0, 2, 4] as $i) {
            $v = hexdec(substr($hex, $i, 2)) / 255;
            $c[] = $v <= 0.04045 ? $v / 12.92 : pow(($v + 0.055) / 1.055, 2.4);
        }
        return 0.2126 * $c[0] + 0.7152 * $c[1] + 0.0722 * $c[2];
    };
    $x = $lum($a);
    $y = $lum($b);
    return (max($x, $y) + 0.05) / (min($x, $y) + 0.05);
}

section('contrast (AAA, 7:1) of every color pair the page sets');
// [text, background, where]; #f9f9f9 is Bootstrap 3's striped row.
$pairs = [
    ['#0a5c2b', '#ffffff', '.bt-ok on white'], ['#0a5c2b', '#f9f9f9', '.bt-ok on a striped row'],
    ['#8a1c00', '#ffffff', '.bt-warn on white'], ['#8a1c00', '#f9f9f9', '.bt-warn on a striped row'],
    ['#333333', '#f6f6f6', '.bt-pre'],
    ['#ffffff', '#1f4e79', 'primary button'], ['#ffffff', '#173a5a', 'primary button, hover/press'],
    ['#ffffff', '#9b1c1c', 'danger button'], ['#ffffff', '#7a1515', 'danger button, hover/press'],
    ['#333333', '#ffffff', 'default button (core)'], ['#333333', '#e6e6e6', 'default button, hover (core)'],
    ['#333333', '#ffffff', 'Status list text'],
    ['#0b3d91', '#ffffff', 'Plugins Library link'], ['#072a66', '#ffffff', 'Plugins Library link, hover/focus'],
];
foreach ($pairs as [$fg, $bg, $where]) {
    check(sprintf('%s: %s on %s is %.2f:1', $where, $fg, $bg, bt_contrast($fg, $bg)), bt_contrast($fg, $bg) >= 7);
}
check('the page sets exactly those colors', strpos($admin, '.bt-ok { color: #0a5c2b;') !== false && strpos($admin, '.bt-warn { color: #8a1c00;') !== false
    && strpos($admin, 'color: #333; background: #f6f6f6;') !== false
    && strpos($admin, '.bt-admin .btn-primary.focus { color: #fff; background-color: #1f4e79;') !== false
    && strpos($admin, '.bt-admin .btn-primary.active:focus { color: #fff; background-color: #173a5a;') !== false
    && strpos($admin, '.bt-admin .btn-danger.focus { color: #fff; background-color: #9b1c1c;') !== false
    && strpos($admin, '.bt-admin .btn-danger:active:focus { color: #fff; background-color: #7a1515;') !== false);
check('the overrides apply: the page content is inside .bt-admin', strpos($admin, '<main class="container-fluid bt-admin">') !== false && strpos($admin, "?>\n</main>\n") !== false);
check('no Bootstrap 3 warning or info buttons (white on yellow is 1.95:1)', preg_match('~btn-(warning|info|success)~', $admin) === 0);

section('keyboard and screen readers');
check('visible keyboard focus', strpos($admin, '[tabindex="0"]:focus-visible { outline: 3px solid #1f4e79;') !== false);
check('the tabs are a named nav, the open one marked aria-current', strpos($admin, '<nav class="bt-tabs" aria-label="<?php echo $btH(BT_TABS_LABEL); ?>">') !== false
    && strpos($admin, "'btn-primary\" aria-current=\"page'") !== false);
check('one main landmark, one h1', substr_count($admin, '<main') === 1 && substr_count($admin, '<h1>') === 1);
check('every table is a named region that takes focus, through one helper', substr_count($admin, 'class="table-responsive"') === 1
    && strpos($admin, '<div class="table-responsive" role="region" tabindex="0" aria-label="') !== false && substr_count($admin, '<table') === 1
    && substr_count($admin, '$btTableOpen(') === 6);
check('every column heading has scope="col", no row headings left (Status is a list)', preg_match('~<th>~', $admin) === 0 && substr_count($admin, '<th scope="col">') === 1
    && substr_count($admin, '<th scope="row"') === 0 && substr_count($admin, '$btCols(') === 6);
check('no empty column heading: buttons and checkboxes get a hidden one', preg_match('~<th[^>]*></th>~', $admin) === 0
    && strpos($admin, "[BT_COL_ACTION]") !== false && strpos($admin, "[BT_COL_SELECT]") !== false);
foreach (['whitelist', 'blocklist', 'country_codes', 'network_codes'] as $field) {
    check("the $field box has a label and its help text", strpos($admin, '<label for="bt-' . $field . '">') !== false
        && strpos($admin, 'id="bt-' . $field . '" aria-describedby="bt-' . $field . '-help"') !== false && strpos($admin, 'id="bt-' . $field . '-help"') !== false);
}
check('both Applies To menus have a label', strpos($admin, "'<label for=\"bt-' . \$name . '\"") !== false && strpos($admin, "id=\"bt-' . \$name . '\"") !== false
    && strpos($admin, "\$btScopeSelect('country_scope', BotTriage::blockScope('country'), BT_HEADING_COUNTRIES)") !== false
    && strpos($admin, "\$btScopeSelect('network_scope', BotTriage::blockScope('network'), BT_HEADING_NETWORKS)") !== false);
check('and each says which list it is for (two menus, one visible name)', strpos($admin, "BT_APPLIES_TO . '<span class=\"bt-sr\"> (' . \$btH(\$for) . ')</span></label>") !== false);
check('every suspect checkbox has its own label, wrapping it', strpos($admin, '<label for="\' . $btSel . \'" class="bt-hit"><input type="checkbox" name="cid[]" id="\' . $btSel . \'"') !== false
    && strpos($admin, "'<span class=\"bt-sr\">' . \$btH(sprintf(BT_SELECT_ACCOUNT,") !== false);
check('every Lift Ban button names its address', strpos($admin, "BT_BUTTON_UNBAN . '<span class=\"bt-sr\"> ' . \$btH(sprintf(BT_FOR, \$btRow['k'])) . '</span></button>") !== false);
check('the customer links say what they open', strpos($admin, "'\"><span class=\"bt-sr\">' . BT_EDIT_CUSTOMER . ' </span>' . \$btCid . '</a>'") !== false);
check('the .htaccess blocks scroll from the keyboard, named', substr_count($admin, '<pre class="bt-pre" role="region" tabindex="0" aria-label="') === 2);
check('the screen-reader-only class is defined', strpos($admin, '.bt-sr { position: absolute; width: 1px; height: 1px;') !== false);
check('no form field without an id (so none is unlabeled)', preg_match_all('~<(textarea|select|input type="checkbox")(?![^>]*\bid=)~', $admin) === 0);

section('target size (WCAG 2.5.5 AAA, 44 x 44)');
check('every button', strpos($admin, '.bt-admin .btn { display: inline-flex; align-items: center; justify-content: center; min-height: 44px; min-width: 44px;') !== false);
check('links in table cells', strpos($admin, '.bt-admin td a:not(.btn) { display: inline-flex; align-items: center; justify-content: center; min-height: 44px; min-width: 44px; }') !== false);
check('the Applies To menus', strpos($admin, '.bt-admin select.form-control { min-height: 44px; }') !== false);
check('the checkboxes, through the label that wraps each', strpos($admin, '.bt-hit { display: inline-flex; align-items: center; justify-content: center; min-height: 44px; min-width: 44px;') !== false
    && substr_count($admin, '<input type="checkbox"') === 1);
check('every link is a button, a Plugins Library link or in a table cell (the address lookups are, by their callers)', preg_match_all('~<a (?!class="btn|class="bt-lib|class="bt-ip")~', $admin) === 1 && strpos($admin, "? '<a href=\"' . \$btHref(zen_href_link(FILENAME_CUSTOMERS,") !== false);
check('an address lookup opens a new window and says so, its name holds the address it shows, and three tabs use it',
    strpos($admin, '<a class="bt-ip" href="https://bgp.he.net/ip/\' . rawurlencode($ip) . \'" target="_blank" rel="noopener noreferrer" aria-label="\'') !== false
    && strpos($admin, 'sprintf(BT_LOOKUP_LINK, $ip) . \' \' . BT_NEW_WINDOW') !== false
    && substr_count($admin, '$btIp($btRow[\'ip\'])') === 3);

section('the Status tab');
check('a two-column list at 14px, line height 1.5, one column on a narrow screen', strpos($admin, '.bt-status { columns: 2; column-gap: 40px; font-size: 14px; line-height: 1.5; color: #333;') !== false
    && strpos($admin, '@media (max-width: 991px) { .bt-status { columns: 1; } }') !== false && strpos($admin, 'break-inside: avoid;') !== false);
check('each check is a dt with its result in a dd', strpos($admin, "echo '<dl class=\"bt-status\">';") !== false
    && strpos($admin, "'<div class=\"bt-status-item\"><dt>' . \$btH(\$btR[0]) . '</dt><dd><span class=\"bt-status-result\">'") !== false);
check('Plugins Library links: underlined, 44 px high, beside the result', strpos($admin, '.bt-lib { display: inline-flex; align-items: center; min-height: 44px; vertical-align: middle; color: #0b3d91; text-decoration: underline; }') !== false
    && strpos($admin, "(isset(\$btR[3]) ? ' <span aria-hidden=\"true\">&middot;</span> ' . \$btR[3] : '') . '</span>'") !== false);
// The visible words ("Plugins Library") are inside the full name, so speech input finds the link (2.5.3).
check('their full name names the plugin and the new window, and holds the visible words', strpos($admin, "target=\"_blank\" rel=\"noopener noreferrer\" aria-label=\"'\n            . \$btH(sprintf(BT_LIBRARY_LINK, \$name) . ' ' . BT_NEW_WINDOW) . '\">' . BT_LIBRARY_TEXT . '</a>'") !== false
    && strpos(sprintf($lang['BT_LIBRARY_LINK'], 'X'), $lang['BT_LIBRARY_TEXT']) !== false);
preg_match_all('~\$btLib\(\'([^\']+)\', \'([a-z0-9-]+)\'\)~', $admin, $lm);
$libs = array_combine($lm[1], $lm[2]);
ksort($libs);
// Each address was opened and its page title checked on 2026-12-03.
check('every plugin the tab names links to its own Library page (' . implode(', ', array_keys($libs)) . ')', $libs === [
    'AbuseIPDB' => 'abuseipdb-vb2371',
    'Access Blocker' => 'access-blocker-a-pseudo-recaptcha-vb2237',
    'Cloudflare Turnstile' => 'cloudflare-turnstile',
    'Fraud Screen' => 'fraud-screen',
]);
check('Access Blocker is always listed, found by Plugin Manager or by its own settings', strpos($admin, "\$btAccessOn = (\$btAccess !== null && \$btAccess['status'] === 1) || defined('ACCESSBLOCK_VERSION');") !== false
    && strpos($admin, "\$btPlugins[] = ['Access Blocker Plugin',") !== false && strpos($admin, "if (\$btAccess !== null && \$btAccess['status'] === 1) {\n        \$btPlugins[] = ['Access Blocker Plugin'") === false);
check('the other plugins are listed together, last (the foot of the second column)', preg_match('~\$btRows\[\] = [^;]*\$btLib\(~', $admin) === 0
    && substr_count($admin, '$btPlugins[] = ') === 6 && strpos($admin, "\$btRows = array_merge(\$btRows, \$btPlugins);\n    // A two-column list") !== false);

section('wording');
$needed = ['BT_TABS_LABEL', 'BT_NEW_WINDOW', 'BT_LIBRARY_LINK', 'BT_LIBRARY_TEXT', 'BT_COL_ACTION', 'BT_COL_SELECT', 'BT_FOR', 'BT_SELECT_ACCOUNT', 'BT_EDIT_CUSTOMER', 'BT_HTACCESS_NEW', 'BT_HTACCESS_OLD'];
check('every screen-reader text is in the language file', array_diff($needed, array_keys($lang)) === []);
preg_match_all('~\b(BT_[A-Z_]+)\b~', $admin, $used);
$missing = array_diff(array_unique($used[1]), array_keys($lang));
check('every BT_ constant the page uses is defined' . ($missing ? ': ' . implode(', ', $missing) : ''), $missing === []);

bt_done('admin page accessibility');
