<?php
/**
 * Bot Triage -- the real-visitor step on the admin side (breakpoint 55).
 * See BotTriage::resolveClientIp().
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

// Zen Cart 1.5.8 doesn't load a plugin's admin extra_datafiles; 2.0 and later do. Either way.
require_once __DIR__ . '/../extra_datafiles/bot_triage_filenames.php';

BotTriage::defineTables();
if (BotTriage::enabled()) {
    BotTriage::resolveClientIp();
}
