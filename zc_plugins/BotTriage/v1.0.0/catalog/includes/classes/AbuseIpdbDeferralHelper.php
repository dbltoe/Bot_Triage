<?php
/**
 * Bot Triage -- AbuseIPDB's companion contract (AbuseIPDB v4.0.16 to v4.0.18; spike S6).
 *
 * AbuseIPDB finds this file by its path (zc_plugins/<key>/<version>/catalog/includes/classes/
 * AbuseIpdbDeferralHelper.php) and then loads its own observer later, so Bot Triage runs first.
 * With AbuseIPDB's "Defer to External Triage" setting on, it asks:
 *
 *   shouldDefer($ip)        true = Bot Triage has already handled this request: skip the lookup.
 *                           Bot Triage says so when the visitor passed the Turnstile check.
 *   getDeferralTableName()  Bot Triage's table of recent refusals and checks. AbuseIPDB skips any
 *                           address with a fresh row and shows a gray "Deferred" badge in Who's Online.
 *
 * The class name is global. If another plugin already declared it, Bot Triage stands back rather
 * than stopping the store with a duplicate-class error; its status panel says which.
 *
 * @package  BotTriage
 * @license  https://www.gnu.org/licenses/old-licenses/gpl-2.0.html GNU General Public License v2.0
 */

if (!defined('IS_ADMIN_FLAG')) {
    die('Illegal Access');
}

if (!class_exists('AbuseIpdbDeferralHelper', false)) {
    if (!class_exists('BotTriage', false)) {
        require_once dirname(__DIR__, 3) . '/shared/BotTriage.php';
    }

    class AbuseIpdbDeferralHelper
    {
        const OWNER = 'BotTriage';

        public static function shouldDefer($ip): bool
        {
            return BotTriage::enabled() && BotTriage::$verifiedThisRequest;
        }

        public static function getDeferralTableName(): string
        {
            return 'bot_triage_deferrals';
        }
    }
}
