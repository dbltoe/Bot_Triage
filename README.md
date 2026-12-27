# Bot Triage

Version 1.1.9 · Zen Cart 1.5.8 through 3.0.0 · PHP 7.4 through 8.5 · GPL v2 · by myZenCartZone.com (dbltoe)

Bot Triage stops fake-cart and flood bots before they cost your store anything. It checks every storefront request before Zen Cart starts a session, so a refused bot never fills your sessions table, never reaches the cart and never sees a page. It's free, and it works on its own or together with the AbuseIPDB plugin and the free Cloudflare Turnstile plugin.

## What It Does

- **Finds the real visitor address.** Behind Cloudflare or another proxy, Bot Triage believes forwarded address headers only from that proxy. From anyone else it removes them, so nobody can fake an address to slip past a limit or get someone else banned. On Zen Cart 1.5.8 through 2.2.2 this also fixes the address Zen Cart itself records on orders and in Who's Online.
- **Limits how fast one address can ask for pages.** The defaults are more than 20 page requests in 10 seconds, or more than 60 in a minute. They come from a week of a real store's traffic, where the busiest real buyer made 11 and 20. Calls to ajax.php (instant search, One Page Checkout) have their own, higher limits (more than 60 in 10 seconds, or more than 120 in a minute) and never count against the page limits.
- **Bans for a while.** An address that crosses a limit is refused for 30 minutes, or sent to a human check if you use Cloudflare Turnstile.
- **Lets search engines through, verified.** Google, Bing, Apple and DuckDuckGo are recognized by the address lists they publish themselves. A browser name alone never gets anyone through.
- **Whitelist and block list.** Your own addresses are never counted. Known bad ones are always refused, and the admin page prints them as .htaccess lines so the web server can refuse them for free.
- **Cart guards.** On Zen Cart 1.5.8 through 2.2.0 it adds the buy_now referer check that Zen Cart has had built in since 2.2.1. There's also an optional limit on how many different products a guest can put in a cart.
- **Signup rules against bogus accounts.** New accounts from hosting, datacenter and VPN networks are refused, with a daily cap per address and per network, and a form sent without being loaded first is refused too. Every attempt is recorded, and a Suspect Accounts list lets you export and remove the fakes.
- **Limits on Contact Us and Ask a Question messages.** One address can send 5 a day, both forms counted together, and one network can send 20. Over that, the message isn't sent and the visitor is told so. You can change either number or turn it off.
- **Blocked countries and networks, only the ones you list.** Both lists start empty, so no country or network is ever blocked unless you add it. Add a country by its two-letter code, or a hosting company by its AS number, for signups only or for the whole storefront. When you save, Bot Triage downloads their address ranges and shows each network's name, so you can confirm it's the one you meant.
- **Works with AbuseIPDB.** Bot Triage is the companion AbuseIPDB looks for. AbuseIPDB skips its lookups (which count against your AbuseIPDB daily quota) for visitors Bot Triage has already handled and shows them with a gray "Deferred" badge in Who's Online. Optionally, Bot Triage can report confirmed abusers back to AbuseIPDB.
- **Watch mode first.** Bot Triage installs in Watch mode: it records what it would refuse and refuses nothing. Look at the Activity tab for a few days, then switch to Enforce.

## What It Doesn't Do

- It doesn't replace Cloudflare's own rules or AbuseIPDB's reputation checks. Use them together.
- It never blocks a country or network you haven't listed.
- It doesn't check card payments. Card testing at checkout is Fraud Screen's job.
- It never edits .htaccess, configure.php or any other file outside its own folder.
- It never takes your store down because of a problem of its own. If one of its tables fails, visitors are let through unchecked and the Status tab says so.

## Installing

1. Copy the `zc_plugins/BotTriage` folder into your store's `zc_plugins` folder.
2. In the admin, go to Modules > Plugin Manager, select Bot Triage and click Install.
3. Go to Configuration > Bot Triage. If your store is behind Cloudflare, set **Proxy in Front of This Store** to cloudflare. Add your own office address to the **Whitelist**, unless it's already in Zen Cart's own Down For Maintenance (exclude this IP-Address) setting, which counts too.
4. Leave **Mode** on watch for a few days and check Tools > Bot Triage, Activity tab.
5. When the would-refuse list shows only bots, set **Mode** to enforce.

Once it's installed, a superuser can open this guide from the **ReadMe** button in Plugin Manager.

## Settings

All settings are under Configuration > Bot Triage.

