# Plugins Library listing (draft)

Not submitted. Needs, before submitting: the GitHub repo `dbltoe/Bot_Triage` and its v1.0.0 release, the forum support thread (its opening-post permalink goes into the manifest, README.md and this file, then rebuild), and John's choice of category. The zip must hold no tests/, spikes/ or tools/ (check with `unzip -l`).

The Library shows Description and Release Changelog as plain text: line breaks survive, Markdown doesn't. The two blocks below are written that way; paste them as they are.

- **Name:** Bot Triage
- **Type (category):** John's choice. Suggested: Other Modules, beside Cloudflare Turnstile, where store owners already look for anti-bot tools.
- **GitHub Repository URL:** https://github.com/dbltoe/Bot_Triage
- **Forum Support Thread:** (create new; permalink to follow)
- **Release Version:** 1.0.0
- **Encapsulated?** Yes
- **Zen Cart versions:** 1.5.8, 2.0.0, 2.0.1, 2.1.0, 2.2.0, 2.2.1, 2.2.2, 2.3.0, 3.0.0
- **License:** GNU GPL v2

## Description

```
Stops fake-cart and flood bots before they cost your store anything. Bot Triage checks every storefront request before Zen Cart starts a session, so a refused bot never fills your sessions table, never reaches the cart and never sees a page.

- Finds the real visitor address behind Cloudflare or another proxy, and ignores forged forwarded headers.
- Per-address rate limits and short bans, with defaults taken from a real store's traffic. ajax.php (instant search, One Page Checkout) has its own limit.
- Google, Bing, Apple and DuckDuckGo let through by the address lists they publish, never by browser name.
- Whitelist and block list, with the block list printed as .htaccess lines.
- Buy Now referer guard for Zen Cart 1.5.8 to 2.2.0, and an optional guest cart limit.
- Signup rules against bogus accounts: no new accounts from hosting, datacenter or VPN networks, daily caps per address and per network, every attempt recorded, and a Suspect Accounts list to export and remove the fakes.
- Blocked countries and networks (AS numbers), empty until you list some, for signups only or the whole storefront. No outside account or API key needed.
- Works with AbuseIPDB (Defer to External Triage) and the free Cloudflare Turnstile plugin (a human check instead of a hard refusal). Reporting abusers back to AbuseIPDB is optional and off by default.
- Installs in Watch mode: it records what it would refuse and refuses nothing until you switch to Enforce.

Free, encapsulated, no core or template files changed. Zen Cart 1.5.8 through 3.0.0, PHP 7.4 through 8.5.
```

## Release Changelog (v1.0.0)

```
First release.
- Request gate before sessions: rate limits, bans, whitelist, block list, verified search engines.
- Real visitor address behind Cloudflare or a custom proxy.
- Cart guards: Buy Now referer check (Zen Cart before 2.2.1), optional guest cart line limit.
- Signup rules: hosting-network check, daily caps, signup log, Suspect Accounts export and removal.
- Blocked countries and networks, empty by default, for signups only or storewide.
- AbuseIPDB companion, optional reporting (off by default), Cloudflare Turnstile human check.
- Admin page with Status, Activity, Bans, Lists, Signups and Suspect Accounts tabs.
```
