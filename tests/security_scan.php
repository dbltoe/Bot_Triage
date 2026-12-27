<?php
/**
 * The pre-release security scan, as a test (Plugins Library rules plus our own). A hit is a
 * question; where a pattern stands legitimately, the exemption says why.
 */

require __DIR__ . '/_bootstrap.php';

$PLUGIN = bt_plugin_dir();
$all = bt_shipped_php();
$data = array_filter($all, static function ($rel) {
    return strpos($rel, 'shared/data/') === 0;
}, ARRAY_FILTER_USE_KEY);
$code = array_diff_key($all, $data);
echo 'scanning ' . count($code) . ' code files and ' . count($data) . " generated data files\n";

/** Lines matching $pattern in the given files, minus exemptions ("path:line" regexes). */
function bt_scan(array $files, $pattern, array $exempt = [])
{
    $hits = [];
    foreach ($files as $rel => $src) {
        foreach (explode("\n", $src) as $i => $line) {
            if (preg_match($pattern, $line) !== 1) {
                continue;
            }
            foreach ($exempt as $ex) {
                if (preg_match($ex, $rel . ':' . $line) === 1) {
                    continue 2;
                }
            }
            $hits[] = $rel . ':' . ($i + 1) . '  ' . trim($line);
        }
    }
    return $hits;
}

function bt_report($label, array $hits)
{
    check($label, $hits === []);
    foreach (array_slice($hits, 0, 6) as $h) {
        echo "          $h\n";
    }
}

$README = 'admin/bot_triage_readme.php';
$notReadme = array_diff_key($code, [$README => true]);
$core = $code['shared/BotTriage.php'];
$gate = $code['catalog/includes/init_includes/init_bot_triage_gate.php'];
$admin = $code['admin/bot_triage.php'];

section('generated data files');
$dataBad = [];
foreach ($data as $rel => $src) {
    $body = preg_replace('~^<\?php\s*/\*\*.*?\*/\s*~s', '', $src);
    if (preg_match('~^return array \(.*\);\s*$~s', $body) !== 1 || preg_match('~\$|\(\s*\)|\b(function|new|include|require|eval)\b~', substr($body, 6)) === 1) {
        $dataBad[] = $rel;
    }
}
check('each is a docblock and one literal array, nothing else' . ($dataBad ? ': ' . implode(', ', $dataBad) : ''), count($data) === 4 && $dataBad === []);
check('they are loaded only by BotTriage::data(), which strips the name to [a-z0-9_]', preg_match_all('~/data/~', implode("\n", array_diff_key($code, ['shared/BotTriage.php' => true]))) === 0
    && strpos($core, "\$file = __DIR__ . '/data/' . preg_replace('/[^a-z0-9_]/', '', \$name) . '.php';") !== false);
preg_match_all('~(?:self|BotTriage)::data\(([^)]*)\)~', implode("\n", $code), $dm);
check('and every caller names its list literally (' . implode(', ', array_unique($dm[1])) . ')', $dm[1] !== [] && array_diff(array_unique($dm[1]), ["'crawlers'", "'cloudflare'", "'datacenters'", "'relays'"]) === []);

section('dynamic code, obfuscation');
bt_report('no eval/exec/system/shell_exec/proc_open/assert/popen', bt_scan($all, '~(?<![a-z_$>:])(eval|exec|system|passthru|shell_exec|proc_open|create_function|assert|popen|pcntl_exec)\s*\(~i'));
bt_report('no base64/gzinflate/str_rot13/hex2bin payloads', bt_scan($all, '~\b(base64_(en|de)code|gzinflate|gzuncompress|str_rot13|hex2bin|convert_uudecode)\s*\(~i'));
bt_report('no unserialize, no includes built from request data', bt_scan($code, '~\bunserialize\s*\(|\b(include|require)(_once)?\s*\(?\s*\$_~i'));
$varCalls = [];
foreach ($code as $rel => $src) {
    preg_match_all('~(?<![\w>:$])\$([a-zA-Z_]\w*)\s*\(~', $src, $vm);
    foreach (array_unique($vm[1]) as $var) {
        if (preg_match('~\$' . $var . '\s*=\s*(static\s+)?function\b~', $src) !== 1) {
            $varCalls[] = "$rel: \$$var(";
        }
    }
}
bt_report('every $name() call is a closure defined in the same file (no variable functions)', $varCalls);

