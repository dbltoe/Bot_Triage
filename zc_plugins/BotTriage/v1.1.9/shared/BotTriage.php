<?php
/**
 * Bot Triage -- the shared core: settings, the real visitor address, the lists, storage, and the
 * two outside services (AbuseIPDB, Cloudflare Turnstile). Used by the storefront gate, the signup
 * observer, the admin page and the installer.
 *
 * Every entry point loads this file with require_once behind class_exists(), so a Plugin Manager
 * Upgrade, which has the previous version's copy loaded already, never redeclares the class.
 *
 * Written for Zen Cart 1.5.8 through 3.0.0 and PHP 7.4 through 8.5: no enums, readonly, match,
 * named arguments, union types or str_contains().
 *
 * @package  BotTriage
 * @license  https://www.gnu.org/licenses/old-licenses/gpl-2.0.html GNU General Public License v2.0
 */

if (!defined('IS_ADMIN_FLAG')) {
    die('Illegal Access');
}

if (!class_exists('BotTriage', false)) {

    class BotTriage
    {
        const VERSION = '1.1.9';

        /** Set when this request carried a valid Turnstile pass; read by the AbuseIPDB companion. */
        public static $verifiedThisRequest = false;

        /** Row id of this request's signup attempt, filled in when the account is created. */
        public static $signupRowId = 0;

        /** Set when one of Bot Triage's storefront queries failed this request; see q(). */
        public static $storageFailed = false;

        /** The file in the logs folder where the storefront notes its last failed query. */
        const STORAGE_NOTE = 'bot_triage_storage_error.log';

        /** Session key: when this visitor was last shown the create-account form (a GET). */
        const FORM_SHOWN_KEY = 'bot_triage_form_shown';

        /** @var array<string,array> */
        private static $dataCache = [];

        // ------------------------------------------------------------------ tables and settings

        public static function defineTables(): void
        {
            $tables = [
                'TABLE_BOT_TRIAGE_COUNTERS' => 'bot_triage_counters',
                'TABLE_BOT_TRIAGE_BANS' => 'bot_triage_bans',
                'TABLE_BOT_TRIAGE_EVENTS' => 'bot_triage_events',
                'TABLE_BOT_TRIAGE_DEFERRALS' => 'bot_triage_deferrals',
                'TABLE_BOT_TRIAGE_SIGNUPS' => 'bot_triage_signups',
                'TABLE_BOT_TRIAGE_MESSAGES' => 'bot_triage_messages',
                'TABLE_BOT_TRIAGE_IPINFO' => 'bot_triage_ipinfo',
                'TABLE_BOT_TRIAGE_BLOCK_SOURCES' => 'bot_triage_block_sources',
                'TABLE_BOT_TRIAGE_BLOCK_RANGES' => 'bot_triage_block_ranges',
            ];
            foreach ($tables as $constant => $name) {
                if (!defined($constant)) {
                    define($constant, DB_PREFIX . $name);
                }
            }
        }

        /** @return mixed */
        public static function cfg(string $key, $default = '')
        {
            return defined($key) ? constant($key) : $default;
        }

        public static function on(string $key, bool $default = false): bool
        {
            $value = strtolower(trim((string)self::cfg($key, $default ? 'true' : 'false')));
            return in_array($value, ['true', '1', 'yes', 'on'], true);
        }

        public static function num(string $key, int $default, int $min = 0): int
        {
            $value = (int)self::cfg($key, $default);
            return $value < $min ? $default : $value;
        }

        public static function enabled(): bool
        {
            return self::on('BOT_TRIAGE_STATUS');
        }

        /** Watch mode (the install default) logs what would be refused and refuses nothing. */
        public static function enforcing(): bool
        {
            return (string)self::cfg('BOT_TRIAGE_MODE', 'watch') === 'enforce';
        }

        /**
         * A list setting: addresses or CIDR ranges separated by commas, spaces or new lines.
         * Anything that isn't a valid address or range is dropped.
         *
         * @return list<string>
         */
        public static function listSetting(string $key): array
        {
            $out = [];
            foreach (preg_split('/[\s,;]+/', (string)self::cfg($key, '')) ?: [] as $entry) {
                if ($entry !== '' && self::validEntry($entry)) {
                    $out[] = $entry;
                }
            }
            return $out;
        }

        public static function validEntry(string $entry): bool
        {
            if (strpos($entry, '/') === false) {
                return filter_var($entry, FILTER_VALIDATE_IP) !== false;
            }
            $parts = explode('/', $entry, 2);
            $bin = @inet_pton($parts[0]);
            if ($bin === false || !ctype_digit($parts[1])) {
                return false;
            }
            return (int)$parts[1] >= 0 && (int)$parts[1] <= strlen($bin) * 8;
        }

        // ------------------------------------------------------------------ addresses

        /** @param list<string> $list addresses and CIDR ranges */
        public static function ipInList(string $ip, array $list): bool
        {
            $ipBin = @inet_pton($ip);
            if ($ipBin === false) {
                return false;
            }
            foreach ($list as $entry) {
                $entry = trim((string)$entry);
                if ($entry === '') {
                    continue;
                }
                if (strpos($entry, '/') === false) {
                    if (@inet_pton($entry) === $ipBin) {
                        return true;
                    }
                    continue;
                }
                $parts = explode('/', $entry, 2);
                $netBin = @inet_pton($parts[0]);
                $bits = (int)$parts[1];
                if ($netBin === false || strlen($netBin) !== strlen($ipBin) || $bits < 0 || $bits > strlen($ipBin) * 8) {
                    continue;
                }
                if (self::sameNetwork($ipBin, $netBin, $bits)) {
                    return true;
                }
            }
            return false;
        }

        /** A Cloudflare edge or one of the trusted proxies: exempting one would let everyone behind it through. */
        public static function isProxy(string $ip): bool
        {
            $cf = self::data('cloudflare');
            return self::ipInList($ip, array_merge($cf['v4'] ?? [], $cf['v6'] ?? [], self::trustedProxies()));
        }

        /**
         * On Zen Cart's own Down For Maintenance (exclude this IP-Address) list. Whole addresses are
         * matched here; the text the setting holds at install isn't an address, so it's dropped.
         */
        public static function onMaintenanceList(string $ip): bool
        {
            return self::ipInList($ip, self::listSetting('EXCLUDE_ADMIN_IP_FOR_MAINTENANCE')) && !self::isProxy($ip);
        }

        /** Never counted, checked or refused: on the whitelist, or on Zen Cart's maintenance list. */
        public static function exempt(string $ip): bool
        {
            return self::ipInList($ip, self::listSetting('BOT_TRIAGE_WHITELIST')) || self::onMaintenanceList($ip);
        }

        private static function sameNetwork(string $a, string $b, int $bits): bool
        {
            $bytes = intdiv($bits, 8);
            if (substr($a, 0, $bytes) !== substr($b, 0, $bytes)) {
                return false;
            }
            $rem = $bits % 8;
            if ($rem === 0) {
                return true;
            }
            $mask = (0xFF << (8 - $rem)) & 0xFF;
            return (ord($a[$bytes]) & $mask) === (ord($b[$bytes]) & $mask);
        }

        /** The proxies whose forwarded headers are believed, from the "Proxy in Front" setting. */
        public static function trustedProxies(): array
        {
            $mode = (string)self::cfg('BOT_TRIAGE_PROXY_MODE', 'none');
            if ($mode === 'cloudflare') {
                $cf = self::data('cloudflare');
                return array_merge($cf['v4'] ?? [], $cf['v6'] ?? []);
            }
            if ($mode === 'custom') {
                return self::listSetting('BOT_TRIAGE_PROXY_CUSTOM');
            }
            return [];
        }

        /**
         * The real-visitor step (storefront breakpoint 64, admin breakpoint 55): runs before core's
         * init_sessions copies zen_get_ip_address() into REMOTE_ADDR.
         *
         * - From a trusted proxy: the client is CF-Connecting-IP (Cloudflare mode) or X-Forwarded-For
         *   walked from the right past trusted hops. REMOTE_ADDR and X-Forwarded-For are both set to
         *   that one address (deleting X-Forwarded-For would break 2.2.3-and-later stores that set
         *   TRUSTED_PROXIES; spike S2), and the other forwarded headers are removed.
         * - From anyone else: every forwarded header is removed, so core on 1.5.8 to 2.2.2 can't be
         *   fooled by one.
         * The answer is also kept in $_SERVER['BOT_TRIAGE_CLIENT_IP'] for Bot Triage's own later checks.
         */
        public static function resolveClientIp(): void
        {
            if (isset($_SERVER['BOT_TRIAGE_CLIENT_IP'])) {
                return;
            }
            $forwardedKeys = [
                'HTTP_X_FORWARDED_FOR', 'HTTP_CLIENT_IP', 'HTTP_X_FORWARDED', 'HTTP_X_CLUSTER_CLIENT_IP',
                'HTTP_FORWARDED_FOR', 'HTTP_FORWARDED', 'HTTP_CF_CONNECTING_IP', 'HTTP_TRUE_CLIENT_IP', 'HTTP_X_REAL_IP',
            ];
            $peer = trim((string)($_SERVER['REMOTE_ADDR'] ?? ''));
            $client = $peer;
            $trusted = self::trustedProxies();
            if ($peer !== '' && $trusted !== [] && self::ipInList($peer, $trusted)) {
                $candidate = '';
                if ((string)self::cfg('BOT_TRIAGE_PROXY_MODE', 'none') === 'cloudflare') {
                    $cf = trim((string)($_SERVER['HTTP_CF_CONNECTING_IP'] ?? ''));
                    if (filter_var($cf, FILTER_VALIDATE_IP) !== false) {
                        $candidate = $cf;
                    }
                }
                if ($candidate === '' && !empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
                    foreach (array_reverse(array_map('trim', explode(',', (string)$_SERVER['HTTP_X_FORWARDED_FOR']))) as $hop) {
                        if (filter_var($hop, FILTER_VALIDATE_IP) === false) {
                            break;
                        }
                        if (!self::ipInList($hop, $trusted)) {
                            $candidate = $hop;
                            break;
                        }
                    }
                }
                if ($candidate !== '') {
                    $client = $candidate;
                }
            }
            foreach ($forwardedKeys as $key) {
                unset($_SERVER[$key]);
            }
            if ($client !== $peer) {
                $_SERVER['BOT_TRIAGE_PEER_IP'] = $peer;
                $_SERVER['REMOTE_ADDR'] = $client;
                $_SERVER['HTTP_X_FORWARDED_FOR'] = $client;
            }
            $_SERVER['BOT_TRIAGE_CLIENT_IP'] = $client;
        }

        public static function clientIp(): string
        {
            return (string)($_SERVER['BOT_TRIAGE_CLIENT_IP'] ?? ($_SERVER['REMOTE_ADDR'] ?? ''));
        }

        /** The counting key: one IPv4 address, or one IPv6 /64. */
        public static function key(string $ip): string
        {
            $bin = @inet_pton($ip);
            if ($bin === false || strlen($bin) === 4) {
                return $ip;
            }
            return (string)inet_ntop(substr($bin, 0, 8) . str_repeat("\0", 8)) . '/64';
        }

        /** The network the daily signup and message limits count: IPv4 /24 or IPv6 /48. */
        public static function network(string $ip): string
        {
            $bin = @inet_pton($ip);
            if ($bin === false) {
                return $ip;
            }
            if (strlen($bin) === 4) {
                return (string)inet_ntop(substr($bin, 0, 3) . "\0") . '/24';
            }
            return (string)inet_ntop(substr($bin, 0, 6) . str_repeat("\0", 10)) . '/48';
        }

        // ------------------------------------------------------------------ shipped lists

        /** @return array<string,mixed> */
        public static function data(string $name): array
        {
            if (!isset(self::$dataCache[$name])) {
                $file = __DIR__ . '/data/' . preg_replace('/[^a-z0-9_]/', '', $name) . '.php';
                $value = [];
                if (is_file($file)) {
                    $value = include $file;
                }
                self::$dataCache[$name] = is_array($value) ? $value : [];
            }
            return self::$dataCache[$name];
        }

        /** The search engine whose published list holds this address, or '' if none. */
        public static function crawler(string $ip): string
        {
            foreach (self::data('crawlers') as $engine => $ranges) {
                if (is_array($ranges) && self::ipInList($ip, $ranges)) {
                    return (string)$engine;
                }
            }
            return '';
        }

        /**
         * Hosting / datacenter / VPN network? Bot Triage's own list (built at release from its ASN
         * list; spike S10): IPv4 as sorted [start, end] integer ranges, IPv6 as CIDR strings.
         */
        public static function inDatacenterList(string $ip): bool
        {
            $list = self::data('datacenters');
            $bin = @inet_pton($ip);
            if ($bin === false) {
                return false;
            }
            if (strlen($bin) === 16) {
                return self::ipInList($ip, $list['v6'] ?? []);
            }
            $n = (int)sprintf('%u', ip2long($ip));
            $ranges = $list['v4'] ?? [];
            $lo = 0;
            $hi = count($ranges) - 1;
            while ($lo <= $hi) {
                $mid = intdiv($lo + $hi, 2);
                if ($n < $ranges[$mid][0]) {
                    $hi = $mid - 1;
                } elseif ($n > $ranges[$mid][1]) {
                    $lo = $mid + 1;
                } else {
                    return true;
                }
            }
            return false;
        }

        /**
         * True for an iCloud Private Relay exit address (Apple's published list, shipped as merged
         * ranges: IPv4 as integers, IPv6 as 32-character hex strings that compare as strings).
         * Many real Safari customers share these addresses, so the hosting-network check skips them.
         */
        public static function isPrivacyRelay(string $ip): bool
        {
            $bin = @inet_pton($ip);
            if ($bin === false) {
                return false;
            }
            $list = self::data('relays');
            if (strlen($bin) === 16) {
                $key = bin2hex($bin);
                $ranges = $list['v6'] ?? [];
            } else {
                $key = (int)sprintf('%u', ip2long($ip));
                $ranges = $list['v4'] ?? [];
            }
            // strcmp for the hex strings: PHP compares two all-digit strings as numbers.
            $isV4 = is_int($key);
            $lo = 0;
            $hi = count($ranges) - 1;
            while ($lo <= $hi) {
                $mid = intdiv($lo + $hi, 2);
                $belowStart = $isV4 ? $key < $ranges[$mid][0] : strcmp($key, (string)$ranges[$mid][0]) < 0;
                $aboveEnd = $isV4 ? $key > $ranges[$mid][1] : strcmp($key, (string)$ranges[$mid][1]) > 0;
                if ($belowStart) {
                    $hi = $mid - 1;
                } elseif ($aboveEnd) {
                    $lo = $mid + 1;
                } else {
                    return true;
                }
            }
            return false;
        }

        // ------------------------------------------------------------------ blocked countries and networks

        /**
         * Where a listed country's or network's address ranges come from: ipverse (CC0, updated
         * daily). Countries from geo-ip-blocks (built from network registration data), networks
         * (AS numbers) from as-ip-blocks. %1$s is the code, %2$d the address family (4 or 6).
         */
        const COUNTRY_URL = 'https://raw.githubusercontent.com/ipverse/geo-ip-blocks/master/country/%1$s/%1$s-ipv%2$d.txt';
        const NETWORK_URL = 'https://raw.githubusercontent.com/ipverse/as-ip-blocks/master/as/%1$s/ipv%2$d-aggregated.txt';

        /** The most countries or networks one list may hold. */
        const MAX_BLOCK_CODES = 50;

        /**
         * A typed list of country codes (two letters) or networks ("AS9009" or "9009"), cleaned.
         * Countries come back upper case, networks as the bare number.
         *
         * @return array{0:list<string>,1:list<string>} [valid, skipped]
         */
        public static function parseCodes(string $text, string $kind): array
        {
            $valid = [];
            $skipped = [];
            foreach (preg_split('/[\s,;]+/', strtoupper($text)) ?: [] as $entry) {
                if ($entry === '') {
                    continue;
                }
                if ($kind === 'country' && preg_match('/^[A-Z]{2}$/', $entry)) {
                    $valid[$entry] = $entry;
                } elseif ($kind === 'network' && preg_match('/^(?:AS)?([1-9][0-9]{0,9})$/', $entry, $m) && (float)$m[1] <= 4294967295) {
                    $valid[$m[1]] = $m[1];
                } else {
                    $skipped[] = $entry;
                }
            }
            return [array_slice(array_values($valid), 0, self::MAX_BLOCK_CODES), $skipped];
        }

        /** The countries (kind "country") or networks (kind "network") the store owner listed. */
        public static function blockCodes(string $kind, ?string $setting = null): array
        {
            $key = $kind === 'country' ? 'BOT_TRIAGE_BLOCKED_COUNTRIES' : 'BOT_TRIAGE_BLOCKED_NETWORKS';
            return self::parseCodes($setting ?? (string)self::cfg($key, ''), $kind)[0];
        }

        /** "signups" (the default) or "storewide". */
        public static function blockScope(string $kind): string
        {
            $key = $kind === 'country' ? 'BOT_TRIAGE_BLOCKED_COUNTRIES_SCOPE' : 'BOT_TRIAGE_BLOCKED_NETWORKS_SCOPE';
            return (string)self::cfg($key, 'signups') === 'storewide' ? 'storewide' : 'signups';
        }

        public static function blockLabel(string $kind, string $code): string
        {
            return $kind === 'country' ? 'country ' . $code : 'AS' . $code;
        }

        /**
         * Is this request the server calling its own store (a web cron job, a feed builder)? Its own
         * address is never refused by the country and network lists, or a storewide block on the
         * server's own country would stop the store's crons (live run 3). Checked only once an
         * address is found in a list, so the host-name lookup is rare. The server is still counted
         * toward the rate limits: on shared hosting its address is shared with other sites.
         */
        public static function isServerItself(string $ip): bool
        {
            $bin = @inet_pton($ip);
            if ($bin === false) {
                return false;
            }
            $own = ['127.0.0.1', '::1'];
            foreach (['SERVER_ADDR', 'LOCAL_ADDR'] as $k) {
                if (!empty($_SERVER[$k])) {
                    $own[] = (string)$_SERVER[$k];
                }
            }
            // A server calling itself may leave from its main address rather than the site's.
            $host = function_exists('gethostname') ? (string)@gethostname() : '';
            if ($host !== '') {
                $list = @gethostbynamel($host);
                if (is_array($list)) {
                    $own = array_merge($own, $list);
                }
            }
            foreach ($own as $address) {
                if (@inet_pton(trim($address)) === $bin) {
                    return true;
                }
            }
            return false;
        }

        /** An address as 16 bytes: IPv6 as is, IPv4 in the IPv4-mapped block, so one comparison serves both. */
        public static function ip16(string $ip): string
        {
            $bin = @inet_pton(trim($ip));
            if ($bin === false) {
                return '';
            }
            return strlen($bin) === 4 ? str_repeat("\0", 10) . "\xff\xff" . $bin : $bin;
        }

        /**
         * First and last address of a CIDR range (or one address), as 16-byte strings.
         *
         * @return array{0:string,1:string}|array{}
         */
        public static function range16(string $cidr): array
        {
            $parts = explode('/', trim($cidr), 2);
            $bin = @inet_pton($parts[0]);
            if ($bin === false) {
                return [];
            }
            $bits = $parts[1] ?? (string)(strlen($bin) * 8);
            if (!ctype_digit($bits) || (int)$bits > strlen($bin) * 8) {
                return [];
            }
            $bits = (int)$bits;
            if (strlen($bin) === 4) {
                $bin = str_repeat("\0", 10) . "\xff\xff" . $bin;
                $bits += 96;
            }
            $from = '';
            $to = '';
            for ($i = 0; $i < 16; $i++) {
                $keep = max(0, min(8, $bits - 8 * $i));
                $mask = $keep === 0 ? 0 : (0xFF << (8 - $keep)) & 0xFF;
                $byte = ord($bin[$i]) & $mask;
                $from .= chr($byte);
                $to .= chr($byte | (~$mask & 0xFF));
            }
            return [$from, $to];
        }

        /**
         * The listed country or network this address is in, or '' if none. One indexed read on the
         * merged ranges; a code removed from the setting no longer counts, even before the ranges
         * are rebuilt.
         */
        public static function blockedBy(string $ip, string $kind): string
        {
            $codes = self::blockCodes($kind);
            $x = self::ip16($ip);
            if ($codes === [] || $x === '') {
                return '';
            }
            $row = self::q(
                "SELECT code, ip_to FROM " . TABLE_BOT_TRIAGE_BLOCK_RANGES . "
                  WHERE kind = '" . ($kind === 'country' ? 'country' : 'network') . "' AND ip_from <= X'" . bin2hex($x) . "'
                  ORDER BY ip_from DESC LIMIT 1"
            );
            if ($row->EOF || strcmp((string)$row->fields['ip_to'], $x) < 0) {
                return '';
            }
            $code = (string)$row->fields['code'];
            return in_array($code, $codes, true) ? $code : '';
        }

        /**
         * Downloads one country's or network's ranges and keeps them. Returns '' when stored, or why not.
         * Admin only: it runs when the owner saves or refreshes the lists, never for a visitor.
         */
        public static function fetchBlockSource(string $kind, string $code): string
        {
            $isCountry = $kind === 'country';
            if (!preg_match($isCountry ? '/^[A-Z]{2}$/' : '/^[1-9][0-9]{0,9}$/', $code)) {
                return 'not a valid code';
            }
            $prefixes = [];
            $comments = [];
            $found = false;
            foreach ([4, 6] as $family) {
                [$status, $body] = self::http(sprintf($isCountry ? self::COUNTRY_URL : self::NETWORK_URL, $isCountry ? strtolower($code) : $code, $family), [], [], false, 30);
                if ($status === 404) {
                    continue;
                }
                if ($status !== 200) {
                    return $status === 0 ? 'the download failed (no connection)' : 'the download failed (HTTP ' . $status . ')';
                }
                $found = true;
                foreach (preg_split('/\R/', $body) ?: [] as $line) {
                    $line = trim($line);
                    if ($line === '') {
                        continue;
                    }
                    if ($line[0] === '#') {
                        $comments[] = trim(substr($line, 1));
                    } elseif (self::range16($line) !== []) {
                        $prefixes[] = $line;
                    }
                }
            }
            if (!$found) {
                return $isCountry ? 'no such country in the source list' : 'no such network in the source list';
            }
            // "# Country: Philippines (PH)" / "# AS9009 (M247)" then "# M247 Europe SRL".
            $name = '';
            if ($isCountry) {
                foreach ($comments as $c) {
                    if (preg_match('/^Country:\s*(.+?)\s*\([A-Z]{2}\)$/', $c, $m)) {
                        $name = $m[1];
                        break;
                    }
                }
            } else {
                $name = (string)($comments[1] ?? ($comments[0] ?? ''));
                if (preg_match('/^AS\d+\s*\(([^)]*)\)$/', $name, $m)) {
                    $name = $m[1];
                }
            }
            $prefixes = array_values(array_unique($prefixes));
            self::q(
                "REPLACE INTO " . TABLE_BOT_TRIAGE_BLOCK_SOURCES . " (kind, code, name, ranges, prefixes, fetched_at)
                 VALUES ('" . ($isCountry ? 'country' : 'network') . "', '" . self::esc($code) . "', '" . self::esc(self::truncate($name, 128)) . "',
                         " . count($prefixes) . ", '" . self::esc(implode("\n", $prefixes)) . "', NOW())"
            );
            return '';
        }

        /**
         * Brings one kind's stored ranges in line with its setting: drops what's no longer listed,
         * downloads what's missing (or everything, on Refresh), then rebuilds the merged lookup.
         *
         * $setting is the list as just saved (this request's constants still hold the old one).
         *
         * @return array<string,string> code => why it couldn't be downloaded
         */
        public static function syncBlocks(string $kind, bool $refreshAll = false, ?string $setting = null): array
        {
            $kind = $kind === 'country' ? 'country' : 'network';
            $codes = self::blockCodes($kind, $setting);
            $quoted = array_map(static function ($c) {
                return "'" . self::esc($c) . "'";
            }, $codes);
            self::q("DELETE FROM " . TABLE_BOT_TRIAGE_BLOCK_SOURCES . " WHERE kind = '$kind'" . ($quoted !== [] ? " AND code NOT IN (" . implode(',', $quoted) . ")" : ''));
            $have = [];
            foreach (self::q("SELECT code FROM " . TABLE_BOT_TRIAGE_BLOCK_SOURCES . " WHERE kind = '$kind'") as $row) {
                $have[(string)$row['code']] = true;
            }
            $failed = [];
            foreach ($codes as $code) {
                if ($refreshAll || !isset($have[$code])) {
                    $why = self::fetchBlockSource($kind, $code);
                    if ($why !== '') {
                        $failed[$code] = $why;
                    }
                }
            }
            self::rebuildBlockRanges($kind, $setting);
            return $failed;
        }

        /**
         * The lookup table: every stored range of one kind, sorted and with overlaps merged, so the
         * gate needs only "the last range starting at or below this address". Returns the row count.
         */
        public static function rebuildBlockRanges(string $kind, ?string $setting = null): int
        {
            $kind = $kind === 'country' ? 'country' : 'network';
            self::q("DELETE FROM " . TABLE_BOT_TRIAGE_BLOCK_RANGES . " WHERE kind = '$kind'");
            $codes = self::blockCodes($kind, $setting);
            if ($codes === []) {
                return 0;
            }
            $quoted = array_map(static function ($c) {
                return "'" . self::esc($c) . "'";
            }, $codes);
            // Packed as from(16) . NOT to(16) . code: a plain string sort orders them by start address
            // and, for the same start, the widest first (so a merged range keeps the outer code), and
            // a few hundred thousand of them stay small in memory.
            $flip = str_repeat("\xff", 16);
            $packed = [];
            foreach (self::q("SELECT code, prefixes FROM " . TABLE_BOT_TRIAGE_BLOCK_SOURCES . " WHERE kind = '$kind' AND code IN (" . implode(',', $quoted) . ")") as $row) {
                foreach (explode("\n", (string)$row['prefixes']) as $prefix) {
                    $r = self::range16($prefix);
                    if ($r !== []) {
                        $packed[] = $r[0] . ($r[1] ^ $flip) . (string)$row['code'];
                    }
                }
            }
            sort($packed, SORT_STRING);
            $merged = [];
            $last = -1;
            foreach ($packed as $p) {
                $from = substr($p, 0, 16);
                $to = substr($p, 16, 16) ^ $flip;
                if ($last >= 0 && strcmp($from, $merged[$last][1]) <= 0) {
                    if (strcmp($to, $merged[$last][1]) > 0) {
                        $merged[$last][1] = $to;
                    }
                    continue;
                }
                $merged[] = [$from, $to, substr($p, 32)];
                $last++;
            }
            unset($packed);
            foreach (array_chunk($merged, 500) as $chunk) {
                $values = [];
                foreach ($chunk as $m) {
                    $values[] = "('$kind', X'" . bin2hex($m[0]) . "', X'" . bin2hex($m[1]) . "', '" . self::esc($m[2]) . "')";
                }
                self::q("INSERT INTO " . TABLE_BOT_TRIAGE_BLOCK_RANGES . " (kind, ip_from, ip_to, code) VALUES " . implode(',', $values));
            }
            return count($merged);
        }

        // ------------------------------------------------------------------ storage

        /** @return queryFactory */
        public static function db()
        {
            return $GLOBALS['db'];
        }

        /**
         * Always fresh: the storefront's QueryCache would otherwise replay a stale SELECT.
         *
         * On the storefront a failed query never takes the store down. Core's queryFactory answers
         * any SQL error with "An Error occurred" and die(), so a damaged or outdated Bot Triage
         * table would stop every page (a counters table older than its am_count column did exactly
         * that). For Bot Triage's own queries that's switched off: a failed query returns an empty
         * result, the visitor goes on to the store, and the error is noted for the Status tab. In
         * the admin, errors behave as they always have.
         */
        public static function q(string $sql)
        {
            $db = self::db();
            if (IS_ADMIN_FLAG === true) {
                return $db->Execute($sql, null, false, 0, true);
            }
            $die = $db->dieOnErrors;
            $number = $db->error_number;
            $text = $db->error_text;
            $db->dieOnErrors = false;
            $db->error_number = 0;
            try {
                $result = $db->Execute($sql, null, false, 0, true);
            } finally {
                $db->dieOnErrors = $die;
            }
            if ((int)$db->error_number !== 0) {
                self::storageFailed((int)$db->error_number, (string)$db->error_text, $sql);
            }
            $db->error_number = $number;
            $db->error_text = $text;
            return $result;
        }

        /**
         * A storefront query failed: remember it for this request (the gate then lets the visitor
         * through), and note it in the logs folder at most once every 10 minutes, as one small file
         * that's overwritten, never appended. The Status tab shows it.
         */
        private static function storageFailed(int $number, string $text, string $sql): void
        {
            self::$storageFailed = true;
            $file = self::storageNoteFile();
            if ($file === '') {
                return;
            }
            $written = @filemtime($file);
            if ($written !== false && $written > time() - 600) {
                return;
            }
            $note = date('Y-m-d H:i:s') . ' MySQL error ' . $number . ': ' . $text . ' :: ' . self::truncate((string)preg_replace('/\s+/', ' ', $sql), 300);
            @file_put_contents($file, $note . "\n", LOCK_EX);
            trigger_error('Bot Triage: a storefront query failed, so visitors are let through until its tables are repaired (Tools, Bot Triage, Status). ' . $note, E_USER_WARNING);
        }

        /** The storefront's note of its last failed query, in the logs folder; '' when there's no logs folder. */
        public static function storageNoteFile(): string
        {
            $dir = defined('DIR_FS_LOGS') ? rtrim((string)DIR_FS_LOGS, '/\\') : '';
            return ($dir !== '' && is_dir($dir)) ? $dir . '/' . self::STORAGE_NOTE : '';
        }

        public static function esc(string $value): string
        {
            return self::db()->prepare_input($value);
        }

        /**
         * A request value as text. A value sent in any other form (a list, say) counts as
         * $default, so it never reaches a string cast.
         *
         * @param mixed $value
         */
        public static function reqString($value, string $default = ''): string
        {
            return is_string($value) ? $value : $default;
        }

        public static function truncate(string $value, int $max): string
        {
            return function_exists('mb_substr') ? mb_substr($value, 0, $max) : substr($value, 0, $max);
        }

        public static function logEvent(string $event, string $reason, string $ip, string $detail = ''): void
        {
            self::q(
                "INSERT INTO " . TABLE_BOT_TRIAGE_EVENTS . " (event, reason, ip, ip_key, detail, user_agent, page, created_at)
                 VALUES ('" . self::esc($event) . "', '" . self::esc(self::truncate($reason, 64)) . "',
                         '" . self::esc($ip) . "', '" . self::esc(self::key($ip)) . "',
                         '" . self::esc(self::truncate($detail, 255)) . "',
                         '" . self::esc(self::truncate((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 255)) . "',
                         '" . self::esc(self::truncate((string)($_SERVER['REQUEST_URI'] ?? ''), 255)) . "', NOW())"
            );
        }

        /**
         * logEvent(), but at most once an hour per address, event and reason: for refusals that repeat
         * on every page. The event is part of the match, so a signup refusal for the same reason, or a
         * would-refuse from before the switch to enforce, never hides this one.
         */
        public static function logEventHourly(string $event, string $reason, string $ip, string $detail = ''): void
        {
            $seen = self::q(
                "SELECT 1 FROM " . TABLE_BOT_TRIAGE_EVENTS . "
                  WHERE ip = '" . self::esc($ip) . "' AND event = '" . self::esc($event) . "' AND reason = '" . self::esc($reason) . "'
                    AND created_at > DATE_SUB(NOW(), INTERVAL 1 HOUR) LIMIT 1"
            );
            if ($seen->EOF) {
                self::logEvent($event, $reason, $ip, $detail);
            }
        }

        /**
         * The AbuseIPDB companion table. occurred_at is written with NOW() on Zen Cart's own
         * connection, because AbuseIPDB measures the row's age against NOW() on that connection
         * (spike S6: a row written in another time zone looked 5 hours old).
         */
        public static function recordDeferral(string $ip, string $decision, string $reason): void
        {
            self::q(
                "INSERT INTO " . TABLE_BOT_TRIAGE_DEFERRALS . " (ip, decision, reason, occurred_at, defer_count)
                 VALUES ('" . self::esc($ip) . "', '" . self::esc($decision) . "', '" . self::esc(self::truncate($reason, 100)) . "', NOW(), 1)
                 ON DUPLICATE KEY UPDATE decision = VALUES(decision), reason = VALUES(reason), occurred_at = NOW(), defer_count = defer_count + 1"
            );
        }

        // ------------------------------------------------------------------ wording

        /**
         * Visitor-facing text. The gate runs at breakpoint 65, before Zen Cart loads languages,
         * so the plugin's own array file is read directly.
         */
        public static function text(string $key): string
        {
            static $strings = null;
            if ($strings === null) {
                $file = dirname(__DIR__) . '/catalog/includes/languages/english/extra_definitions/lang.bot_triage.php';
                $loaded = [];
                if (is_file($file)) {
                    $loaded = include $file;
                }
                $strings = is_array($loaded) ? $loaded : [];
            }
            if (defined($key)) {
                return (string)constant($key);
            }
            return (string)($strings[$key] ?? $key);
        }

        /**
         * Defines, from the plugin's own English file, any wording a translation leaves out.
         * Zen Cart 1.5.8 and 2.0 load a plugin's admin wording only from the admin's own
         * language folder, with no English fallback. Wording already defined is left alone.
         */
        public static function defineMissing(string $file): void
        {
            $loaded = [];
            if (is_file($file)) {
                $loaded = include $file;
            }
            if (!is_array($loaded)) {
                return;
            }
            foreach ($loaded as $key => $value) {
                if (is_string($key) && !defined($key)) {
                    define($key, (string)$value);
                }
            }
        }

        // ------------------------------------------------------------------ outside services

        /**
         * A short HTTPS call with hard timeouts. Returns [status, body] or [0, ''] on failure.
         *
         * @param array<string,string> $fields
         * @param list<string> $headers
         * @return array{0:int,1:string}
         */
        public static function http(string $url, array $fields = [], array $headers = [], bool $post = false, int $timeout = 5): array
        {
            if (!function_exists('curl_init')) {
                return [0, ''];
            }
            if (!$post && $fields !== []) {
                $url .= (strpos($url, '?') === false ? '?' : '&') . http_build_query($fields);
            }
            $ch = curl_init($url);
            $options = [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT => 3,
                CURLOPT_TIMEOUT => max(1, $timeout),
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_HTTPHEADER => $headers,
                CURLOPT_USERAGENT => 'Bot Triage for Zen Cart/' . self::VERSION,
            ];
            if ($post) {
                $options[CURLOPT_POST] = true;
                $options[CURLOPT_POSTFIELDS] = http_build_query($fields);
            }
            curl_setopt_array($ch, $options);
            $body = curl_exec($ch);
            $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            if (PHP_VERSION_ID < 80000) {
                curl_close($ch);   // a no-op since PHP 8.0 and deprecated in 8.5
            }
            return [$status, is_string($body) ? $body : ''];
        }

        /** The store's AbuseIPDB key, when the AbuseIPDB plugin is installed and has one. */
        public static function abuseIpdbKey(): string
        {
            return trim((string)self::cfg('ABUSEIPDB_API_KEY', ''));
        }

        /**
         * AbuseIPDB's usage type for an address ("Data Center/Web Hosting/Transit", "Fixed Line ISP",
         * ...), cached for 7 days. Used only for signup attempts. '' when unknown.
         */
        public static function usageType(string $ip): string
        {
            if (!self::on('BOT_TRIAGE_ABUSEIPDB_LOOKUP', true) || self::abuseIpdbKey() === '') {
                return '';
            }
            $cached = self::q(
                "SELECT usage_type FROM " . TABLE_BOT_TRIAGE_IPINFO . "
                  WHERE ip = '" . self::esc($ip) . "' AND checked_at > DATE_SUB(NOW(), INTERVAL 7 DAY) LIMIT 1"
            );
            if (!$cached->EOF) {
                return (string)$cached->fields['usage_type'];
            }
            [$status, $body] = self::http(
                'https://api.abuseipdb.com/api/v2/check',
                ['ipAddress' => $ip, 'maxAgeInDays' => '30'],
                ['Key: ' . self::abuseIpdbKey(), 'Accept: application/json']
            );
            if ($status !== 200) {
                return '';
            }
            $data = json_decode($body, true);
            $usage = is_array($data) ? (string)($data['data']['usageType'] ?? '') : '';
            self::q(
                "INSERT INTO " . TABLE_BOT_TRIAGE_IPINFO . " (ip, usage_type, checked_at)
                 VALUES ('" . self::esc($ip) . "', '" . self::esc(self::truncate($usage, 64)) . "', NOW())
                 ON DUPLICATE KEY UPDATE usage_type = VALUES(usage_type), checked_at = NOW()"
            );
            return $usage;
        }

        /** Hosting, datacenter or VPN by either source (the shipped list, or AbuseIPDB's usage type). */
        public static function isDatacenter(string $ip): string
        {
            // iCloud Private Relay exits sit inside hosting networks but carry real customers.
            if (self::isPrivacyRelay($ip)) {
                return '';
            }
            if (self::inDatacenterList($ip)) {
                return 'list';
            }
            if (self::usageType($ip) === 'Data Center/Web Hosting/Transit') {
                return 'abuseipdb';
            }
            return '';
        }

        /**
         * Report a confirmed abuser to AbuseIPDB (off by default). Only in enforce mode, only for an
         * address taken from a trusted source (the real-visitor step ran), at most once a day per
         * address, and never more than the daily cap.
         */
        public static function reportAbuser(string $ip, string $why): void
        {
            if (!self::enforcing() || !self::on('BOT_TRIAGE_ABUSEIPDB_REPORT') || self::abuseIpdbKey() === ''
                || !isset($_SERVER['BOT_TRIAGE_CLIENT_IP']) || filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
                return;
            }
            $already = self::q(
                "SELECT 1 FROM " . TABLE_BOT_TRIAGE_EVENTS . "
                  WHERE event = 'reported' AND ip = '" . self::esc($ip) . "' AND created_at > DATE_SUB(NOW(), INTERVAL 1 DAY) LIMIT 1"
            );
            if (!$already->EOF) {
                return;
            }
            $today = self::q(
                "SELECT COUNT(*) AS n FROM " . TABLE_BOT_TRIAGE_EVENTS . "
                  WHERE event = 'reported' AND created_at > DATE_SUB(NOW(), INTERVAL 1 DAY)"
            );
            // With its tables failing, Bot Triage can't tell whether it already reported this address
            // or how many it reported today, so it doesn't report.
            if (self::$storageFailed || (int)($today->fields['n'] ?? 0) >= self::num('BOT_TRIAGE_ABUSEIPDB_REPORT_CAP', 100, 1)) {
                return;
            }
            // Category 19 = Bad Web Bot.
            [$status] = self::http(
                'https://api.abuseipdb.com/api/v2/report',
                ['ip' => $ip, 'categories' => '19', 'comment' => 'Bot Triage (Zen Cart): ' . $why],
                ['Key: ' . self::abuseIpdbKey(), 'Accept: application/json'],
                true
            );
            if ($status === 200) {
                self::logEvent('reported', 'abuseipdb', $ip, $why);
            }
        }

        // ------------------------------------------------------------------ Turnstile check

        /** The free Cloudflare Turnstile plugin's keys, when it's installed, on and configured. */
        public static function turnstileKeys(): array
        {
            $site = trim((string)self::cfg('TURNSTILE_SITE_KEY', ''));
            $secret = trim((string)self::cfg('TURNSTILE_SECRET_KEY', ''));
            if ($site === '' || $secret === '' || !self::on('TURNSTILE_STATUS', true)) {
                return [];
            }
            return ['site' => $site, 'secret' => $secret];
        }

        public static function challengeAvailable(): bool
        {
            return (string)self::cfg('BOT_TRIAGE_ON_LIMIT', 'challenge') === 'challenge' && self::turnstileKeys() !== [];
        }

        private static function hmacKey(): string
        {
            return (string)self::cfg('BOT_TRIAGE_SECRET', '');
        }

        public static function passCookieValid(string $ip): bool
        {
            $value = self::reqString($_COOKIE['bt_pass'] ?? '');
            $parts = explode('.', $value, 2);
            if (self::hmacKey() === '' || count($parts) !== 2 || !ctype_digit($parts[0]) || (int)$parts[0] < time()) {
                return false;
            }
            return hash_equals(self::signPass(self::key($ip), (int)$parts[0]), $value);
        }

        public static function signPass(string $key, int $expires): string
        {
            return $expires . '.' . hash_hmac('sha256', $key . '|' . $expires, self::hmacKey());
        }

        public static function setPassCookie(string $ip): void
        {
            $expires = time() + 60 * self::num('BOT_TRIAGE_PASS_MINUTES', 30, 1);
            $value = self::signPass(self::key($ip), $expires);
            $secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
            if (PHP_VERSION_ID >= 70300) {
                setcookie('bt_pass', $value, ['expires' => $expires, 'path' => '/', 'secure' => $secure, 'httponly' => true, 'samesite' => 'Lax']);
            } else {
                setcookie('bt_pass', $value, $expires, '/', '', $secure, true);
            }
        }

        /** Cloudflare's siteverify. True only on an explicit success. */
        public static function verifyTurnstile(string $token, string $ip): bool
        {
            $keys = self::turnstileKeys();
            if ($keys === [] || $token === '') {
                return false;
            }
            [$status, $body] = self::http(
                'https://challenges.cloudflare.com/turnstile/v0/siteverify',
                ['secret' => $keys['secret'], 'response' => $token, 'remoteip' => $ip],
                [],
                true
            );
            $data = json_decode($body, true);
            return $status === 200 && is_array($data) && !empty($data['success']);
        }
    }
}
