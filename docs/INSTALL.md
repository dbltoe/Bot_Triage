# Installing Bot Triage

## Requirements

- Zen Cart 1.5.8 through 3.0.0, on PHP 7.4 through 8.5.
- MySQL or MariaDB. Bot Triage keeps its request counters in a MEMORY table when the server allows it, and in an ordinary InnoDB table when it doesn't. Either works; the Status tab shows which one you got.
- Nothing else. AbuseIPDB and the free Cloudflare Turnstile plugin make Bot Triage better but aren't required (see "Working With Other Plugins" below).

## Install

1. Upload `zc_plugins/BotTriage/v1.1.9/` to your store's `zc_plugins/BotTriage/v1.1.9/`.
2. Admin > Modules > Plugin Manager > Bot Triage > **Install**.
3. Open **Configuration > Bot Triage** (the **Settings** button in the plugin's Plugin Manager panel goes there too) and check two things:
   - **Proxy in Front of This Store.** If your store runs through Cloudflare, set it to cloudflare. If it's behind another proxy or load balancer, set it to custom and list that proxy's addresses under **Custom Proxy Addresses**. If you're not sure, open Tools > Bot Triage first: the Status tab shows your address as Bot Triage sees it. If that isn't your own address, there's a proxy in front of the store.
   - **Whitelist.** Add your own office or home address, so you're never counted while you work on the store. If it's already in Configuration > Website Maintenance > Down For Maintenance (exclude this IP-Address), you can skip this: Bot Triage never checks the addresses there either.
4. Leave **Mode** on watch.

Bot Triage installs in **Watch mode**. It records what it would refuse, under Tools > Bot Triage > Activity, and refuses nothing. It's safe to install on a live store.

## Going from Watch to Enforce

1. Let it watch for a few days of normal trade, including a busy day if you can.
2. Look at Tools > Bot Triage > Activity. Every "would_refuse" line shows the address, what it crossed, and the page and browser it claimed.
3. If a real customer, a payment processor's callback or your own monitoring shows up there, add its address to the **Whitelist**. If a whole kind of visitor shows up (for example, an office where everyone shares one address), raise the limit a little instead.
4. When the list shows only bots, set **Mode** to enforce.

You can go back to watch at any time. Bans already set run out on their own (30 minutes by default), or lift them from the Bans tab.

## Behind Cloudflare on Zen Cart 2.2.3 and Later

Zen Cart 2.2.3 and later decide the visitor's address themselves, before any plugin runs. Bot Triage's own checks always use the right address, but for Zen Cart's records (orders, Who's Online) to be right too, add your proxy's addresses to `TRUSTED_PROXIES` in `includes/configure.php`. For Cloudflare, that's the list at https://www.cloudflare.com/ips/ (CIDR ranges are fine):

```
define('TRUSTED_PROXIES', ['173.245.48.0/20', '103.21.244.0/22', '2400:cb00::/32']);
```

That example is shortened; use Cloudflare's full list. The Status tab warns you when the proxy setting is on and `TRUSTED_PROXIES` is empty. On Zen Cart 1.5.8 through 2.2.2, Bot Triage fixes the address for all of Zen Cart, so there's nothing to add.

## Working With Other Plugins

- **AbuseIPDB (Zen Cart 2.2.2 and later):** install it as usual, then turn on its **Defer to External Triage** setting. AbuseIPDB then skips its lookups (which count against your AbuseIPDB daily quota) for visitors Bot Triage has already handled. Tools > Bot Triage > Status shows whether that setting is on.
- **Cloudflare Turnstile (free):** with its keys entered and switched on, a visitor who crosses a limit gets Cloudflare's human check instead of a refusal, so people sharing one address can carry on. Nothing to set in Bot Triage; **When a Limit Is Crossed** is already on challenge.
- **Fraud Screen:** keep using it for card testing at checkout. Bot Triage doesn't look at payments.

## Upgrading

Upgrade in Plugin Manager: upload the new version folder beside the old one and click **Upgrade**. Your settings, lists and records are kept.

Don't copy a newer version's files over the old version's folder. Plugin Manager then never runs the upgrade, and Bot Triage's tables can fall behind its files. If that happens, Bot Triage lets visitors through unchecked rather than stop your store, and the Status tab's **Storage Tables** line says what to do.

## Uninstall

Plugin Manager > Bot Triage > **Uninstall** removes Bot Triage's settings, its admin pages and its nine tables, with every record in them (bans, activity, signup attempts, message counts). No core file or `.htaccess` was ever changed, so there's nothing else to undo. Suspect Accounts exports (`bot_triage_export_*.csv` and `bot_triage_remove_*.csv`, with customer names, email addresses and phone numbers) stay in your logs folder until you delete them, and so does the `bot_triage_storage_error.log` note if a query ever failed. If you pasted Bot Triage's `.htaccess` lines into your `.htaccess` yourself, they stay until you remove them.

Then delete the `zc_plugins/BotTriage` folder, or Plugin Manager keeps listing Bot Triage as available to install.
