<?php
/**
 * Bot Triage -- English menu labels on the admin side (breakpoint 66, just after Zen Cart
 * loads the admin's languages at 65). Zen Cart 1.5.8 and 2.0 load a plugin's admin wording only
 * from the admin's own language folder, so an admin in a language Bot Triage has no translation
 * for would lose the Bot Triage menu entries. See BotTriage::defineMissing().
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

BotTriage::defineMissing(__DIR__ . '/../languages/english/extra_definitions/lang.bot_triage.php');
