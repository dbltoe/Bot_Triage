<?php
/**
 * Bot Triage -- admin page name. Loaded per plugin from v2.0.0 on, and by this plugin's own
 * admin startup step on every release.
 *
 * @package  BotTriage
 * @license  https://www.gnu.org/licenses/old-licenses/gpl-2.0.html GNU General Public License v2.0
 */

if (!defined('IS_ADMIN_FLAG')) {
    die('Illegal Access');
}

if (!defined('FILENAME_BOT_TRIAGE')) {
    define('FILENAME_BOT_TRIAGE', 'bot_triage');
}
