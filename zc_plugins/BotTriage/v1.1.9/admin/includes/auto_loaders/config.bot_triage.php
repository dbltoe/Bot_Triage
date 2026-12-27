<?php
/**
 * Bot Triage -- admin load point: the real-visitor step at breakpoint 55, after the admin's
 * settings (20) and core functions (40), before admin init_sessions (60) copies
 * zen_get_ip_address() into REMOTE_ADDR. Admin logins and the activity log then see the real
 * address too.
 *
 * @package  BotTriage
 * @license  https://www.gnu.org/licenses/old-licenses/gpl-2.0.html GNU General Public License v2.0
 */

if (!defined('IS_ADMIN_FLAG')) {
    die('Illegal Access');
}

$autoLoadConfig[55][] = [
    'autoType' => 'init_script',
    'loadFile' => 'init_bot_triage_admin_realip.php',
];

// Just after Zen Cart loads the admin's languages (65): English menu labels a translation leaves out.
$autoLoadConfig[66][] = [
    'autoType' => 'init_script',
    'loadFile' => 'init_bot_triage_admin_language.php',
];
