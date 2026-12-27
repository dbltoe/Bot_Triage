<?php
/**
 * Does Bot Triage only use what every declared Zen Cart release has, in the order it needs?
 * Reads the real installs under F:\zclab\sites (read-only); without them, the source rules still
 * run and the branch checks are skipped with a note.
 */

require __DIR__ . '/_bootstrap.php';

$PLUGIN = bt_plugin_dir();
$manifest = require $PLUGIN . '/manifest.php';
$branchDirs = ['v1.5.8' => 'zc158', 'v2.0.0' => 'zc200', 'v2.0.1' => 'zc200', 'v2.0.2' => 'zc202', 'v2.1.0' => 'zc210', 'v2.1.1' => 'zc211', 'v2.2.0' => 'zc222', 'v2.2.1' => 'zc222', 'v2.2.2' => 'zc222', 'v2.2.3' => 'zc223', 'v2.3.0' => 'zc230', 'v3.0.0' => 'zc300'];
$LAB = 'F:/zclab/sites';

$sources = array_filter(bt_shipped_php(), static function ($rel) {
    return strpos($rel, 'shared/data/') !== 0;
}, ARRAY_FILTER_USE_KEY);
$calls = [];
foreach ($sources as $src) {
    preg_match_all('~(?<![\w$>:])(zen_[a-z0-9_]+)\s*\(~', $src, $m);
    foreach ($m[1] as $fn) {
        $calls[$fn] = true;
    }
}
// Names that are this plugin's own, or set_function strings stored for core to call later.
$calls = array_values(array_diff(array_keys($calls), ['zen_cfg_select_option', 'zen_cfg_textarea']));
sort($calls);
echo '          zen_* functions called: ' . implode(', ', $calls) . "\n";

/** The breakpoint(s) a loadFile sits at in an auto_loaders config file. */
function bt_breakpoints($file, $loadFile)
{
    $src = str_replace("\r\n", "\n", (string)@file_get_contents($file));
    preg_match_all('~^\s*\$autoLoadConfig\[(\d+)\]\[\]\s*=\s*(?:array\(|\[)[^;]*?[\'"]loadFile[\'"]\s*=>\s*[^;]*?' . preg_quote($loadFile, '~') . '[\'"]~m', $src, $m);
    return array_map('intval', $m[1]);
}

/** Every breakpoint core uses in an auto_loaders config file. */
function bt_all_breakpoints($file)
{
    preg_match_all('~^\s*\$autoLoadConfig\[(\d+)\]\[\]~m', str_replace("\r\n", "\n", (string)@file_get_contents($file)), $m);
    return array_values(array_unique(array_map('intval', $m[1])));
}

section('the plugin\'s own load points');
$cat = $PLUGIN . '/catalog/includes/auto_loaders/config.bot_triage.php';
$adm = $PLUGIN . '/admin/includes/auto_loaders/config.bot_triage.php';
check('storefront: real visitor address at 64', bt_breakpoints($cat, 'init_bot_triage_realip.php') === [64]);
check('storefront: the gate at 65', bt_breakpoints($cat, 'init_bot_triage_gate.php') === [65]);
check('storefront: cart guards at 139', bt_breakpoints($cat, 'init_bot_triage_cart.php') === [139]);
check('admin: real visitor address at 55', bt_breakpoints($adm, 'init_bot_triage_admin_realip.php') === [55]);
check('the signup observer is found by name (auto.), with no auto_loader entry that would load it twice',
    is_file($PLUGIN . '/catalog/includes/classes/observers/auto.bot_triage_signup.php') && stripos((string)file_get_contents($cat), 'bot_triage_signup') === false);
check('and so is the message observer', is_file($PLUGIN . '/catalog/includes/classes/observers/auto.bot_triage_messages.php') && stripos((string)file_get_contents($cat), 'bot_triage_messages') === false);

