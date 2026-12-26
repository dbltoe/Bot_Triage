<?php
/**
 * Bot Triage -- signup rules (SCOPE 3.7). Found by core's init_observers.php through its file name
 * (auto.bot_triage_signup.php -> zcObserverBotTriageSignup); no auto_loader entry, which would load
 * it twice.
 *
 *   NOTIFY_HEADER_START_CREATE_ACCOUNT, NOTIFY_HEADER_START_LOGIN   the pages that show the
 *       create-account form (OPC's registration form is on the Create Account page): a GET notes
 *       the time in the session, for the form-shown-first check.
 *   NOTIFY_CREATE_ACCOUNT_VALIDATION_CHECK          core's Create Account form and One Page
 *       Checkout's registration form (1.5.8 to 3.0.0; OPC 2.6.4 and 2.7.0, spike S9). Runs the
 *       owner's blocked countries and networks, the form-shown-first check (the form must have
 *       been shown in this session at least Signup Form Seconds earlier), the hosting-network
 *       check and the daily caps (with Refuse Signups Quietly on, a refusal raises the form's own
 *       spam flag instead, so the visitor sees core's "submitted for review" and nothing is made),
 *       records the attempt, and refuses (enforce mode) by
 *       setting the form's own $error, so no account row is written and no welcome email goes out.
 *   NOTIFY_MODULE_CREATE_ACCOUNT_ADDED_CUSTOMER_RECORD   core's Customer::create(), which both forms
 *       use: ties the recorded attempt to the new customer id. Accounts made some other way
 *       (PayPal Express, for example) get a row of their own.
 *
 * Browsing and guest checkout are never touched.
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

class zcObserverBotTriageSignup extends base
{
    public function __construct()
    {
        $this->attach($this, [
            'NOTIFY_HEADER_START_CREATE_ACCOUNT',
            'NOTIFY_HEADER_START_LOGIN',
            'NOTIFY_CREATE_ACCOUNT_VALIDATION_CHECK',
            'NOTIFY_MODULE_CREATE_ACCOUNT_ADDED_CUSTOMER_RECORD',
        ]);
    }

    public function update(&$class, $eventID, $p1 = null, &$p2 = null, &$p3 = null)
    {
        if (!BotTriage::enabled()) {
            return;
        }
        if ($eventID === 'NOTIFY_HEADER_START_CREATE_ACCOUNT' || $eventID === 'NOTIFY_HEADER_START_LOGIN') {
            $this->formShown();
            return;
        }
        BotTriage::defineTables();
        if ($eventID === 'NOTIFY_CREATE_ACCOUNT_VALIDATION_CHECK') {
            $this->checkSignup($p2);
        } elseif ($eventID === 'NOTIFY_MODULE_CREATE_ACCOUNT_ADDED_CUSTOMER_RECORD') {
            $this->linkCustomer(is_array($p1) ? (int)($p1['customer_id'] ?? 0) : 0);
        }
    }

    /**
     * The create-account form was shown: core's Create Account page (where One Page Checkout's
     * registration form also lives) or the login page, which carries the same form on most
     * templates. Only a GET counts: a POST that shows the form again after an error keeps the
     * first time, so a script that posts straight in never earns one (zencart/zencart#8073).
     */
    protected function formShown()
    {
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET' || !isset($_SESSION) || !is_array($_SESSION)) {
            return;
        }
        $_SESSION[BotTriage::FORM_SHOWN_KEY] = time();
    }

    /** @param mixed $error the form's own validation flag, passed by reference */
    protected function checkSignup(&$error)
    {
        if ($error === true) {
            return;   // the form already failed core's own checks: nothing to judge or record
        }
        $ip = BotTriage::clientIp();
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return;
        }
        $network = BotTriage::network($ip);
        $email = BotTriage::truncate(trim(BotTriage::reqString($_POST['email_address'] ?? '')), 96);

        $reason = '';
        $datacenter = '';
        $blocked = '';
        if (!BotTriage::ipInList($ip, BotTriage::listSetting('BOT_TRIAGE_WHITELIST'))) {
            // Countries and networks the owner listed: refused at signup whichever "Applies To" is chosen.
            foreach (['country', 'network'] as $kind) {
                $code = BotTriage::blockedBy($ip, $kind);
                if ($code !== '') {
                    $reason = 'blocked_' . $kind;
                    $blocked = BotTriage::blockLabel($kind, $code);
                    break;
                }
            }
            // The form must have been shown in this session, and at least N seconds ago.
            $minSeconds = BotTriage::num('BOT_TRIAGE_SIGNUP_MIN_SECONDS', 3, 0);
            if ($reason === '' && $minSeconds > 0) {
                $shown = $_SESSION[BotTriage::FORM_SHOWN_KEY] ?? null;
                if (!is_int($shown)) {
                    $reason = 'form_not_shown';
                } elseif (time() - $shown < $minSeconds) {
                    $reason = 'form_too_fast';
                }
            }
            if ($reason === '' && (string)BotTriage::cfg('BOT_TRIAGE_SIGNUP_NETWORK', 'refuse') !== 'off') {
                $datacenter = BotTriage::isDatacenter($ip);
                if ($datacenter !== '') {
                    $reason = 'hosting_network';
                }
            }
            if ($reason === '') {
                $perIp = BotTriage::num('BOT_TRIAGE_SIGNUP_MAX_PER_IP', 3, 0);
                $perNet = BotTriage::num('BOT_TRIAGE_SIGNUP_MAX_PER_NETWORK', 10, 0);
                $counts = BotTriage::q(
                    "SELECT SUM(ip = '" . BotTriage::esc($ip) . "') AS by_ip, COUNT(*) AS by_net
                       FROM " . TABLE_BOT_TRIAGE_SIGNUPS . "
                      WHERE network = '" . BotTriage::esc($network) . "'
                        AND verdict IN ('accepted', 'would_refuse')
                        AND created_at > DATE_SUB(NOW(), INTERVAL 1 DAY)"
                );
                if ($perIp > 0 && (int)($counts->fields['by_ip'] ?? 0) >= $perIp) {
                    $reason = 'per_address_cap';
                } elseif ($perNet > 0 && (int)($counts->fields['by_net'] ?? 0) >= $perNet) {
                    $reason = 'per_network_cap';
                }
            }
        }

        if ($reason === '') {
            $verdict = 'accepted';
        } else {
            $verdict = BotTriage::enforcing() ? 'refused' : 'would_refuse';
        }
        BotTriage::q(
            "INSERT INTO " . TABLE_BOT_TRIAGE_SIGNUPS . " (customers_id, ip, network, email, verdict, reason, datacenter, user_agent, created_at)
             VALUES (0, '" . BotTriage::esc($ip) . "', '" . BotTriage::esc($network) . "', '" . BotTriage::esc($email) . "',
                     '" . BotTriage::esc($verdict) . "', '" . BotTriage::esc($reason) . "', '" . BotTriage::esc($datacenter) . "',
                     '" . BotTriage::esc(BotTriage::truncate((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 255)) . "', NOW())"
        );
        BotTriage::$signupRowId = (int)BotTriage::db()->insert_ID();
        if ($reason !== '') {
            BotTriage::logEvent($verdict === 'refused' ? 'signup_refused' : 'signup_would_refuse', $reason, $ip, $email . ($blocked !== '' ? " ($blocked)" : ''));
        }

        if ($verdict !== 'refused') {
            return;
        }
        BotTriage::$signupRowId = 0;
        // Refuse Signups Quietly: raise the form's own spam flag instead of its error, so core (or
        // OPC's registration) says "your account request has been submitted for review" and creates
        // nothing. Both forms run at global scope and set $antiSpam before this notifier; if it
        // isn't there, this form works some other way, so the refusal says why as usual.
        if (BotTriage::on('BOT_TRIAGE_SIGNUP_QUIET') && array_key_exists('antiSpam', $GLOBALS)) {
            $GLOBALS['antiSpam'] = 'spam';
            return;
        }
        $error = true;
        if ($blocked !== '') {
            $messageKey = 'BOT_TRIAGE_SIGNUP_BLOCKED';
        } elseif ($reason === 'hosting_network') {
            $messageKey = 'BOT_TRIAGE_SIGNUP_REFUSED';
        } elseif ($reason === 'form_not_shown' || $reason === 'form_too_fast') {
            $messageKey = 'BOT_TRIAGE_SIGNUP_RELOAD';
        } else {
            $messageKey = 'BOT_TRIAGE_SIGNUP_TOO_MANY';
        }
        $message = BotTriage::text($messageKey);
        if (isset($GLOBALS['messageStack']) && is_object($GLOBALS['messageStack'])) {
            $GLOBALS['messageStack']->add('create_account', $message, 'error');
        }
    }

    protected function linkCustomer(int $customerId)
    {
        if ($customerId < 1) {
            return;
        }
        if (BotTriage::$signupRowId > 0) {
            BotTriage::q(
                "UPDATE " . TABLE_BOT_TRIAGE_SIGNUPS . " SET customers_id = " . $customerId . "
                  WHERE id = " . (int)BotTriage::$signupRowId . " LIMIT 1"
            );
            BotTriage::$signupRowId = 0;
            return;
        }
        $ip = BotTriage::clientIp();
        BotTriage::q(
            "INSERT INTO " . TABLE_BOT_TRIAGE_SIGNUPS . " (customers_id, ip, network, email, verdict, reason, datacenter, user_agent, created_at)
             VALUES (" . $customerId . ", '" . BotTriage::esc($ip) . "', '" . BotTriage::esc(BotTriage::network($ip)) . "', '',
                     'created_elsewhere', '', '', '" . BotTriage::esc(BotTriage::truncate((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 255)) . "', NOW())"
        );
    }
}
