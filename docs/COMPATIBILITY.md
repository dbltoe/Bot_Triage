# Compatibility

Zen Cart 1.5.8 through 3.0.0, on PHP 7.4 through 8.5, from one codebase. Every shipped file is linted on each PHP version, and the unit checks (`tests/core_check.php`) pass on each of them.

| Zen Cart | Works | Run in a real store | Notes |
|---|---|---|---|
| 1.5.8 | yes | not yet | Bot Triage also corrects the visitor address Zen Cart records, and adds the buy_now referer guard. |
| 2.0.x | yes | not yet | As 1.5.8. |
| 2.1.x | yes | not yet | As 1.5.8. |
| 2.2.0 | yes | not yet | As 1.5.8. |
| 2.2.1, 2.2.2 | yes | 2.2.2 on PHP 8.4 | Zen Cart has its own buy_now guard from 2.2.1, so Bot Triage's stands aside. |
| 2.3 | yes | not yet | Zen Cart decides the visitor address itself; see "Behind a Proxy" below. |
| 3.0.0 | yes | 3.0.0 on PHP 8.5 | As 2.3. |

"Run in a real store" means the whole plugin was installed, exercised and uninstalled in a working store: watch and enforce, the lists, `ajax.php`, the guest cart limit, a refused signup, every admin tab, then a clean uninstall. The other releases were checked against each release's own code: where Bot Triage hooks in, which core functions and notifiers it uses, and how the installer and admin page load.

## What Bot Triage Relies On

- **Plugin Manager's load points.** The gate runs on the storefront at init breakpoint 65: after Zen Cart's settings and functions, before sessions (70). Every release from 1.5.8 to 3.0.0 sorts these points the same way. The cart guards run at 139, just before the cart handler (140).
- **Two core notifiers for signups**, both present from 1.5.8 to 3.0.0: `NOTIFY_CREATE_ACCOUNT_VALIDATION_CHECK` to check an attempt, and `NOTIFY_MODULE_CREATE_ACCOUNT_ADDED_CUSTOMER_RECORD` to link the new account to its attempt.
- **Core's `Customer` class** for Suspect Accounts removal (`Customer::delete()`, present from 1.5.8 to 3.0.0), so the account, its addresses and its other records go the way core removes them.
- **`ajax.php` detection** by Zen Cart's `IS_AJAX_REQUEST` (2.2.0 and later), or by the script's name before that.

## Behind a Proxy

On 1.5.8 through 2.2.2, Zen Cart believes the leftmost `X-Forwarded-For` address, which any visitor can fake. Bot Triage settles the real address before sessions start and removes any forwarded header it doesn't believe, so all of Zen Cart sees the corrected address.

On 2.2.3 and later, Zen Cart records the address itself before any plugin runs, using its own `TRUSTED_PROXIES` setting. Bot Triage's checks still use the right address. For Zen Cart's records to match, add your proxy's addresses to `TRUSTED_PROXIES` (see INSTALL.md). The Status tab warns you when that's missing.

## Other Plugins

- **AbuseIPDB** 4.0.16 and later (Zen Cart 2.2.2 and later): Bot Triage provides the companion class AbuseIPDB looks for. Checked with 4.0.18.
- **Cloudflare Turnstile** (free): Bot Triage reads its keys for the human check. Turnstile keeps protecting its own forms as before.
- **One Page Checkout:** its account-registration form fires the same signup notifier as core, so it's checked the same way (read from One Page Checkout 2.6.4 and 2.7.0's code). Guest checkout is never affected.
- **Templates:** Bot Triage doesn't touch the template. The refused and human-check pages are its own small pages, sent instead of the store's.

## Web Servers

The checks run in PHP, so they work on any web server. The `.htaccess` lines the Lists tab prints are for Apache 2.4 and LiteSpeed (checked on LiteSpeed); nginx needs `deny` lines in its own configuration instead.

## Databases

Any MySQL or MariaDB that your Zen Cart release supports. The request counters go in a MEMORY table when the server allows that engine, and in InnoDB when it doesn't. MEMORY counters are lost on a database restart, which only resets the counts.