section('outside calls');
bt_report('curl only inside BotTriage::http()', bt_scan($code, '~\b(curl_init|curl_exec|fsockopen|stream_socket_client|file_get_contents\s*\(\s*[\'"]https?)~i', [
    '~^shared/BotTriage\.php:\s*(\$ch = curl_init\(\$url\);|\$body = curl_exec\(\$ch\);|if \(!function_exists\(\'curl_init\'\)\) \{)$~',
]));
preg_match_all('~https://[a-z0-9./_-]+~i', preg_replace('~/\*.*?\*/|(?<=\s)//[^\n]*~s', '', implode("\n", $notReadme)), $m);
// Links a person clicks (the license, the GitHub and forum-thread buttons, the Status tab's Plugins
// Library links, the admin's address lookups at bgp.he.net) aren't calls the server makes.
$urls = array_values(array_unique(array_filter($m[0], static function ($u) {
    return strpos($u, 'https://www.gnu.org/') !== 0 && strpos($u, 'https://github.com/dbltoe/') !== 0 && $u !== 'https://www.zen-cart.com/plugins/' && $u !== 'https://bgp.he.net/ip/'
        && preg_match('~^https://www\.zen-cart\.com/threads/\d+$~', $u) !== 1;
})));
sort($urls);
check('it only ever calls AbuseIPDB, Cloudflare Turnstile and ipverse\'s two public lists (' . implode(', ', $urls) . ')', $urls === [
    'https://api.abuseipdb.com/api/v2/check',
    'https://api.abuseipdb.com/api/v2/report',
    'https://challenges.cloudflare.com/turnstile/v0/api.js',
    'https://challenges.cloudflare.com/turnstile/v0/siteverify',
    'https://raw.githubusercontent.com/ipverse/as-ip-blocks/master/as/',
    'https://raw.githubusercontent.com/ipverse/geo-ip-blocks/master/country/',
]);
check('a country or network code is checked before it goes into a download address',
    strpos($core, "if (!preg_match(\$isCountry ? '/^[A-Z]{2}\$/' : '/^[1-9][0-9]{0,9}\$/', \$code)) {") !== false);
check('the list downloads run only from the admin page, never for a visitor', strpos($admin, 'BotTriage::syncBlocks(') !== false
    && strpos($gate, 'syncBlocks') === false && strpos($gate, 'fetchBlockSource') === false
    && strpos($code['catalog/includes/classes/observers/auto.bot_triage_signup.php'], 'syncBlocks') === false
    && strpos($code['catalog/includes/classes/observers/auto.bot_triage_messages.php'], 'syncBlocks') === false);
check('certificate checks on, no redirects followed', strpos($core, 'CURLOPT_SSL_VERIFYPEER => true') !== false && strpos($core, 'CURLOPT_SSL_VERIFYHOST => 2') !== false && strpos($core, 'CURLOPT_FOLLOWLOCATION => false') !== false);
check('short timeouts (3 s to connect, 5 s in all; only the admin\'s list download allows 30)', strpos($core, 'CURLOPT_CONNECTTIMEOUT => 3') !== false
    && strpos($core, 'bool $post = false, int $timeout = 5): array') !== false && strpos($core, 'CURLOPT_TIMEOUT => max(1, $timeout)') !== false
    && preg_match_all('~self::http\([^;]*?, (\d+)\);~', $core, $tm) === 1 && $tm[1] === ['30']);
check('AbuseIPDB calls need the store\'s own key, and reports need the switch and enforce mode',
    strpos($core, "if (!self::enforcing() || !self::on('BOT_TRIAGE_ABUSEIPDB_REPORT') || self::abuseIpdbKey() === ''") !== false);
check('a report goes out only for an address from a trusted source, public, once a day, under the cap',
    strpos($core, "!isset(\$_SERVER['BOT_TRIAGE_CLIENT_IP'])") !== false && strpos($core, 'FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE') !== false
    && strpos($core, "WHERE event = 'reported' AND ip = ") !== false && strpos($core, "'BOT_TRIAGE_ABUSEIPDB_REPORT_CAP', 100, 1") !== false);
check('the report category is 19 (Bad Web Bot) only', preg_match_all("~'categories' => '([0-9,]+)'~", $core, $cm) === 1 && $cm[1] === ['19']);

