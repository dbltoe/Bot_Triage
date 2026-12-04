<?php
/**
 * Bot Triage -- storefront load points.
 *
 *   0    the AbuseIPDB companion class (AbuseIPDB's observer runs much later, at the page head)
 *   64   the real-visitor step: after settings (30) and core functions (60), before init_sessions
 *        (70) copies zen_get_ip_address() into REMOTE_ADDR
 *   65   the gate: whitelist, block list, search engines, rate limits, bans, Turnstile check.
 *        A request refused here never gets a session (spike S1)
 *   139  the cart guards, just before core's cart handler (140) acts on add-to-cart and buy_now
 *
 * Zen Cart sorts these numbers (InitSystem ksort, 1.5.8 to 3.0.0), and plugin init scripts are
 * found inside the plugin folder on every one of those releases.
 *
 * @package  BotTriage
 * @license  https://www.gnu.org/licenses/old-licenses/gpl-2.0.html GNU General Public License v2.0
 */

if (!defined('IS_ADMIN_FLAG')) {
    die('Illegal Access');
}

$autoLoadConfig[0][] = [
    'autoType' => 'class',
    'loadFile' => 'AbuseIpdbDeferralHelper.php',
];
$autoLoadConfig[64][] = [
    'autoType' => 'init_script',
    'loadFile' => 'init_bot_triage_realip.php',
];
$autoLoadConfig[65][] = [
    'autoType' => 'init_script',
    'loadFile' => 'init_bot_triage_gate.php',
];
$autoLoadConfig[139][] = [
    'autoType' => 'init_script',
    'loadFile' => 'init_bot_triage_cart.php',
];
