# Changelog

## 1.1.9 (2026-12-27)

- New: daily limits on Contact Us and Ask a Question messages, both forms counted together: 5 from one address and 20 from one network (IPv4 /24, IPv6 /48). The page limits never caught a bot that sends one message every few minutes. Over a limit, in enforce mode, the message isn't sent and the visitor is told so; in watch mode it's only recorded, on the Activity tab. Only messages the store really sends are counted.
- Two new settings, Messages per Address per Day and Messages per Network per Day. 0 turns either one off. On a store already in enforce mode, both limits apply as soon as you upgrade.
- One new table holds the counts for two days: the address, its network, the form and the time, never the message or the sender.

## 1.1.8 (2026-12-26)

- New: Bot Triage never counts, checks or refuses the addresses in Zen Cart's own Down For Maintenance (exclude this IP-Address) setting (Configuration > Website Maintenance). If your address is already there, you don't need to whitelist it, and the Status tab says so. A proxy's address on that list is ignored, since it would let everyone behind the proxy through.
- Fixed: the two cart rules (the Buy Now referer guard and the guest cart limit) now skip whitelisted addresses too. Until now they still applied to them, although the whitelist is described as never checked or refused.
- No settings or database tables change.

## 1.1.7 (2026-12-26)

- Fixed: request values sent in an unexpected form no longer log PHP warnings. Bot Triage now treats any such value as empty, on the storefront and on its admin page.
- Docs: Zen Cart 2.2.3, like 2.3 and 3.0, decides the visitor address itself and reads `TRUSTED_PROXIES`. The README and docs said this was only 2.3 and 3.0; they now say 2.2.3 and later.
- Nothing else changes in how the plugin works or in the settings.

## 1.1.6 (2026-12-25)

- Fixed: after a visitor passes the human check, the return address they're sent back to now refuses control characters. A return address with one now sends the visitor to the store's home page.
- Fixed: on Zen Cart 1.5.8 and 2.0, an admin working in a language Bot Triage has no translation for got undefined-text warnings on every tab of Tools > Bot Triage (an error page on PHP 8), and the Bot Triage entries were missing from the admin menus. Any wording a translation leaves out is now shown in English.
- Nothing else changes in how the plugin works or in the settings.

## 1.1.5 (2026-12-25)

- New: an Add My Address to the Whitelist button on the Status tab, beside your address as Bot Triage sees it. It adds that address (an IPv6 address as its /64) to the whitelist and lifts any ban on it, so a store owner the storefront turned away can get back in from the admin, which Bot Triage never refuses. It isn't offered while Bot Triage is off, and it won't whitelist a proxy's address.
- Docs: a new If You're Locked Out section in the README. It covers getting back in from the admin, the one database line that switches Bot Triage off when the admin can't be reached, how to turn it back on, and how to tell a Bot Triage page from a host's firewall or the .htaccess lines.
- Corrected: the 1.1.4 entry below said the Export and Remove fault was on Zen Cart 3.0.0. It affects Zen Cart 2.2.1 and later.
- Nothing else changes in how the plugin works or in the settings.

## 1.1.4 (2026-12-22)

- On the Suspect Accounts tab, the saved export file is now named from one of two fixed words, export or remove, to match what you asked for. Before, the name used the action's own text from the request, which the page had already limited to those same two words. The files are named exactly as before. The Plugins Library's scan read the old line as request data reaching a file name and listed it.
- Fixed: on Zen Cart 2.2.1 and later, Export and Remove stopped with an error page if one of the ticked accounts no longer existed, for example after it was removed in another tab. That account is now skipped. The list had already been saved, and the other accounts are removed as before.
- Nothing else changes in how the plugin works or in the settings.

## 1.1.3 (2026-12-20)

- Tested on Zen Cart 2.0.2, 2.1.1 and 2.2.3, which are now in the manifest's list of supported versions. No other changes.

## 1.1.2 (2026-12-13)