section('the visitor address');
$resolveAt = strpos($core, 'public static function resolveClientIp(): void');
$resolveEnd = strpos($core, "\$_SERVER['BOT_TRIAGE_CLIENT_IP'] = \$client;", (int)$resolveAt);
$outside = $code;
$outside['shared/BotTriage.php'] = substr($core, 0, (int)$resolveAt) . substr($core, (int)$resolveEnd);
bt_report('forwarded headers are read only inside resolveClientIp() (and X-Forwarded-Host only behind a trusted proxy)', bt_scan($outside, '~\$_SERVER\[\s*\'HTTP_(X_FORWARDED|CLIENT_IP|CF_CONNECTING_IP|TRUE_CLIENT_IP|X_REAL_IP|FORWARDED)~', [
    '~^catalog/includes/init_includes/init_bot_triage_cart\.php:\s*if \(isset\(\$_SERVER\[\'BOT_TRIAGE_PEER_IP\'\]\) && !empty\(\$_SERVER\[\'HTTP_X_FORWARDED_HOST\'\]\)\) \{$~',
    '~^catalog/includes/init_includes/init_bot_triage_cart\.php:\s*\$hostHeader = trim\(\(string\)strtok\(\(string\)\$_SERVER\[\'HTTP_X_FORWARDED_HOST\'\], \',\'\)\);$~',
]));
check('BOT_TRIAGE_PEER_IP is set only when a trusted proxy passed a different client address', $resolveAt !== false && $resolveEnd !== false
    && preg_match("~if \(\\\$peer !== '' && \\\$trusted !== \[\] && self::ipInList\(\\\$peer, \\\$trusted\)\) \{.*if \(\\\$client !== \\\$peer\) \{\s*\\\$_SERVER\['BOT_TRIAGE_PEER_IP'\] = \\\$peer;~s", substr($core, (int)$resolveAt, (int)$resolveEnd - (int)$resolveAt)) === 1);
check('untrusted forwarded headers are removed for the rest of the store', strpos($core, 'unset($_SERVER[$h]);') !== false || preg_match('~unset\(\$_SERVER\[\$\w+\]\)~', $core) === 1);

section('the gate\'s own pages');
check('every value printed on the refused / check page is escaped', preg_match_all('~\. \$h\(~', $gate) >= 6 && preg_match('~echo [^;]*\. \$(?!h\()[a-z]~i', $gate) === 0);
check('the check page loads only Cloudflare\'s script', substr_count($gate, '<script') === 2 && strpos($gate, '<script src="https://challenges.cloudflare.com/turnstile/v0/api.js" async defer></script>') !== false);
check('after a passed check it returns to a same-site path only (no open redirect)',
    strpos($gate, "if (\$back === '' || \$back[0] !== '/' || strpos(\$back, '//') === 0 || strpos(\$back, '\\\\') !== false || preg_match('/[\\x00-\\x1F\\x7F]/', \$back)) {") !== false);
// The same guard, run: anything but a plain same-site path goes to the home page.
$btGuard = static function (string $back): string {
    if ($back === '' || $back[0] !== '/' || strpos($back, '//') === 0 || strpos($back, '\\') !== false || preg_match('/[\x00-\x1F\x7F]/', $back)) {
        $back = '/';
    }
    return $back;
};
check('the return address refuses control characters, and keeps a plain path', $btGuard("/\t/example.com") === '/' && $btGuard("/x\r\nSet-Cookie: a=b") === '/'
    && $btGuard("/\x7F") === '/' && $btGuard('//example.com') === '/' && $btGuard('/index.php?main_page=product_info&products_id=1') === '/index.php?main_page=product_info&products_id=1');
check('the pass cookie is HttpOnly, SameSite=Lax, Secure on HTTPS, signed with HMAC', strpos($core, "'httponly' => true, 'samesite' => 'Lax'") !== false
    && strpos($core, "\$secure = (!empty(\$_SERVER['HTTPS']) && \$_SERVER['HTTPS'] !== 'off');") !== false && strpos($core, "hash_hmac('sha256'") !== false);
check('the cookie is compared in constant time', strpos($core, 'hash_equals(') !== false);
check('the refused and check pages are never indexed or cached', strpos($gate, "header('X-Robots-Tag: noindex');") !== false && strpos($gate, "header('Cache-Control: no-store');") !== false);

