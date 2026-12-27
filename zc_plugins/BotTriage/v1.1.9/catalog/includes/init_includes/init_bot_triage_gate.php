<?php
/**
 * Bot Triage -- the gate, storefront breakpoint 65 (after settings and core functions, before
 * sessions, before the cart handler). In order:
 *
 *   1. a Turnstile answer posted back from the check page
 *   2. a valid pass cookie (the visitor passed the check recently): let through
 *   3. the whitelist: let through
 *   4. the block list: refused (enforce mode)
 *   5. a search engine, by the engines' own published address lists: let through
 *   6. a country or network the owner listed for the whole storefront: refused with 403 (enforce)
 *   7. the rate limits: one write and one read on the counter table (spike S3), then
 *      an active ban, or a limit crossed, means refused or sent to the Turnstile check
 *
 * If one of Bot Triage's own tables fails, the visitor is let through: a firewall that breaks
 * never takes the store down with it (BotTriage::q()).
 *
 * Watch mode (the install default) records what would have been refused and lets everything
 * through. ajax.php never counts toward the page limits; it has its own two, per 10 seconds (spike
 * S8) and per minute (so a bot can't keep a steady pace just under the 10-second limit).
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

(static function () {
    if (!BotTriage::enabled()) {
        return;
    }
    $ip = BotTriage::clientIp();
    if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
        return;
    }
    $key = BotTriage::key($ip);
    $now = time();
    $isAjax = defined('IS_AJAX_REQUEST') || basename((string)($_SERVER['SCRIPT_NAME'] ?? '')) === 'ajax.php';

    // The page sent instead of the store's: a refusal (429), the Turnstile check (429), or a
    // blocked country or network (403: waiting won't help, so no Retry-After).
    $respond = static function (string $kind, int $retryAfter) use ($ip) {
        $titleKey = $kind === 'challenge' ? 'BOT_TRIAGE_CHALLENGE_TITLE' : ($kind === 'blocked' ? 'BOT_TRIAGE_NOT_AVAILABLE_TITLE' : 'BOT_TRIAGE_REFUSED_TITLE');
        if (!headers_sent()) {
            http_response_code($kind === 'blocked' ? 403 : 429);
            if ($kind !== 'blocked') {
                header('Retry-After: ' . max(1, $retryAfter));
            }
            header('Cache-Control: no-store');
            header('Content-Type: text/html; charset=utf-8');
            header('X-Robots-Tag: noindex');
        }
        $h = static function ($s) {
            return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
        };
        $return = (string)($_SERVER['REQUEST_URI'] ?? '/');
        echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="robots" content="noindex">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<title>' . $h(BotTriage::text($titleKey)) . '</title>';
        if ($kind === 'challenge') {
            echo '<script src="https://challenges.cloudflare.com/turnstile/v0/api.js" async defer></script>';
        }
        echo '<style>body{font-family:system-ui,sans-serif;max-width:32rem;margin:4rem auto;padding:0 1rem;color:#111;background:#fff}'
            . 'h1{font-size:1.5rem}button{font-size:1rem;padding:.5rem 1rem;color:#fff;background:#0b3d91;border:0;border-radius:4px}'
            . 'button:hover,button:focus{background:#072a66}</style></head><body><main>';
        if ($kind === 'challenge') {
            $keys = BotTriage::turnstileKeys();
            echo '<h1>' . $h(BotTriage::text('BOT_TRIAGE_CHALLENGE_TITLE')) . '</h1>'
                . '<p>' . $h(BotTriage::text('BOT_TRIAGE_CHALLENGE_TEXT')) . '</p>'
                . '<form method="post" action="' . $h($return) . '">'
                . '<input type="hidden" name="bt_challenge" value="1">'
                . '<input type="hidden" name="bt_return" value="' . $h($return) . '">'
                . '<div class="cf-turnstile" data-sitekey="' . $h($keys['site'] ?? '') . '" data-callback="btDone"></div>'
                . '<p><button type="submit">' . $h(BotTriage::text('BOT_TRIAGE_CHALLENGE_BUTTON')) . '</button></p>'
                . '</form><script>function btDone(){document.forms[0].submit();}</script>';
        } elseif ($kind === 'blocked') {
            echo '<h1>' . $h(BotTriage::text('BOT_TRIAGE_NOT_AVAILABLE_TITLE')) . '</h1>'
                . '<p>' . $h(BotTriage::text('BOT_TRIAGE_NOT_AVAILABLE_TEXT')) . '</p>';
        } else {
            echo '<h1>' . $h(BotTriage::text('BOT_TRIAGE_REFUSED_TITLE')) . '</h1>'
                . '<p>' . $h(BotTriage::text('BOT_TRIAGE_REFUSED_TEXT')) . '</p>';
        }
        echo '</main></body></html>';
        exit;
    };

    // Refuse, challenge, or (watch mode) just let it through.
    $decide = static function (string $reason, bool $mayChallenge, int $retryAfter) use ($respond) {
        if (!BotTriage::enforcing()) {
            return;
        }
        $respond(($mayChallenge && BotTriage::challengeAvailable()) ? 'challenge' : 'refused', $retryAfter);
    };

    // 1. The check page posted back.
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['bt_challenge']) && BotTriage::challengeAvailable()) {
        if (BotTriage::verifyTurnstile(BotTriage::reqString($_POST['cf-turnstile-response'] ?? ''), $ip)) {
            BotTriage::setPassCookie($ip);
            BotTriage::q("DELETE FROM " . TABLE_BOT_TRIAGE_BANS . " WHERE k = '" . BotTriage::esc($key) . "' LIMIT 1");
            BotTriage::logEvent('passed', 'turnstile', $ip);
            $back = BotTriage::reqString($_POST['bt_return'] ?? '/', '/');
            if ($back === '' || $back[0] !== '/' || strpos($back, '//') === 0 || strpos($back, '\\') !== false || preg_match('/[\x00-\x1F\x7F]/', $back)) {
                $back = '/';   // same-site paths only: never an open redirect
            }
            header('Location: ' . $back, true, 303);
            exit;
        }
        BotTriage::logEvent('failed', 'turnstile', $ip);
        $respond('challenge', 60);
    }

    // 2. Passed the check recently.
    if (BotTriage::passCookieValid($ip)) {
        BotTriage::$verifiedThisRequest = true;
        return;
    }

    // 3. Whitelist, or Zen Cart's own Down For Maintenance (exclude this IP-Address) list.
    if (BotTriage::exempt($ip)) {
        return;
    }

    // 4. Block list.
    if (BotTriage::ipInList($ip, BotTriage::listSetting('BOT_TRIAGE_BLOCKLIST'))) {
        BotTriage::logEvent(BotTriage::enforcing() ? 'refused' : 'would_refuse', 'blocklist', $ip);
        $decide('blocklist', false, 3600);
        return;
    }

    // 5. Search engines, by their published address lists. A user agent alone never exempts.
    if (BotTriage::crawler($ip) !== '') {
        return;
    }

    // 6. Blocked countries and networks, only those the owner listed with "Whole Storefront"
    //    (both lists are empty at install, so this costs nothing until then). Recorded once an
    //    hour per address, since a blocked visitor is refused on every page. The server's own
    //    address (its web crons calling the store) is never refused here; it goes on to step 7.
    foreach (['country', 'network'] as $kind) {
        if (BotTriage::blockScope($kind) !== 'storewide') {
            continue;
        }
        $code = BotTriage::blockedBy($ip, $kind);
        if ($code === '') {
            continue;
        }
        if (BotTriage::isServerItself($ip)) {
            break;
        }
        BotTriage::logEventHourly(BotTriage::enforcing() ? 'refused' : 'would_refuse', 'blocked_' . $kind, $ip, BotTriage::blockLabel($kind, $code));
        if (BotTriage::enforcing()) {
            $respond('blocked', 0);
        }
        return;
    }

    // 7. Rate limits: one write, one read.
    $k = BotTriage::esc($key);
    if ($isAjax) {
        $insert = "($now, 0, $now, 0, $now, 1, $now, 1)";
        $update = "a_count = IF(a_start > $now - 10, a_count + 1, 1), a_start = IF(a_start > $now - 10, a_start, $now),"
            . " am_count = IF(am_start > $now - 60, am_count + 1, 1), am_start = IF(am_start > $now - 60, am_start, $now)";
    } else {
        $insert = "($now, 1, $now, 1, $now, 0, $now, 0)";
        $update = "b_count = IF(b_start > $now - 10, b_count + 1, 1), b_start = IF(b_start > $now - 10, b_start, $now),"
            . " m_count = IF(m_start > $now - 60, m_count + 1, 1), m_start = IF(m_start > $now - 60, m_start, $now)";
    }
    BotTriage::q(
        "INSERT INTO " . TABLE_BOT_TRIAGE_COUNTERS . " (k, b_start, b_count, m_start, m_count, a_start, a_count, am_start, am_count)
         VALUES ('$k', " . substr($insert, 1) . "
         ON DUPLICATE KEY UPDATE $update"
    );
    if (BotTriage::$storageFailed) {
        // The counters can't be written (a damaged or outdated table): let the visitor through
        // rather than take the store down. BotTriage::q() noted it for the Status tab.
        return;
    }
    $row = BotTriage::q(
        "SELECT c.b_count, c.m_count, c.a_count, c.am_count, b.expires
           FROM " . TABLE_BOT_TRIAGE_COUNTERS . " c
           LEFT JOIN " . TABLE_BOT_TRIAGE_BANS . " b ON b.k = c.k
          WHERE c.k = '$k' LIMIT 1"
    );

    // Housekeeping on about 1 request in 50, in batches of 500 rows (spike S3).
    if (mt_rand(1, 50) === 1) {
        $days = BotTriage::num('BOT_TRIAGE_KEEP_DAYS', 30, 1);
        BotTriage::q("DELETE FROM " . TABLE_BOT_TRIAGE_COUNTERS . " WHERE m_start < " . ($now - 120) . " AND a_start < " . ($now - 120) . " AND am_start < " . ($now - 120) . " LIMIT 500");
        BotTriage::q("DELETE FROM " . TABLE_BOT_TRIAGE_BANS . " WHERE expires < $now LIMIT 500");
        BotTriage::q("DELETE FROM " . TABLE_BOT_TRIAGE_EVENTS . " WHERE created_at < DATE_SUB(NOW(), INTERVAL $days DAY) LIMIT 500");
        BotTriage::q("DELETE FROM " . TABLE_BOT_TRIAGE_DEFERRALS . " WHERE occurred_at < DATE_SUB(NOW(), INTERVAL 2 DAY) LIMIT 500");
        BotTriage::q("DELETE FROM " . TABLE_BOT_TRIAGE_MESSAGES . " WHERE created_at < DATE_SUB(NOW(), INTERVAL 2 DAY) LIMIT 500");
        BotTriage::q("DELETE FROM " . TABLE_BOT_TRIAGE_IPINFO . " WHERE checked_at < DATE_SUB(NOW(), INTERVAL 30 DAY) LIMIT 500");
        $signupDays = BotTriage::num('BOT_TRIAGE_SIGNUP_KEEP_DAYS', 90, 1);
        BotTriage::q("DELETE FROM " . TABLE_BOT_TRIAGE_SIGNUPS . " WHERE created_at < DATE_SUB(NOW(), INTERVAL $signupDays DAY) LIMIT 500");
    }

    if ($row->EOF) {
        return;
    }

    $burst = BotTriage::num('BOT_TRIAGE_BURST_LIMIT', 20, 1);
    $minute = BotTriage::num('BOT_TRIAGE_MINUTE_LIMIT', 60, 1);
    $ajax = BotTriage::num('BOT_TRIAGE_AJAX_LIMIT', 60, 1);
    $ajaxMinute = BotTriage::num('BOT_TRIAGE_AJAX_MINUTE_LIMIT', 120, 1);
    $b = (int)$row->fields['b_count'];
    $m = (int)$row->fields['m_count'];
    $a = (int)$row->fields['a_count'];
    $am = (int)($row->fields['am_count'] ?? 0);
    if ($isAjax) {
        // Two windows, like the page limits: a burst, and a steady pace kept just under it.
        $reason = $a > $ajax ? 'ajax_limit' : ($am > $ajaxMinute ? 'ajax_minute_limit' : '');
        $crossing = ($a === $ajax + 1 || $am === $ajaxMinute + 1);
    } else {
        $reason = $b > $burst ? 'burst_limit' : ($m > $minute ? 'minute_limit' : '');
        $crossing = ($b === $burst + 1 || $m === $minute + 1);
    }
    $expires = (int)($row->fields['expires'] ?? 0);
    if ($expires > $now) {
        // Already banned. Crossing a limit again while banned means the visitor ignored the
        // Turnstile check and kept going: that's the "confirmed abuser" worth reporting.
        if ($reason !== '' && $crossing && BotTriage::challengeAvailable()) {
            BotTriage::reportAbuser($ip, 'kept requesting past a failed or ignored human check');
        }
        $decide('banned', true, $expires - $now);
        return;
    }
    if ($reason === '') {
        return;
    }

    if ($crossing) {
        $detail = $isAjax ? "ajax $a in 10 s, $am in 60 s" : "$b in 10 s, $m in 60 s";
        if (BotTriage::enforcing()) {
            $banMinutes = BotTriage::num('BOT_TRIAGE_BAN_MINUTES', 30, 1);
            BotTriage::q(
                "INSERT INTO " . TABLE_BOT_TRIAGE_BANS . " (k, reason, expires, created_at, hits)
                 VALUES ('$k', '" . BotTriage::esc($reason) . "', " . ($now + 60 * $banMinutes) . ", NOW(), 1)
                 ON DUPLICATE KEY UPDATE reason = VALUES(reason), expires = VALUES(expires), hits = hits + 1"
            );
            BotTriage::logEvent('refused', $reason, $ip, $detail);
            BotTriage::recordDeferral($ip, BotTriage::challengeAvailable() ? 'challenge' : 'block', $reason);
            if (!BotTriage::challengeAvailable()) {
                // Without the Turnstile check, crossing the limit is the confirmation.
                BotTriage::reportAbuser($ip, 'exceeded the store\'s request rate limit (' . $detail . ')');
            }
        } else {
            BotTriage::logEvent('would_refuse', $reason, $ip, $detail);
        }
    }
    $decide($reason, true, 60);
})();