section('source rules (PHP 7.4 floor; nothing PHP 8.1 to 8.5 deprecates)');
$code = '';
foreach ($sources as $src) {
    $code .= preg_replace('~"(?:\\\\.|[^"\\\\])*"|\'(?:\\\\.|[^\'\\\\])*\'|/\*.*?\*/|//[^\n]*~s', '""', $src) . "\n";
}
check('no zen_config() (3.0.0 only)', strpos($code, 'zen_config(') === false);
check('no readonly / enum / never / match / nullsafe (PHP 8.0 and 8.1)', preg_match('~\b(readonly|enum)\s+[A-Za-z]|:\s*never\b|\bmatch\s*\(|\?->~', $code) === 0);
check('no str_contains / str_starts_with / str_ends_with (PHP 8.0; 1.5.8 has no polyfill)', preg_match('~\bstr_(contains|starts_with|ends_with)\s*\(~', $code) === 0);
check('curl_close() only below PHP 8.0 (deprecated in 8.5)', preg_match_all('~curl_close\(~', $code) === preg_match_all('~if \(PHP_VERSION_ID < 80000\) \{\s*curl_close\(~', $code));
$csvBad = 0;
$csvSeen = 0;
preg_match_all('~\b(fputcsv|fgetcsv|str_getcsv)\s*\(~', $code, $csvCalls, PREG_OFFSET_CAPTURE);
foreach ($csvCalls[0] as $call) {
    // Walk to the call's own closing bracket, then look at its last three arguments.
    $csvSeen++;
    $depth = 0;
    $start = $call[1] + strlen($call[0]) - 1;
    for ($i = $start, $n = strlen($code); $i < $n; $i++) {
        $depth += ($code[$i] === '(') - ($code[$i] === ')');
        if ($depth === 0) {
            break;
        }
    }
    if (preg_match('~,\s*""\s*,\s*""\s*,\s*""\s*$~', substr($code, $start + 1, $i - $start - 1)) !== 1) {
        $csvBad++;
    }
}
check("every fputcsv/fgetcsv/str_getcsv passes its escape argument ($csvSeen calls; PHP 8.4 deprecates the default)", $csvBad === 0);
check('no utf8_encode/decode, strftime, FILTER_SANITIZE_STRING, get_class() (PHP 8.1 to 8.3 deprecations)',
    preg_match('~\b(utf8_encode|utf8_decode|strftime|gmstrftime)\s*\(|FILTER_SANITIZE_STRING|\bget_class\(\s*\)~', $code) === 0);
check('no "${var}" string interpolation (PHP 8.2)', preg_match('~"[^"\n]*\$\{[a-z_]~i', implode("\n", $sources)) === 0);
check('no implicitly nullable typed parameter (Type $x = null, PHP 8.4)', preg_match('~[(,]\s*[A-Za-z_\\\\]+\s+&?\$\w+\s*=\s*null\b~i', $code) === 0);
check('setcookie with the options array only on PHP 7.3 and later (it is)', strpos(implode("\n", $sources), "if (PHP_VERSION_ID >= 70300) {\n                setcookie('bt_pass', \$value, [") !== false);

$available = [];
foreach ($manifest['zcVersions'] as $v) {
    if (isset($branchDirs[$v]) && is_dir($LAB . '/' . $branchDirs[$v])) {
        $available[$v] = $LAB . '/' . $branchDirs[$v];
    }
}
if ($available === []) {
    echo "          no Zen Cart installs under $LAB -- source rules only\n";
}
check('every declared release has a lab install to check against (' . implode(', ', array_keys($available)) . ')', count($available) === count($manifest['zcVersions']) || $available === []);

