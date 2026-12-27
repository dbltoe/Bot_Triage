<?php
/**
 * Bot Triage -- cart guards, storefront breakpoint 139 (core's cart handler runs at 140 and ends
 * add_product / buy_now with a redirect, so this is the last moment to step in; spike S1).
 *
 * 1. The buy_now referer guard, for Zen Cart 1.5.8 through 2.2.0. Core has the same rule from
 *    v2.2.1 on (application_top.php), so on those releases this does nothing. A buy_now link with
 *    no same-site referer, or from a crawler user agent, adds nothing and gets 406 -- core's answer.
 *    X-Forwarded-Host is believed only when the request came through a configured proxy, because
 *    any visitor can send that header.
 * 2. The guest cart line cap (off unless set): a guest whose cart already has N different lines
 *    is sent to the login page instead of adding another. Quantity changes and re-adds of a line
 *    already in the cart still go through.
 *
 * @package  BotTriage
 * @license  https://www.gnu.org/licenses/old-licenses/gpl-2.0.html GNU General Public License v2.0
 */

if (!defined('IS_ADMIN_FLAG')) {
    die('Illegal Access');
}
if (!class_exists('BotTriage', false)) {
    require_once __DIR__ . '/../../../shared/BotTriage.php';
}

(static function () {
    if (!BotTriage::enabled()) {
        return;
    }
    $action = isset($_GET['action']) && is_string($_GET['action']) ? $_GET['action'] : '';
    if (!in_array($action, ['buy_now', 'add_product', 'multiple_products_add_product'], true)) {
        return;
    }
    $ip = BotTriage::clientIp();
    if (BotTriage::exempt($ip)) {
        return;   // on the whitelist, or on Zen Cart's own maintenance list
    }

    // 1. buy_now referer guard, only where core lacks it.
    $zcVersion = (defined('PROJECT_VERSION_MAJOR') ? PROJECT_VERSION_MAJOR : '0') . '.' . (defined('PROJECT_VERSION_MINOR') ? PROJECT_VERSION_MINOR : '0');
    if ($action === 'buy_now' && BotTriage::on('BOT_TRIAGE_BUYNOW_GUARD', true) && version_compare(preg_replace('/[^0-9.]/', '', $zcVersion), '2.2.1', '<')) {
        $ua = (string)($_SERVER['HTTP_USER_AGENT'] ?? '');
        $isCrawlerUa = ($ua === '' || preg_match('/bot|crawl|spider|facebook|meta|externalagent/i', $ua));
        $refHost = !empty($_SERVER['HTTP_REFERER']) ? (string)parse_url((string)$_SERVER['HTTP_REFERER'], PHP_URL_HOST) : '';
        $hostHeader = (string)($_SERVER['HTTP_HOST'] ?? '');
        if (isset($_SERVER['BOT_TRIAGE_PEER_IP']) && !empty($_SERVER['HTTP_X_FORWARDED_HOST'])) {
            $hostHeader = trim((string)strtok((string)$_SERVER['HTTP_X_FORWARDED_HOST'], ','));
        }
        $host = strtolower($hostHeader);
        $host = (string)preg_replace('/^\[(.*)\](?::\d+)?$/', '$1', $host);
        $host = (string)preg_replace('/:\d+$/', '', $host);
        if ($isCrawlerUa || $refHost === '' || strtolower($refHost) !== $host) {
            BotTriage::logEvent(BotTriage::enforcing() ? 'refused' : 'would_refuse', 'buy_now_referer', $ip);
            if (BotTriage::enforcing()) {
                if (!headers_sent()) {
                    header('HTTP/1.1 406 Not Acceptable');
                }
                exit(0);
            }
        }
    }

    // 2. Guest cart line cap.
    $maxLines = BotTriage::num('BOT_TRIAGE_GUEST_CART_LINES', 0, 0);
    if ($maxLines < 1 || !isset($_SESSION['cart']) || !is_object($_SESSION['cart'])) {
        return;
    }
    $loggedIn = !empty($_SESSION['customer_id'])
        && (!function_exists('zen_in_guest_checkout') || !zen_in_guest_checkout());
    if ($loggedIn) {
        return;
    }
    $lines = is_array($_SESSION['cart']->contents ?? null) ? count($_SESSION['cart']->contents) : 0;
    if ($lines < $maxLines) {
        return;
    }
    // A product already in the cart (any of the three actions) is a quantity change: allowed.
    $ids = [];
    if ($action === 'multiple_products_add_product') {
        foreach ((array)($_POST['products_id'] ?? []) as $pid => $qty) {
            if ((float)$qty > 0) {
                $ids[] = (int)$pid;
            }
        }
    } else {
        $ids[] = (int)($_POST['products_id'] ?? ($_GET['products_id'] ?? 0));
    }
    $attributes = (isset($_POST['id']) && is_array($_POST['id'])) ? $_POST['id'] : [];
    $allInCart = $ids !== [];
    foreach ($ids as $pid) {
        $uprid = function_exists('zen_get_uprid') ? zen_get_uprid($pid, $action === 'add_product' ? $attributes : []) : (string)$pid;
        if (!$_SESSION['cart']->in_cart($uprid) && !$_SESSION['cart']->in_cart((string)$pid)) {
            $allInCart = false;
            break;
        }
    }
    if ($allInCart) {
        return;
    }
    BotTriage::logEvent(BotTriage::enforcing() ? 'refused' : 'would_refuse', 'guest_cart_lines', $ip, "$lines lines");
    if (!BotTriage::enforcing()) {
        return;
    }
    if (isset($GLOBALS['messageStack']) && is_object($GLOBALS['messageStack'])) {
        $GLOBALS['messageStack']->add_session('login', sprintf(BotTriage::text('BOT_TRIAGE_CART_LIMIT_LOGIN'), $maxLines), 'caution');
    }
    zen_redirect(zen_href_link(FILENAME_LOGIN, '', 'SSL'));
})();
