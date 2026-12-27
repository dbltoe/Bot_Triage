<?php
/**
 * Bot Triage -- Plugin Manager installer.
 *
 * Plain SQL through executeInstallerSql() only, so it runs on Zen Cart 1.5.8 through 3.0.0 (the
 * 2.1+ configuration helpers don't exist on 1.5.8 and 2.0). Every step is idempotent: an upgrade
 * is a re-run of the install.
 *
 * Tables (spike S3): the request counters live in a MEMORY table with a BTREE index on the window
 * column, so the per-request write never waits on disk; losing them on a database restart is
 * harmless. If the server doesn't offer MEMORY, they go in InnoDB. Bans, logs, signups, message
 * counts and the AbuseIPDB companion rows are InnoDB, because they must survive a restart.
 *
 * Settings install with Bot Triage switched on but in WATCH mode: it records what it would refuse
 * and refuses nothing until the store owner chooses Enforce.
 *
 * @package  BotTriage
 * @license  https://www.gnu.org/licenses/old-licenses/gpl-2.0.html GNU General Public License v2.0
 */

if (!defined('IS_ADMIN_FLAG')) {
    die('Illegal Access');
}

use Zencart\PluginSupport\ScriptedInstaller as ScriptedInstallBase;

class ScriptedInstaller extends ScriptedInstallBase
{
    public const CONFIG_GROUP_TITLE = 'Bot Triage';

    public const ADMIN_PAGE_KEYS = ['configBotTriage', 'toolsBotTriage'];

    public const PLUGIN_KEY = 'BotTriage';

    public const TABLES = [
        'TABLE_BOT_TRIAGE_COUNTERS', 'TABLE_BOT_TRIAGE_BANS', 'TABLE_BOT_TRIAGE_EVENTS', 'TABLE_BOT_TRIAGE_DEFERRALS', 'TABLE_BOT_TRIAGE_SIGNUPS',
        'TABLE_BOT_TRIAGE_MESSAGES', 'TABLE_BOT_TRIAGE_IPINFO', 'TABLE_BOT_TRIAGE_BLOCK_SOURCES', 'TABLE_BOT_TRIAGE_BLOCK_RANGES',
    ];

    protected function executeInstall()
    {
        $this->btDefineTables();
        if ($this->btCreateTables() === false) {
            return false;
        }
        $groupId = $this->btGetOrCreateConfigGroup();
        if ($groupId === 0) {
            return false;
        }
        if ($this->btAddConfigurationKeys($groupId) === false) {
            return false;
        }
        $this->btRegisterAdminPages($groupId);
        $this->btLog('Bot Triage: installed/upgraded. It starts in Watch mode: it records what it would refuse and refuses nothing until Mode is set to Enforce (Configuration, Bot Triage).', 'warning');
        $this->btRefreshPluginDescription();
        return true;
    }

    protected function executeUpgrade($oldVersion = null)
    {
        return $this->executeInstall();
    }

    protected function executeUninstall()
    {
        $this->btDefineTables();
        zen_deregister_admin_pages(self::ADMIN_PAGE_KEYS);
        $groupId = $this->btGetConfigGroupId();
        if ($groupId > 0) {
            $this->executeInstallerSql("DELETE FROM " . TABLE_CONFIGURATION . " WHERE configuration_group_id = " . $groupId);
            $this->executeInstallerSql("DELETE FROM " . TABLE_CONFIGURATION_GROUP . " WHERE configuration_group_id = " . $groupId);
        }
        $this->executeInstallerSql("DELETE FROM " . TABLE_CONFIGURATION . " WHERE configuration_key LIKE 'BOT\\_TRIAGE\\_%'");
        foreach (self::TABLES as $table) {
            $this->executeInstallerSql("DROP TABLE IF EXISTS " . constant($table));
        }
        $this->btLog('Bot Triage: uninstalled. Its settings, tables and logs were removed; no core file was ever changed.', 'warning');
        $this->btRefreshPluginDescription();
        return true;
    }