section('request values sent as a list');
check('no request value is cast with (string): each goes through BotTriage::reqString()', bt_scan($code, '~\(string\)\s*\(?\s*\$_(GET|POST|COOKIE|REQUEST)\b~') === []);
check('the cookie, the check page, the signup email and the admin fields use reqString()', substr_count($core, 'self::reqString($_COOKIE[\'bt_pass\']') === 1
    && substr_count($gate, 'BotTriage::reqString($_POST[') === 2 && substr_count($admin, 'BotTriage::reqString($_POST[') === 3
    && strpos($code['catalog/includes/classes/observers/auto.bot_triage_signup.php'], 'BotTriage::reqString($_POST[\'email_address\']') !== false);
check('a list-valued return address goes home', strpos($gate, 'BotTriage::reqString($_POST[\'bt_return\'] ?? \'/\', \'/\')') !== false);

section('the admin page');
check('a direct request gets an empty 404, then application_top does the login check', strpos($admin, "if (!defined('IS_ADMIN_FLAG')) {\n    http_response_code(404);\n    exit;\n}\nrequire 'includes/application_top.php';") !== false);
preg_match_all("~\\\$btAction === '([a-z_]+)'~", $admin, $am);
$actions = array_values(array_unique($am[1]));
sort($actions);
check('its actions are export, refresh_blocks, remove, save_blocks, save_lists, unban, whitelist_me', $actions === ['export', 'refresh_blocks', 'remove', 'save_blocks', 'save_lists', 'unban', 'whitelist_me']);
check('every action needs a POST (with action= in the URL, the pair core\'s token check covers)', preg_match_all('~if \(\$btIsPost && (\(?\$btAction === \'[a-z_]+\'( \|\| \$btAction === \'[a-z_]+\'\))?)\) \{~', $admin) === 5);
check('every form is drawn by zen_draw_form, which adds the securityToken (unban, lists, blocks, refresh, suspects, whitelist me)', substr_count($admin, '<form') === 0 && substr_count($admin, "zen_draw_form('bt_") === 6);
// Add My Address to the Whitelist: the address is the server's view of the request, never a posted
// value, and a proxy's address (or any address while Bot Triage is off) is never whitelisted.
if (preg_match('~if \(\$btIsPost && \$btAction === \'whitelist_me\'\) \{(.*?)\n\}\n~s', $admin, $wm)) {
    check('whitelist me takes the address from BotTriage::clientIp(), never from the request', strpos($wm[1], '$btMe = BotTriage::clientIp();') !== false && preg_match('~\\$_(POST|GET|REQUEST|COOKIE)~', $wm[1]) === 0);
    check('whitelist me stops on any problem before writing anything', strpos($wm[1], '$btWhy = $btMeProblem($btMe);') !== false && strpos($wm[1], '$btWhy') < strpos($wm[1], 'UPDATE '));
} else {
    check('whitelist me action found', false);
}
check('whitelist me refuses while Bot Triage is off, and refuses Cloudflare edges and trusted proxies',
    preg_match('~\$btMeProblem = static function \(string \$ip\): string \{\s*if \(!BotTriage::enabled\(\)\) \{~', $admin) === 1
    && strpos($admin, 'if (BotTriage::isProxy($ip)) {') !== false
    && strpos($core, "self::ipInList(\$ip, array_merge(\$cf['v4'] ?? [], \$cf['v6'] ?? [], self::trustedProxies()))") !== false);
check('Zen Cart\'s maintenance list is matched by whole address and never exempts a proxy, and the gate, the signup rules and the message limits share one check',
    strpos($core, "self::ipInList(\$ip, self::listSetting('EXCLUDE_ADMIN_IP_FOR_MAINTENANCE')) && !self::isProxy(\$ip)") !== false
    && strpos($gate, 'if (BotTriage::exempt($ip)) {') !== false
    && strpos($code['catalog/includes/classes/observers/auto.bot_triage_signup.php'], 'if (!BotTriage::exempt($ip)) {') !== false
    && strpos($code['catalog/includes/classes/observers/auto.bot_triage_messages.php'], '|| BotTriage::exempt($ip)) {') !== false);