| Setting | Default | What It Does |
|---|---|---|
| Enable Bot Triage? | true | The master switch |
| Mode | watch | watch records only; enforce refuses for real |
| Proxy in Front of This Store | none | none, cloudflare, or custom |
| Custom Proxy Addresses | (empty) | Your proxies, for custom |
| Burst Limit (Requests in 10 Seconds) | 20 | Page requests per address in any 10 seconds |
| Minute Limit (Requests per Minute) | 60 | Page requests per address in any minute |
| Ajax Limit (ajax.php Calls in 10 Seconds) | 60 | ajax.php calls per address in any 10 seconds |
| Ajax Minute Limit (ajax.php Calls per Minute) | 120 | ajax.php calls per address in any minute |
| Ban Length (Minutes) | 30 | How long a crossed limit lasts |
| When a Limit Is Crossed | challenge | challenge (needs Turnstile keys) or refuse |
| Human Check Lasts (Minutes) | 30 | How long a passed check is trusted |
| Whitelist | (empty) | Never counted or refused. Neither are the addresses in Zen Cart's Down For Maintenance (exclude this IP-Address) setting |
| Block List | (empty) | Always refused |
| Blocked Countries | (empty) | Two-letter codes; save them on Tools > Bot Triage > Lists |
| Blocked Countries Apply To | signups | signups or storewide |
| Blocked Networks (AS Numbers) | (empty) | AS numbers (click an address on the Signups tab to find one); save them on Tools > Bot Triage > Lists |
| Blocked Networks Apply To | signups | signups or storewide |
| Buy Now Referer Guard (Zen Cart Before 2.2.1) | true | Core's buy_now rule for older stores |
| Guest Cart Line Limit | 0 | Different products a guest may add; 0 is off |
| Signups From Hosting Networks | refuse | refuse or off |
| Signups per Address per Day | 3 | 0 means no limit |
| Signups per Network per Day | 10 | IPv4 /24 or IPv6 /48; 0 means no limit |
| Signup Form Seconds | 3 | The form must be shown at least this long before it is sent; 0 means off |
| Refuse Signups Quietly | false | true shows Zen Cart's own "submitted for review" instead of saying why |
| Messages per Address per Day | 5 | Contact Us and Ask a Question, counted together; 0 means no limit |
| Messages per Network per Day | 20 | IPv4 /24 or IPv6 /48; 0 means no limit |
| Use AbuseIPDB for the Network Check | true | Also ask AbuseIPDB, when its plugin has a key |
| Report Abusers to AbuseIPDB | false | Report confirmed abusers |
| AbuseIPDB Reports per Day | 100 | The daily cap on reports |
| Keep Logs (Days) | 30 | How long the activity records are kept |
| Keep Signup Records (Days) | 90 | How long the signup records are kept |

## The Admin Page

Tools > Bot Triage has six tabs:

- **Status:** what's set up and what's missing, including your address as Bot Triage sees it (with an Add My Address to the Whitelist button), Zen Cart's own TRUSTED_PROXIES, AbuseIPDB, Turnstile, the newsletter checkbox, the shipped lists, and whether Bot Triage's own tables are working.
- **Activity:** counts for the last 24 hours and the latest 200 refusals and would-refusals.
- **Bans:** current bans, each with a Lift Ban button.
- **Lists:** the whitelist and block list, plus the .htaccess lines for the block list. Below them, the blocked countries and networks, each with its name, how many address ranges it has and when they were downloaded, and a Refresh button.
- **Signups:** every create-account attempt, with its verdict.
- **Suspect Accounts:** accounts with no orders, two or fewer logins, and a flag from signup or three or more saved addresses. Export them, or export and remove them. The export is always saved first, in your logs folder.

## Working With Other Plugins

- **AbuseIPDB (2.2.2 and later):** turn on its **Defer to External Triage** setting. The setting itself confirms it found Bot Triage.
- **Cloudflare Turnstile (free):** with its keys set, a crossed limit shows the human check instead of a refusal, so people sharing an address (phones, offices, privacy relays) can carry on. Turnstile itself keeps protecting your forms.
- **Fraud Screen:** checks card payments. Bot Triage doesn't.

## Behind Cloudflare or a Proxy

Set **Proxy in Front of This Store** to cloudflare, or to custom with your proxy's addresses. On Zen Cart 2.2.3 and later, Zen Cart decides the visitor address before any plugin runs, so also add your proxy's addresses to `TRUSTED_PROXIES` in `includes/configure.php`. The Status tab warns you when that's missing.

