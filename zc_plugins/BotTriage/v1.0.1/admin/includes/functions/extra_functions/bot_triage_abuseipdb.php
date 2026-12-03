<?php
/**
 * Bot Triage -- AbuseIPDB's admin side (its "Defer to External Triage" setting and the Who's
 * Online badge) looks for the companion class, so load it in the admin as well.
 *
 * @package  BotTriage
 * @license  https://www.gnu.org/licenses/old-licenses/gpl-2.0.html GNU General Public License v2.0
 */

if (!defined('IS_ADMIN_FLAG')) {
    die('Illegal Access');
}
require_once __DIR__ . '/../../../../catalog/includes/classes/AbuseIpdbDeferralHelper.php';