check('the tab is chosen from a fixed list', strpos($admin, "in_array(\$_GET['tab'], ['status', 'activity', 'bans', 'lists', 'signups', 'suspects'], true)") !== false);
check('account ids are cast to int before SQL', strpos($admin, 'if ((int)$btId > 0) {') !== false && strpos($admin, '$btIds[] = (int)$btId;') !== false);
check('removal re-checks for orders and goes through core\'s Customer::delete()', strpos($admin, 'SELECT COUNT(*) AS n FROM " . TABLE_ORDERS . " WHERE customers_id = " . $btId') !== false
    && strpos($admin, '$btCustomer->delete(false, false);') !== false);
check('removal is never without its export saved first', strpos($admin, "if (\$btAction === 'export' || \$btFh === false) {") !== false
    && strpos($admin, "if (\$btAction === 'export' || \$btFh === false) {") < strpos($admin, 'new Customer($btId)'));
// The admin's zen_href_link() already returns '&amp;'. Escaping it again sent '&amp;tab=lists' to the
// server: every tab button opened Status, the Settings button hit a core fatal (found on a live store).
check('no admin link from zen_href_link is escaped a second time (tab buttons, Settings, customer links, Remove)',
    preg_match('~\$btH\((zen_href_link|\$btUrl|\$btSettingsLink)~', $admin) === 0
    && preg_match_all('~(href|formaction)="\' \. \$btHref\(~', $admin) === 4);
if (preg_match('~\$btHref = (static function \(\$url\) \{.*?\n\});~s', $admin, $hm)) {
    $btHref = eval('return ' . $hm[1] . ';');
    check('$btHref escapes exactly once, whether core returned &amp; or a bare &',
        $btHref('https://x.test/a/index.php?cmd=bot_triage&amp;tab=lists') === 'https://x.test/a/index.php?cmd=bot_triage&amp;tab=lists'
        && $btHref('https://x.test/a/index.php?cmd=bot_triage&tab=lists') === 'https://x.test/a/index.php?cmd=bot_triage&amp;tab=lists'
        && $btHref('https://x.test/?a="b"<c>') === 'https://x.test/?a=&quot;b&quot;&lt;c&gt;');
} else {
    check('$btHref is defined', false);
}
check('the export goes to the logs folder, never the web root', strpos($admin, "\$btDir = defined('DIR_FS_LOGS') ? DIR_FS_LOGS : DIR_FS_CATALOG . 'logs';") !== false);
check('export cells that would run as spreadsheet formulas are quoted as text', strpos($admin, "strpos(\"=+-@\\t\\r\", \$btCell[0]) !== false) ? \"'\" . \$btCell : \$btCell;") !== false);
bt_report('every value the admin page prints from the database is escaped', bt_scan(['admin/bot_triage.php' => $admin], '~\.\s*\$btRow\[\'(?!customers_id|n|hits|logons|keys_n)[a-z_]+\'\]~', [
    '~\(int\)\$btRow~', '~\$btH\(\$btRow~', '~\$btWhy\[\] = .*\$btRow\[\'(datacenter|reason)\'\]~',
    '~\$btStored\[\$btRow\[\'kind\'\] \. \':\' \. \$btRow\[\'code\'\]\] = \$btRow;$~',   // an array key, not output
]));
check('the list entries it prints are validated addresses, escaped', strpos($admin, 'BotTriage::validEntry($btEntry)') !== false && strpos($admin, "aria-label=\"' . \$btH(BT_HTACCESS_NEW) . '\">' . \$btH(\$btLines) . '</pre>'") !== false);

section('SQL');
bt_report('no request data straight into SQL', bt_scan($code, '~(SELECT|INSERT|UPDATE|DELETE|WHERE|VALUES)\b[^;]*\$_(GET|POST|REQUEST|COOKIE|SERVER)~i', [
    '~BotTriage::esc\(BotTriage::truncate\(\(string\)\(\$_SERVER\[\'HTTP_USER_AGENT\'\] \?\? \'\'\), 255\)\)~',   // escaped
]));
bt_report('every table through a TABLE_ constant', bt_scan($code, '~"\s*(SELECT|INSERT[A-Z ]*INTO|UPDATE|DELETE FROM|DROP TABLE[A-Z ]*|CREATE TABLE[A-Z ]*)\b[^"]*?\b(FROM|INTO|UPDATE|EXISTS|TABLE)\s+(?!information_schema|DATABASE)[a-z_]{3,}\b~i'));
check('strings go through esc() / prepare_input()', substr_count($core, 'self::esc(') >= 10 && strpos($core, 'return self::db()->prepare_input($value);') !== false);