- Export and Remove on the Suspect Accounts tab also deletes the removed accounts' archived emails. Zen Cart's own customer delete leaves the email archive alone, so with Email Archiving on, a removed bot account's welcome email stayed behind, along with whatever name the bot typed.
- On Zen Cart 3.0.0, Export and Remove no longer stops with a fatal error on an account whose default address isn't one of its own saved addresses. Zen Cart 3.0.0's Customer class fails while loading such an account, so Bot Triage now points the default at one of the account's addresses just before deleting it.
- The guest-cart message reads correctly when the limit is 1.
- The hosting-network list's header carries the MIT permission notice of the two MIT-licensed lists it's built from.
- Docs: Uninstall removes eight tables (not six), a store can define twelve wording constants (not eleven), and Suspect Accounts exports stay in the logs folder after Uninstall, since they hold customer details.

## 1.1.1 (2026-12-09)

- iCloud Private Relay customers are no longer refused at signup. Apple's relay exits sit inside hosting networks on Bot Triage's list (Akamai and Fastly), so most Safari users with Private Relay on were refused as hosting-network signups: about 81% of the relay's IPv4 addresses and 89% of its IPv6 ranges. Addresses on Apple's published exit list are now never treated as hosting networks. Reported in GitHub issue #3.
- The supported Zen Cart versions in the manifest are written out in full (v1.5.8 rather than v158).

## 1.1.0 (2026-12-03)

- Signups: the create-account form must have been shown in the visitor's session, at least 3 seconds before it's sent (new setting Signup Form Seconds; 0 turns it off). A script that posts straight to the form is refused and told to reload the page. One Page Checkout's registration form is covered too.
- New setting Refuse Signups Quietly, off by default. When on, a refused signup sees Zen Cart's own "your account request has been submitted for review" instead of the reason, and no account is made. The Signups tab still records the real reason.
- Suspect Accounts also lists accounts with 3 or more saved addresses and no orders, including accounts made before Bot Triage was installed. The export has an addresses column.
- Every address on the Activity, Signups and Suspect Accounts tabs links to a lookup page that shows its network's AS number and owner, and the Networks list explains how to find one. The Signups tab's second address column is now called Range.
- The hosting-network list adds AS43444 (Fast Servers), seen sending a flood of bot accounts.
- Admin pages reworked for accessibility (WCAG 2.2): AAA contrast on our own colors, a label on every field, 44 px targets, visible focus, named tabs and regions. The Status tab is a two-column list with links to each plugin's Plugins Library page.
- Upgrading from 1.0.1 adds the two new settings and keeps everything else.

## 1.0.1 (2026-12-03)

- A problem with Bot Triage's own tables no longer stops the storefront. If one of its queries fails, the visitor is let through, the error is noted once every 10 minutes in the logs folder, and nothing is reported to AbuseIPDB while it lasts. Before, every storefront page stopped with "An Error occurred".
- The Status tab shows whether Bot Triage's tables are working, and says so when they're older than its files (a newer copy uploaded over the same version folder).
- Upgrading from 1.0.0 in Plugin Manager also rebuilds a counters table left by a pre-release copy.

## 1.0.0 (2026-12-02)

First release.

- The real visitor address behind Cloudflare or another proxy; forwarded headers from anyone else are removed.
- An early gate before Zen Cart starts a session: rate limits (20 in 10 seconds, 60 a minute), separate ajax.php limits (60 in 10 seconds, 120 a minute), bans, whitelist and block list.
- Search engines recognized by their own published address lists.
- Optional Cloudflare Turnstile human check instead of a refusal.
- Cart guards: the buy_now referer check for Zen Cart 1.5.8 through 2.2.0, and an optional guest cart line limit.
- Signup rules: hosting-network check (shipped list plus AbuseIPDB), daily caps per address and per network, a record of every attempt, and a Suspect Accounts list with export and removal.
- Blocked countries and networks (AS numbers), empty until the store owner lists some, for signups only or the whole storefront; their address ranges are downloaded from ipverse when the lists are saved.
- AbuseIPDB companion, and optional reporting of confirmed abusers to AbuseIPDB.
- Watch mode by default.