foreach ($available as $branch => $dir) {
    section("branch $branch");
    $core = $dir . '/includes/auto_loaders/config.core.php';
    $adminCore = $dir . '/admin/includes/auto_loaders/config.core.php';
    $coreBps = bt_all_breakpoints($core);
    $adminBps = bt_all_breakpoints($adminCore);

    // The two message forms: $error and $antiSpam set, then the check, then core's decision, then
    // ..._ACTION just before the email. Both pages show the 'contact' messages.
    foreach (['contact_us' => 'CONTACT_US', 'ask_a_question' => 'ASK_A_QUESTION'] as $form => $event) {
        $page = (string)@file_get_contents("$dir/includes/modules/pages/$form/header_php.php");
        $at = array_map(static function ($needle) use ($page) {
            return strpos($page, $needle);
        }, ['$error = false;', '$antiSpam = ', "notify('NOTIFY_{$event}_CAPTCHA_CHECK'", preg_match('~\$error ={2,3} false~i', $page, $em) === 1 ? $em[0] : '$error === false', "notify('NOTIFY_{$event}_ACTION'", 'zen_mail(']);
        $sorted = $at;
        sort($sorted);
        check("$form: the check runs before core decides, and the count only when the email goes out", !in_array(false, $at, true) && array_values($at) === $sorted
            && strpos((string)@file_get_contents("$dir/includes/templates/template_default/templates/tpl_{$form}_default.php"), "\$messageStack->output('contact')") !== false);
    }

    // Storefront order: settings (and functions) before 64, sessions after 65, cart handler after 139.
    $read = bt_breakpoints($core, 'init_db_config_read.php');
    $funcs = bt_breakpoints($core, 'init_general_funcs.php');
    $sessions = bt_breakpoints($core, 'init_sessions.php');
    $cart = bt_breakpoints($core, 'init_cart_handler.php');
    check("$branch: settings are read before 64 (" . implode(',', $read) . ')', $read !== [] && max($read) < 64);
    check("$branch: core functions load before 64 (" . implode(',', $funcs) . ')', $funcs !== [] && max($funcs) < 64);
    check("$branch: sessions start after the gate (" . implode(',', $sessions) . ')', $sessions !== [] && min($sessions) > 65);
    check("$branch: the cart handler runs after the cart guards (" . implode(',', $cart) . ')', $cart !== [] && min($cart) > 139);
    check("$branch: core uses none of 64, 65, 139 (no tie to order)", array_intersect($coreBps, [64, 65, 139]) === []);
    $aRead = bt_breakpoints($adminCore, 'init_db_config_read.php');
    $aSessions = bt_breakpoints($adminCore, 'init_sessions.php');
    check("$branch admin: settings read before 55, sessions after (" . implode(',', $aRead) . ' / ' . implode(',', $aSessions) . ')', $aRead !== [] && max($aRead) < 55 && $aSessions !== [] && min($aSessions) > 55);
    check("$branch admin: core doesn't use 55", !in_array(55, $adminBps, true));
    check("$branch: InitSystem sorts breakpoints by number (ksort)", strpos((string)file_get_contents($dir . '/includes/classes/InitSystem.php'), 'ksort($loaderList)') !== false);

    $observers = (string)file_get_contents($dir . '/includes/init_includes/init_observers.php');
    check("$branch: plugin observers named auto.*.php are loaded", strpos($observers, "'zc_plugins/'") !== false && strpos($observers, 'auto\.') !== false);
    check("$branch: create_account fires NOTIFY_CREATE_ACCOUNT_VALIDATION_CHECK with \$error by reference",
        preg_match("~notify\('NOTIFY_CREATE_ACCOUNT_VALIDATION_CHECK',\s*(?:\[\]|array\(\)),\s*\\\$error~", (string)file_get_contents($dir . '/includes/modules/create_account.php')) === 1);
    $customer = (string)file_get_contents($dir . '/includes/classes/Customer.php');
    check("$branch: Customer::create() fires NOTIFY_MODULE_CREATE_ACCOUNT_ADDED_CUSTOMER_RECORD with customer_id",
        strpos($customer, "notify('NOTIFY_MODULE_CREATE_ACCOUNT_ADDED_CUSTOMER_RECORD', array_merge(['customer_id' => \$customer_id]") !== false);
    check("$branch: Customer::delete(\$delete_reviews, \$forget_only) exists", preg_match('~public function delete\((bool )?\$delete_reviews = false, (bool )?\$forget_only = false\)~', $customer) === 1);

    $ajax = (string)file_get_contents($dir . '/ajax.php');
    $version = (string)file_get_contents($dir . '/includes/version.php');
    preg_match("~'PROJECT_VERSION_MAJOR', '([^']*)'~", $version, $vMaj);
    preg_match("~'PROJECT_VERSION_MINOR', '([^']*)'~", $version, $vMin);
    $zc = preg_replace('/[^0-9.]/', '', ($vMaj[1] ?? '0') . '.' . ($vMin[1] ?? '0'));
    if (version_compare($zc, '2.2.0', '>=')) {
        check("$branch ($zc): ajax.php defines IS_AJAX_REQUEST", strpos($ajax, 'IS_AJAX_REQUEST') !== false);
    } else {
        check("$branch ($zc): ajax.php is recognized by its script name (no IS_AJAX_REQUEST yet)", strpos($ajax, 'IS_AJAX_REQUEST') === false && is_file($dir . '/ajax.php'));
    }
    $coreGuard = preg_match("~\\\$_GET\['action'\] === 'buy_now'~", (string)file_get_contents($dir . '/includes/application_top.php')) === 1;
    $ourGuard = version_compare($zc, '2.2.1', '<');
    check("$branch ($zc): exactly one buy_now referer guard (" . ($coreGuard ? 'core' : 'Bot Triage') . ')', $coreGuard !== $ourGuard);

    $top = (string)file_get_contents($dir . '/includes/application_top.php');
    $extra = strpos($top, 'extra_configures');
    $init = strpos($top, 'new InitSystem(');
    check("$branch: includes/extra_configures loads before the init system (CUSTOMIZING.md)", $extra !== false && $init !== false && $extra < $init);
    $loader = $dir . '/includes/classes/ResourceLoaders/ArraysLanguageLoader.php';
    if (is_file($loader)) {
        check("$branch: the language loader leaves an already-defined constant alone (CUSTOMIZING.md)", preg_match('~if \(defined\(\$defineKey\)\) \{\s*(\$constants_made = true;\s*)?continue;~', (string)file_get_contents($loader)) === 1);
    }

    $defined = [];
    foreach ([$dir . '/includes/functions', $dir . '/includes/classes', $dir . '/admin/includes/functions', $dir . '/admin/includes/classes'] as $root) {
        if (!is_dir($root)) {
            continue;
        }
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $f) {
            if (strtolower($f->getExtension()) === 'php') {
                preg_match_all('~function\s+(zen_[a-z0-9_]+)\s*\(~i', (string)file_get_contents($f->getPathname()), $m);
                foreach ($m[1] as $fn) {
                    $defined[strtolower($fn)] = true;
                }
            }
        }
    }
    $missing = array_values(array_filter($calls, static function ($fn) use ($defined) {
        return !isset($defined[strtolower($fn)]);
    }));
    check("$branch: every zen_* function the plugin calls exists" . ($missing ? ' -- missing ' . implode(', ', $missing) : ''), $missing === []);
    foreach (['zen_cfg_select_option', 'zen_cfg_textarea', 'zen_cfg_password_display'] as $fn) {
        check("$branch: the settings page helper $fn exists", isset($defined[$fn]));
    }
}

bt_done('compatible with every declared release');