section('the ReadMe page (the one file allowed to read a file and echo a variable)');
$readme = $code[$README];
check('it reads only its own README.md', substr_count($readme, 'file_get_contents(') === 1 && strpos($readme, "\$btrReadmeFile = dirname(__DIR__) . '/README.md';") !== false);
check('it echoes only the escape-first render', substr_count($readme, 'echo ') === 1 && strpos($readme, '$text = htmlspecialchars((string)$text, ENT_QUOTES, \'UTF-8\');') !== false);
bt_report('no other file echoes a variable straight out', bt_scan($notReadme, '~\becho\s+\$[a-z_]~i', [
    // the admin page's escaping helpers: $btH() escapes its value; $btTableOpen() escapes the label
    '~^admin/bot_triage\.php:.*\becho \$btH\(BT_[A-Z_]+\); \?>~',
    '~^admin/bot_triage\.php:\s*echo \$btTableOpen\(BT_[A-Z_]+\) \. \$btCols\(~',
]));
check('and those helpers do escape', strpos($admin, "return '<div class=\"table-responsive\" role=\"region\" tabindex=\"0\" aria-label=\"' . \$btH(\$label) . '\"><table class=\"table table-striped bt-table\">';") !== false
    && strpos($admin, "'<span class=\"bt-sr\">' . \$btH(\$col[0]) . '</span>' : \$btH(\$col)") !== false);
bt_report('no other file reads local files by a computed path', bt_scan($notReadme, '~\b(file_get_contents|readfile|fopen)\s*\(~i', [
    '~^admin/bot_triage\.php:\s*\$btFh = fopen\(\$btFile, \'w\'\);~',
    // the storefront's failed-query note: a fixed name in the logs folder (checked below)
    '~^admin/bot_triage\.php:\s*\$btNote = \(\$btNoteFile !== \'\' && is_file\(\$btNoteFile\) .*\? trim\(\(string\)file_get_contents\(\$btNoteFile\)\) : \'\';$~',
]));
check('the failed-query note is a fixed name in the logs folder, and the only file the storefront writes',
    strpos($core, "const STORAGE_NOTE = 'bot_triage_storage_error.log';") !== false
    && strpos($core, "\$dir = defined('DIR_FS_LOGS') ? rtrim((string)DIR_FS_LOGS, '/\\\\') : '';") !== false
    && strpos($core, "return (\$dir !== '' && is_dir(\$dir)) ? \$dir . '/' . self::STORAGE_NOTE : '';") !== false
    && bt_scan($code, '~\b(file_put_contents|fwrite|touch|rename|unlink|copy)\s*\(~i', [
        '~^shared/BotTriage\.php:\s*@file_put_contents\(\$file, \$note \. "\\\\n", LOCK_EX\);$~',
        '~^admin/bot_triage\.php:~',   // the admin's Suspect Accounts export, checked above
    ]) === []);

section('direct-access guards');
$noGuard = [];
foreach ($code as $rel => $src) {
    if ($rel !== 'manifest.php' && strpos($rel, '/languages/') === false
        && strpos(implode("\n", array_slice(explode("\n", $src), 0, 60)), "defined('IS_ADMIN_FLAG')") === false) {
        $noGuard[] = $rel;
    }
}
bt_report('every file that runs code carries the IS_ADMIN_FLAG guard (manifest, language arrays and data aside)', $noGuard);
$langBad = [];
foreach ($code as $rel => $src) {
    if (strpos($rel, '/languages/') !== false && preg_match('~^<\?php\s*/\*\*.*?\*/\s*(\$define = )?(return )?\[.*\];\s*(return \$define;\s*)?$~s', $src) !== 1) {
        $langBad[] = $rel;
    }
}
bt_report('each language file is only a docblock and one array', $langBad);

section('secrets');
check('the human-check key is masked in the settings list', strpos($code['Installer/ScriptedInstaller.php'], "900, '', 'zen_cfg_password_display')") !== false);
bt_report('no key or secret is ever printed or logged', bt_scan($code, '~(echo|print|logEvent|trigger_error|error_log|zen_record_admin_activity)[^;]*(SECRET|abuseIpdbKey\(\)|\[\'secret\'\])~i'));
check('the Turnstile secret goes only to Cloudflare\'s siteverify', substr_count(implode("\n", $code), "\$keys['secret']") === 1);

bt_done('security scan clean');
