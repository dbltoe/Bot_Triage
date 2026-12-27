<?php
/**
 * Bot Triage -- message limits: how many Contact Us and Ask a Question messages one address, and one
 * network, may send in 24 hours. Found by core's init_observers.php through its file name
 * (auto.bot_triage_messages.php -> zcObserverBotTriageMessages); no auto_loader entry, which would
 * load it twice.
 *
 *   NOTIFY_CONTACT_US_CAPTCHA_CHECK, NOTIFY_ASK_A_QUESTION_CAPTCHA_CHECK   a form was sent, and core
 *       hasn't decided yet: over a limit (enforce mode), the form's own $error is set, so core sends
 *       nothing and shows the form again, with a message saying why.
 *   NOTIFY_CONTACT_US_ACTION, NOTIFY_ASK_A_QUESTION_ACTION   core is about to send the email: this is
 *       the only place a message is counted, so a mistyped email address never uses one up.
 *
 * Both forms run at global scope and set $error and $antiSpam before the check (1.5.8 to 3.0.0). Only
 * the address, its network, the form and the time are kept, for two days: never the message or the
 * sender. An address that's exempt is neither checked nor counted.
 *
 * @package  BotTriage
 * @license  https://www.gnu.org/licenses/old-licenses/gpl-2.0.html GNU General Public License v2.0
 */

if (!defined('IS_ADMIN_FLAG')) {
    die('Illegal Access');
}
if (!class_exists('BotTriage', false)) {
    require_once dirname(__DIR__, 4) . '/shared/BotTriage.php';
}

class zcObserverBotTriageMessages extends base
{
    public function __construct()
    {
        $this->attach($this, [
            'NOTIFY_CONTACT_US_CAPTCHA_CHECK',
            'NOTIFY_ASK_A_QUESTION_CAPTCHA_CHECK',
            'NOTIFY_CONTACT_US_ACTION',
            'NOTIFY_ASK_A_QUESTION_ACTION',
        ]);
    }

    public function update(&$class, $eventID)
    {
        if (!BotTriage::enabled()) {
            return;
        }
        $perIp = BotTriage::num('BOT_TRIAGE_MESSAGE_MAX_PER_IP', 5, 0);
        $perNet = BotTriage::num('BOT_TRIAGE_MESSAGE_MAX_PER_NETWORK', 20, 0);
        if ($perIp === 0 && $perNet === 0) {
            return;
        }
        $ip = BotTriage::clientIp();
        if (filter_var($ip, FILTER_VALIDATE_IP) === false || BotTriage::exempt($ip)) {
            return;
        }
        BotTriage::defineTables();
        $form = strpos((string)$eventID, 'ASK_A_QUESTION') !== false ? 'ask_a_question' : 'contact_us';
        if (substr((string)$eventID, -7) === '_ACTION') {
            $this->countMessage($ip, $form);
        } else {
            $this->checkMessage($ip, $form, $perIp, $perNet);
        }
    }

    protected function checkMessage(string $ip, string $form, int $perIp, int $perNet)
    {
        // Another check (a captcha, Turnstile) already refused it, or core took it for spam and will
        // quietly send nothing: there's no message to judge.
        if (($GLOBALS['error'] ?? false) === true || ($GLOBALS['antiSpam'] ?? '') !== '') {
            return;
        }
        $counts = BotTriage::q(
            "SELECT SUM(ip_key = '" . BotTriage::esc(BotTriage::key($ip)) . "') AS by_ip, COUNT(*) AS by_net
               FROM " . TABLE_BOT_TRIAGE_MESSAGES . "
              WHERE network = '" . BotTriage::esc(BotTriage::network($ip)) . "'
                AND created_at > DATE_SUB(NOW(), INTERVAL 1 DAY)"
        );
        $byIp = (int)($counts->fields['by_ip'] ?? 0);
        $byNet = (int)($counts->fields['by_net'] ?? 0);
        if ($perIp > 0 && $byIp >= $perIp) {
            $reason = 'per_address_cap';
        } elseif ($perNet > 0 && $byNet >= $perNet) {
            $reason = 'per_network_cap';
        } else {
            return;
        }
        $enforcing = BotTriage::enforcing();
        BotTriage::logEvent($enforcing ? 'message_refused' : 'message_would_refuse', $reason, $ip, "$form: $byIp from this address, $byNet from its network in 24 hours");
        if (!$enforcing) {
            return;
        }
        $GLOBALS['error'] = true;
        // Both pages show the 'contact' messages above the form.
        if (isset($GLOBALS['messageStack']) && is_object($GLOBALS['messageStack'])) {
            $GLOBALS['messageStack']->add('contact', BotTriage::text('BOT_TRIAGE_MESSAGE_TOO_MANY'), 'error');
        }
    }

    protected function countMessage(string $ip, string $form)
    {
        BotTriage::q(
            "INSERT INTO " . TABLE_BOT_TRIAGE_MESSAGES . " (ip_key, network, form, created_at)
             VALUES ('" . BotTriage::esc(BotTriage::key($ip)) . "', '" . BotTriage::esc(BotTriage::network($ip)) . "', '" . BotTriage::esc($form) . "', NOW())"
        );
    }
}