## If You're Locked Out

Bot Triage only refuses storefront pages. It never refuses your admin, so if the storefront turns you away, log in to the admin and do one of these:

- **Tools > Bot Triage, Status tab:** click **Add My Address to the Whitelist**. Your address then goes through every check, and any ban on it is lifted.
- **Configuration > Website Maintenance:** add your address to **Down For Maintenance (exclude this IP-Address)**, Zen Cart's own list of addresses that can use the store while it's down. Bot Triage never checks the addresses on it, so if yours is already there, Bot Triage won't lock you out.
- **Configuration > Bot Triage:** set **Enable Bot Triage?** to false to switch everything off, or set **Mode** to watch to keep recording without refusing anyone.

If you can't reach the admin either, Bot Triage isn't what's blocking you (see below). To switch it off anyway, run this one line in phpMyAdmin on the store's database. Replace `zen_` with your store's table prefix, which is `DB_PREFIX` in `includes/configure.php` (on many stores it's empty, so the table is just `configuration`):

```sql
UPDATE zen_configuration SET configuration_value = 'false' WHERE configuration_key = 'BOT_TRIAGE_STATUS';
```

That line is enough on its own. Every part of Bot Triage checks it, and it takes effect on the next page load; there's no need to change Mode as well. To turn Bot Triage back on, run it again with `'true'`, or set Enable Bot Triage? back to true in the admin. To stop Zen Cart loading the plugin at all, the same as Disable in Plugin Manager, run `UPDATE zen_plugin_control SET status = 0 WHERE unique_key = 'BotTriage';`, and undo it with `status = 1` or Enable in Plugin Manager. Settings and records are kept either way.

**Bot Triage or something else?**

- **Bot Triage** answers with a short page from your store's own address, titled **Too Many Requests**, **One Moment** (the human check) or **Not Available**, and only on storefront pages. Each refusal is listed with its address on the Activity tab.
- **A page that times out or won't connect,** on your admin and on other sites on the same server too, is your host's firewall. Ask your host to unblock your address.
- **A plain server "403 Forbidden" page** can come from the `.htaccess` lines on the Lists tab, if you pasted them into your store's `.htaccess`. Those refuse the listed addresses at the web server, admin included, and turning Bot Triage off doesn't lift them: take your address out of those lines.

## Upgrading and Uninstalling

Upload the new version folder beside the old one and click Upgrade in Plugin Manager; your settings are kept. Don't copy newer files over the old version's folder: Plugin Manager then never runs the upgrade. Uninstall removes Bot Triage's settings, tables and records. No core file is ever changed. Suspect Accounts exports stay in your logs folder until you delete them, since they hold customer details.

## Support

Source, issues and releases are on GitHub (https://github.com/dbltoe/Bot_Triage). Questions and problem reports go to the plugin's thread on the Zen Cart forum, Bot Triage Support Thread (https://www.zen-cart.com/threads/207533?page=1#post-1348209), which is also linked from the plugin's Plugin Manager panel.

As always, no warranty or guarantee is applied or implied. Always make backups before adding or editing any mod.

## Donations

This plugin is free. If it has saved you time or money, a donation is always welcome.

- Donate to JEANDRET, who maintains this plugin: https://myzencartzone.com/index.php?main_page=page&id=215
- Donate to Zen Cart, the free, open-source software this plugin runs on: https://www.zen-cart.com/donate

## Changelog

See `CHANGELOG.md`.

## Credits

Bot Triage's list of hosting and VPN networks is built from two MIT-licensed lists, X4BNet's lists_vpn (https://github.com/X4BNet/lists_vpn, Copyright (c) X4B) and brianhama's bad-asn-list (https://github.com/brianhama/bad-asn-list, Copyright (c) Brian Hamachek), turned into address ranges with ipverse's as-ip-blocks (https://github.com/ipverse/as-ip-blocks, public domain, CC0). The countries and networks you block are downloaded, when you save them, from ipverse's geo-ip-blocks (https://github.com/ipverse/geo-ip-blocks, CC0) and as-ip-blocks. Search engines are recognized by the address lists Google, Bing, Apple and DuckDuckGo publish, Cloudflare by its own published ranges, and iCloud Private Relay (never treated as a hosting network) by the exit list Apple publishes.

## License

Bot Triage is free software under the GNU General Public License, version 2 (https://www.gnu.org/licenses/old-licenses/gpl-2.0.html); the full text is in `LICENSE`. Copyright © 2026 myZenCartZone.com (dbltoe).