    // ---------------------------------------------------------------- tables

    /**
     * The table names, from the installer's own list, never from the BotTriage class: during an
     * upgrade the version being replaced has already loaded its own copy of that class, which
     * doesn't know a table this version adds.
     */
    protected function btDefineTables()
    {
        foreach (self::TABLES as $constant) {
            if (!defined($constant)) {
                define($constant, DB_PREFIX . strtolower(substr($constant, strlen('TABLE_'))));
            }
        }
    }

    protected function btMemoryEngineAvailable()
    {
        $row = $this->dbConn->Execute("SELECT SUPPORT FROM information_schema.ENGINES WHERE ENGINE = 'MEMORY' LIMIT 1");
        return !$row->EOF && in_array(strtoupper((string)$row->fields['SUPPORT']), ['YES', 'DEFAULT'], true);
    }

    /**
     * A counters table from before the per-minute ajax window has no am_count column. Its rows are
     * only running counts, so it's dropped and made again rather than altered.
     */
    protected function btDropOutdatedCounters()
    {
        $columns = $this->dbConn->Execute(
            "SELECT COLUMN_NAME FROM information_schema.COLUMNS
              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '" . $this->dbConn->prepare_input(TABLE_BOT_TRIAGE_COUNTERS) . "'"
        );
        $names = [];
        foreach ($columns as $column) {
            $names[] = strtolower((string)($column['COLUMN_NAME'] ?? ''));
        }
        if ($names !== [] && !in_array('am_count', $names, true)) {
            return $this->executeInstallerSql("DROP TABLE IF EXISTS " . TABLE_BOT_TRIAGE_COUNTERS);
        }
        return true;
    }

