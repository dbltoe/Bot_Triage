<?php
/**
 * Bot Triage -- the real-visitor step, storefront breakpoint 64. See BotTriage::resolveClientIp().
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

BotTriage::defineTables();
if (BotTriage::enabled()) {
    BotTriage::resolveClientIp();
}