    protected function btCreateTables()
    {
        if ($this->btDropOutdatedCounters() === false) {
            return false;
        }
        $counterEngine = $this->btMemoryEngineAvailable() ? 'MEMORY' : 'InnoDB';
        $statements = [
            "CREATE TABLE IF NOT EXISTS " . TABLE_BOT_TRIAGE_COUNTERS . " (
                k VARCHAR(45) NOT NULL,
                b_start INT UNSIGNED NOT NULL DEFAULT 0,
                b_count SMALLINT UNSIGNED NOT NULL DEFAULT 0,
                m_start INT UNSIGNED NOT NULL DEFAULT 0,
                m_count SMALLINT UNSIGNED NOT NULL DEFAULT 0,
                a_start INT UNSIGNED NOT NULL DEFAULT 0,
                a_count SMALLINT UNSIGNED NOT NULL DEFAULT 0,
                am_start INT UNSIGNED NOT NULL DEFAULT 0,
                am_count SMALLINT UNSIGNED NOT NULL DEFAULT 0,
                PRIMARY KEY (k),
                KEY idx_bt_m_start (m_start) USING BTREE
            ) ENGINE=$counterEngine",
            "CREATE TABLE IF NOT EXISTS " . TABLE_BOT_TRIAGE_BANS . " (
                k VARCHAR(45) NOT NULL,
                reason VARCHAR(32) NOT NULL DEFAULT '',
                expires INT UNSIGNED NOT NULL DEFAULT 0,
                created_at DATETIME NOT NULL,
                hits INT UNSIGNED NOT NULL DEFAULT 1,
                PRIMARY KEY (k),
                KEY idx_bt_expires (expires)
            ) ENGINE=InnoDB",
            "CREATE TABLE IF NOT EXISTS " . TABLE_BOT_TRIAGE_EVENTS . " (
                id INT UNSIGNED NOT NULL AUTO_INCREMENT,
                event VARCHAR(24) NOT NULL,
                reason VARCHAR(64) NOT NULL DEFAULT '',
                ip VARCHAR(45) NOT NULL DEFAULT '',
                ip_key VARCHAR(45) NOT NULL DEFAULT '',
                detail VARCHAR(255) NOT NULL DEFAULT '',
                user_agent VARCHAR(255) NOT NULL DEFAULT '',
                page VARCHAR(255) NOT NULL DEFAULT '',
                created_at DATETIME NOT NULL,
                PRIMARY KEY (id),
                KEY idx_bt_created (created_at),
                KEY idx_bt_event (event, created_at),
                KEY idx_bt_ip (ip)
            ) ENGINE=InnoDB",
            "CREATE TABLE IF NOT EXISTS " . TABLE_BOT_TRIAGE_DEFERRALS . " (
                ip VARCHAR(45) NOT NULL,
                decision VARCHAR(20) NOT NULL DEFAULT '',
                reason VARCHAR(100) DEFAULT NULL,
                occurred_at DATETIME NOT NULL,
                defer_count INT UNSIGNED NOT NULL DEFAULT 0,
                PRIMARY KEY (ip),
                KEY idx_bt_occurred (occurred_at)
            ) ENGINE=InnoDB",
            "CREATE TABLE IF NOT EXISTS " . TABLE_BOT_TRIAGE_SIGNUPS . " (
                id INT UNSIGNED NOT NULL AUTO_INCREMENT,
                customers_id INT NOT NULL DEFAULT 0,
                ip VARCHAR(45) NOT NULL DEFAULT '',
                network VARCHAR(50) NOT NULL DEFAULT '',
                email VARCHAR(96) NOT NULL DEFAULT '',
                verdict VARCHAR(20) NOT NULL DEFAULT '',
                reason VARCHAR(32) NOT NULL DEFAULT '',
                datacenter VARCHAR(16) NOT NULL DEFAULT '',
                user_agent VARCHAR(255) NOT NULL DEFAULT '',
                created_at DATETIME NOT NULL,
                PRIMARY KEY (id),
                KEY idx_bt_customer (customers_id),
                KEY idx_bt_network (network, created_at),
                KEY idx_bt_created (created_at)
            ) ENGINE=InnoDB",
            // Contact Us and Ask a Question messages sent, for the daily limits: never who or what.
            "CREATE TABLE IF NOT EXISTS " . TABLE_BOT_TRIAGE_MESSAGES . " (
                id INT UNSIGNED NOT NULL AUTO_INCREMENT,
                ip_key VARCHAR(45) NOT NULL DEFAULT '',
                network VARCHAR(50) NOT NULL DEFAULT '',
                form VARCHAR(16) NOT NULL DEFAULT '',
                created_at DATETIME NOT NULL,
                PRIMARY KEY (id),
                KEY idx_bt_network (network, created_at),
                KEY idx_bt_created (created_at)
            ) ENGINE=InnoDB",
            "CREATE TABLE IF NOT EXISTS " . TABLE_BOT_TRIAGE_IPINFO . " (
                ip VARCHAR(45) NOT NULL,
                usage_type VARCHAR(64) NOT NULL DEFAULT '',
                checked_at DATETIME NOT NULL,
                PRIMARY KEY (ip)
            ) ENGINE=InnoDB",
            // The countries and networks the owner listed, as downloaded (one row each).
            "CREATE TABLE IF NOT EXISTS " . TABLE_BOT_TRIAGE_BLOCK_SOURCES . " (
                kind VARCHAR(8) NOT NULL,
                code VARCHAR(12) NOT NULL,
                name VARCHAR(128) NOT NULL DEFAULT '',
                ranges INT UNSIGNED NOT NULL DEFAULT 0,
                prefixes MEDIUMTEXT NOT NULL,
                fetched_at DATETIME NOT NULL,
                PRIMARY KEY (kind, code)
            ) ENGINE=InnoDB",
            // Their ranges merged, for one indexed read: addresses as 16 bytes (IPv4 mapped).
            "CREATE TABLE IF NOT EXISTS " . TABLE_BOT_TRIAGE_BLOCK_RANGES . " (
                kind VARCHAR(8) NOT NULL,
                ip_from BINARY(16) NOT NULL,
                ip_to BINARY(16) NOT NULL,
                code VARCHAR(12) NOT NULL,
                PRIMARY KEY (kind, ip_from)
            ) ENGINE=InnoDB",
        ];
        foreach ($statements as $sql) {
            if ($this->executeInstallerSql($sql) === false) {
                return false;
            }
        }
        return true;
    }

    // ---------------------------------------------------------------- settings

    protected function btGetConfigGroupId()
    {
        $check = $this->dbConn->Execute(
            "SELECT configuration_group_id FROM " . TABLE_CONFIGURATION_GROUP . "
              WHERE configuration_group_title = '" . $this->dbConn->prepare_input(self::CONFIG_GROUP_TITLE) . "' LIMIT 1"
        );
        return $check->EOF ? 0 : (int)$check->fields['configuration_group_id'];
    }

    protected function btGetOrCreateConfigGroup()
    {
        $groupId = $this->btGetConfigGroupId();
        if ($groupId > 0) {
            return $groupId;
        }
        $created = $this->executeInstallerSql(
            "INSERT INTO " . TABLE_CONFIGURATION_GROUP . " (configuration_group_title, configuration_group_description, sort_order, visible)
             VALUES ('" . $this->dbConn->prepare_input(self::CONFIG_GROUP_TITLE) . "', 'Bot Triage: early rate limits, bans, search-engine checks and signup rules.', 0, 1)"
        );
        if ($created === false) {
            return 0;
        }
        $groupId = $this->btGetConfigGroupId();
        if ($groupId > 0) {
            $this->executeInstallerSql("UPDATE " . TABLE_CONFIGURATION_GROUP . " SET sort_order = $groupId WHERE configuration_group_id = $groupId LIMIT 1");
        }
        return $groupId;
    }

    protected function btSqlOrNull($value)
    {
        return ($value === '' || $value === null) ? 'NULL' : "'" . $this->dbConn->prepare_input($value) . "'";
    }

    protected function btAddConfigurationKeys($groupId)
    {
        foreach ($this->btConfigurationKeys() as $key) {
            $insert = "INSERT IGNORE INTO " . TABLE_CONFIGURATION . "
                (configuration_title, configuration_key, configuration_value, configuration_description,
                 configuration_group_id, sort_order, date_added, use_function, set_function, val_function)
                VALUES ('" . $this->dbConn->prepare_input($key['title']) . "', '" . $this->dbConn->prepare_input($key['key']) . "',
                        '" . $this->dbConn->prepare_input($key['value']) . "', '" . $this->dbConn->prepare_input($key['description']) . "',
                        " . (int)$groupId . ", " . (int)$key['sort_order'] . ", now(),
                        " . $this->btSqlOrNull($key['use_function']) . ", " . $this->btSqlOrNull($key['set_function']) . ", NULL)";
            if ($this->executeInstallerSql($insert) === false) {
                return false;
            }
            // Refresh wording and placement on upgrade without touching the store's chosen value.
            $update = "UPDATE " . TABLE_CONFIGURATION . "
                SET configuration_title = '" . $this->dbConn->prepare_input($key['title']) . "',
                    configuration_description = '" . $this->dbConn->prepare_input($key['description']) . "',
                    configuration_group_id = " . (int)$groupId . ", sort_order = " . (int)$key['sort_order'] . ",
                    use_function = " . $this->btSqlOrNull($key['use_function']) . ", set_function = " . $this->btSqlOrNull($key['set_function']) . "
              WHERE configuration_key = '" . $this->dbConn->prepare_input($key['key']) . "' LIMIT 1";
            if ($this->executeInstallerSql($update) === false) {
                return false;
            }
        }
        return true;
    }

    protected function btSelect(array $options)
    {
        return "zen_cfg_select_option(array('" . implode("', '", $options) . "'),";
    }

    protected function btConfigurationKeys()
    {
        $key = static function ($k, $title, $value, $description, $sort, $set = '', $use = '') {
            return ['key' => $k, 'title' => $title, 'value' => $value, 'description' => $description, 'sort_order' => $sort, 'set_function' => $set, 'use_function' => $use];
        };
        $textarea = 'zen_cfg_textarea(';
        return [
            $key('BOT_TRIAGE_STATUS', 'Enable Bot Triage?', 'true',
                '<strong>true</strong> runs the checks below on the storefront. <strong>false</strong> switches everything off without uninstalling.', 10, $this->btSelect(['true', 'false'])),
            $key('BOT_TRIAGE_MODE', 'Mode', 'watch',
                '<strong>watch</strong> (the install default) records what Bot Triage <em>would</em> refuse, in Tools &gt; Bot Triage, and refuses nothing. <strong>enforce</strong> refuses (or sends to the human check) for real. Watch for a few days, look at the Would-Refuse list, then switch to enforce.', 20, $this->btSelect(['watch', 'enforce'])),
            $key('BOT_TRIAGE_PROXY_MODE', 'Proxy in Front of This Store', 'none',
                'Is the store behind a proxy that passes the visitor\'s address in a header? <strong>none</strong>: forwarded headers are never believed (and are removed, so nothing else can be fooled by them). <strong>cloudflare</strong>: believed only from Cloudflare\'s published addresses. <strong>custom</strong>: believed only from the addresses below.', 30, $this->btSelect(['none', 'cloudflare', 'custom'])),
            $key('BOT_TRIAGE_PROXY_CUSTOM', 'Custom Proxy Addresses', '',
                'Only used when Proxy in Front of This Store is <strong>custom</strong>. Addresses or CIDR ranges of your proxies or load balancers, separated by commas or new lines.', 40, $textarea),
            $key('BOT_TRIAGE_BURST_LIMIT', 'Burst Limit (Requests in 10 Seconds)', '20',
                'Page requests one address may make in any 10 seconds. The default comes from a real store\'s busiest buyer (11) with room to spare. ajax.php calls don\'t count here.', 50),
            $key('BOT_TRIAGE_MINUTE_LIMIT', 'Minute Limit (Requests per Minute)', '60',
                'Page requests one address may make in any minute. The busiest real buyer measured made 20.', 60),
            $key('BOT_TRIAGE_AJAX_LIMIT', 'Ajax Limit (ajax.php Calls in 10 Seconds)', '60',
                'ajax.php calls (instant search, One Page Checkout) have their own, higher limits and never count toward the page limits. The busiest shopper measured made 36 requests in 10 seconds, pages and ajax.php together.', 70),
            $key('BOT_TRIAGE_AJAX_MINUTE_LIMIT', 'Ajax Minute Limit (ajax.php Calls per Minute)', '120',
                'ajax.php calls one address may make in any minute, so a bot that keeps a steady pace under the 10-second limit is still caught. The busiest shopper measured made 67 requests in a minute, pages and ajax.php together.', 75),
            $key('BOT_TRIAGE_BAN_MINUTES', 'Ban Length (Minutes)', '30',
                'How long an address that crosses a limit is refused (or sent to the human check).', 80),
            $key('BOT_TRIAGE_ON_LIMIT', 'When a Limit Is Crossed', 'challenge',
                '<strong>challenge</strong>: show Cloudflare Turnstile\'s human check, so people sharing one address (phones, offices, privacy relays) carry on. Needs the free Cloudflare Turnstile plugin with its keys set; without it, Bot Triage refuses instead. <strong>refuse</strong>: always refuse with "Too Many Requests".', 90, $this->btSelect(['challenge', 'refuse'])),
            $key('BOT_TRIAGE_PASS_MINUTES', 'Human Check Lasts (Minutes)', '30',
                'After passing the human check, a visitor isn\'t counted or checked again for this long.', 100),
            $key('BOT_TRIAGE_WHITELIST', 'Whitelist', '',
                'Addresses or CIDR ranges that are never counted, checked or refused: your own office, your payment processor\'s callbacks, an uptime monitor. Separated by commas or new lines.', 110, $textarea),
            $key('BOT_TRIAGE_BLOCKLIST', 'Block List', '',
                'Addresses or CIDR ranges that are always refused (in enforce mode). Tools &gt; Bot Triage also prints them as .htaccess lines, which is cheaper still.', 120, $textarea),
            $key('BOT_TRIAGE_BLOCKED_COUNTRIES', 'Blocked Countries', '',
                'Empty at install: Bot Triage never blocks a country you haven\'t listed. Two-letter country codes, separated by commas. <strong>Save them on Tools &gt; Bot Triage &gt; Lists</strong>, which downloads each country\'s addresses; a country added only here isn\'t blocked until you do. The whitelist always wins.', 122, $textarea),
            $key('BOT_TRIAGE_BLOCKED_COUNTRIES_SCOPE', 'Blocked Countries Apply To', 'signups',
                '<strong>signups</strong>: only new accounts from the listed countries are refused; visitors can still browse and check out as guests. <strong>storewide</strong>: the listed countries are refused on every storefront page. Search engines are never refused.', 124, $this->btSelect(['signups', 'storewide'])),
            $key('BOT_TRIAGE_BLOCKED_NETWORKS', 'Blocked Networks (AS Numbers)', '',
                'Empty at install. Networks by their public AS number (for example AS64500), separated by commas. <strong>Save them on Tools &gt; Bot Triage &gt; Lists</strong>, which downloads each network\'s addresses and shows its name; a network added only here isn\'t blocked until you do. The whitelist always wins. To find a network\'s AS number, click one of its addresses on the Signups, Activity or Suspect Accounts tab.', 126, $textarea),
            $key('BOT_TRIAGE_BLOCKED_NETWORKS_SCOPE', 'Blocked Networks Apply To', 'signups',
                '<strong>signups</strong>: only new accounts from the listed networks are refused. <strong>storewide</strong>: the listed networks are refused on every storefront page. Search engines are never refused.', 128, $this->btSelect(['signups', 'storewide'])),
            $key('BOT_TRIAGE_BUYNOW_GUARD', 'Buy Now Referer Guard (Zen Cart Before 2.2.1)', 'true',
                'On Zen Cart 1.5.8 through 2.2.0, refuse buy_now links that don\'t come from your own pages, as Zen Cart itself does from 2.2.1 on. Does nothing on 2.2.1 and later.', 130, $this->btSelect(['true', 'false'])),
            $key('BOT_TRIAGE_GUEST_CART_LINES', 'Guest Cart Line Limit', '0',
                'A guest whose cart already holds this many different products is asked to log in before adding another. 0 = off. Changing the quantity of something already in the cart is always allowed.', 140),
            $key('BOT_TRIAGE_SIGNUP_NETWORK', 'Signups From Hosting Networks', 'refuse',
                '<strong>refuse</strong>: new accounts from hosting, datacenter and VPN networks are refused (in enforce mode). Browsing and guest checkout from those networks are never affected. <strong>off</strong>: not checked.', 150, $this->btSelect(['refuse', 'off'])),
            $key('BOT_TRIAGE_SIGNUP_MAX_PER_IP', 'Signups per Address per Day', '3',
                'New accounts one address may open in 24 hours. 0 = no limit.', 160),
            $key('BOT_TRIAGE_SIGNUP_MAX_PER_NETWORK', 'Signups per Network per Day', '10',
                'New accounts one network (IPv4 /24, IPv6 /48) may open in 24 hours. 0 = no limit.', 170),
            $key('BOT_TRIAGE_SIGNUP_MIN_SECONDS', 'Signup Form Seconds', '3',
                'A new account is refused (in enforce mode) unless the visitor was shown the form, on the Create Account or Login page, at least this many seconds before sending it. Scripts that send the form without loading it are caught. 0 = off.', 175),
            $key('BOT_TRIAGE_SIGNUP_QUIET', 'Refuse Signups Quietly', 'false',
                '<strong>false</strong>: a refused signup is told why and what to do (turn off a VPN, reload the page, try tomorrow). <strong>true</strong>: it sees Zen Cart\'s own "your account request has been submitted for review" instead, which tells a bot nothing, but a real customer who is caught won\'t know to contact you. Either way no account is created.', 177, $this->btSelect(['true', 'false'])),
            $key('BOT_TRIAGE_MESSAGE_MAX_PER_IP', 'Messages per Address per Day', '5',
                'Contact Us and Ask a Question messages, counted together, that one address may send in 24 hours. Over the limit (in enforce mode), the message isn\'t sent and the visitor is told so. 0 = no limit.', 178),
            $key('BOT_TRIAGE_MESSAGE_MAX_PER_NETWORK', 'Messages per Network per Day', '20',
                'The same messages from one network (IPv4 /24, IPv6 /48) in 24 hours, for spam spread over neighboring addresses. 0 = no limit.', 179),
            $key('BOT_TRIAGE_ABUSEIPDB_LOOKUP', 'Use AbuseIPDB for the Network Check', 'true',
                'When the AbuseIPDB plugin is installed with an API key, also ask AbuseIPDB whether a signup comes from a datacenter (one lookup per signup attempt, cached 7 days). Bot Triage\'s own shipped list is always used.', 180, $this->btSelect(['true', 'false'])),
            $key('BOT_TRIAGE_ABUSEIPDB_REPORT', 'Report Abusers to AbuseIPDB', 'false',
                'Off by default. <strong>true</strong> reports confirmed abusers to AbuseIPDB with your AbuseIPDB key: in enforce mode only, only addresses taken from a trusted source, at most once a day per address.', 190, $this->btSelect(['true', 'false'])),
            $key('BOT_TRIAGE_ABUSEIPDB_REPORT_CAP', 'AbuseIPDB Reports per Day', '100',
                'The most reports Bot Triage sends in 24 hours, so your AbuseIPDB quota is never used up by reports.', 200),
            $key('BOT_TRIAGE_KEEP_DAYS', 'Keep Logs (Days)', '30',
                'Refusal and would-refuse records older than this are removed automatically.', 210),
            $key('BOT_TRIAGE_SIGNUP_KEEP_DAYS', 'Keep Signup Records (Days)', '90',
                'Signup attempt records (address, network, email) older than this are removed automatically.', 220),
            $key('BOT_TRIAGE_SECRET', 'Human Check Key', bin2hex(random_bytes(24)),
                'Signs the human-check pass cookie. Generated at install. Changing it ends every current pass.', 900, '', 'zen_cfg_password_display'),
        ];
    }

    // ---------------------------------------------------------------- admin pages

    protected function btRegisterAdminPages($groupId)
    {
        zen_deregister_admin_pages(self::ADMIN_PAGE_KEYS);
        zen_register_admin_page('configBotTriage', 'BOX_CONFIGURATION_BOT_TRIAGE', 'FILENAME_CONFIGURATION', 'gID=' . $groupId, 'configuration', 'Y', $groupId);
        zen_register_admin_page('toolsBotTriage', 'BOX_TOOLS_BOT_TRIAGE', 'FILENAME_BOT_TRIAGE', '', 'tools', 'Y', 50);
    }

    protected function btRefreshPluginDescription()
    {
        if (!defined('TABLE_PLUGIN_CONTROL')) {
            return true;
        }
        $manifest = require dirname(__DIR__) . '/manifest.php';
        if (!is_array($manifest) || !isset($manifest['pluginDescription'])) {
            return true;
        }
        return $this->executeInstallerSql(
            "UPDATE " . TABLE_PLUGIN_CONTROL . " SET description = '" . $this->dbConn->prepare_input($manifest['pluginDescription']) . "'
              WHERE unique_key = '" . $this->dbConn->prepare_input(self::PLUGIN_KEY) . "' LIMIT 1"
        );
    }

    protected function btLog($message, $severity = 'info')
    {
        if (function_exists('zen_record_admin_activity')) {
            zen_record_admin_activity($message, $severity);
        }
    }
}
