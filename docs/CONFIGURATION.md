# Configuring Bot Triage

Everything is under **Configuration > Bot Triage**. The admin page, **Tools > Bot Triage**, shows what Bot Triage is doing.

## How a Request Is Checked

Every storefront request that runs Zen Cart (pages, `ajax.php`, and anything else that loads Zen Cart's `application_top.php`) is checked before Zen Cart starts a session. Images, stylesheets and scripts are served by the web server and never reach Bot Triage. The admin is never checked.

In order:

1. A visitor who passed the human check recently goes straight through.
2. An address on the **Whitelist** goes straight through.
3. An address on the **Block List** is refused.
4. Google, Bing, Apple and DuckDuckGo go straight through, recognized by the address lists those companies publish. A browser name alone never gets anyone through.
5. A country or network you've listed for the whole storefront is refused (see Blocked Countries and Networks below).
6. Everything else is counted. An address over a limit, or already banned, is refused or sent to the human check.

In watch mode, steps 3, 5 and 6 only record what they would have done.

## Settings

### Switches

| Setting | Default | Notes |
|---|---|---|
| Enable Bot Triage? | true | false switches every check off without uninstalling. Your lists and records are kept. |
| Mode | watch | watch records what would be refused and refuses nothing. enforce refuses (or sends to the human check) for real. The signup rules and message limits follow the same mode. |

### The Visitor's Address

| Setting | Default | Notes |
|---|---|---|
| Proxy in Front of This Store | none | none: forwarded address headers are never believed, and Bot Triage removes them so nothing else in the store is fooled by them either. cloudflare: believed only when the request comes from Cloudflare's published addresses (shipped with the plugin). custom: believed only from the addresses below. |
| Custom Proxy Addresses | (empty) | For custom. Addresses or CIDR ranges of your proxies or load balancers, separated by commas or new lines. |

Choosing cloudflare on a store that isn't behind Cloudflare does no harm: no request comes from Cloudflare's addresses, so no forwarded header is believed. Choosing none on a store that is behind Cloudflare is the mistake to avoid: every visitor then looks like a Cloudflare address, and busy Cloudflare addresses cross the limits. The Status tab shows your address as Bot Triage sees it; it should be your own.

### Limits

| Setting | Default | Notes |
|---|---|---|
| Burst Limit (Requests in 10 Seconds) | 20 | Page requests one address may make in any 10 seconds. |
| Minute Limit (Requests per Minute) | 60 | Page requests one address may make in any minute. |
| Ajax Limit (ajax.php Calls in 10 Seconds) | 60 | `ajax.php` calls have their own limits and never count toward the two above. |
| Ajax Minute Limit (ajax.php Calls per Minute) | 120 | `ajax.php` calls one address may make in any minute, so a bot that keeps a steady pace just under the 10-second limit is still caught. |
| Ban Length (Minutes) | 30 | How long an address that crosses a limit is refused or sent to the human check. |
| When a Limit Is Crossed | challenge | challenge shows Cloudflare Turnstile's human check when the free Cloudflare Turnstile plugin is installed, switched on and has its keys. Without it, the visitor is refused instead. refuse always refuses. |
| Human Check Lasts (Minutes) | 30 | After passing the check, a visitor isn't counted or checked again for this long. |

The defaults come from a week of a real store's traffic. The busiest real buyer made 11 page requests in 10 seconds and 20 in a minute. Counting `ajax.php` too (instant search fires one call per keystroke, and One Page Checkout makes several), the busiest shopper made 36 requests in 10 seconds and 67 in a minute. Googlebot's busiest minute was 17 requests, and it's exempt anyway. The limits caught AI crawlers and scrapers (some at 120 requests a minute) and no shoppers.

A refused visitor gets a short "Too Many Requests" page with HTTP status 429 and a Retry-After header, which well-behaved crawlers respect. IPv6 visitors are counted per /64 network, because one IPv6 device can use many addresses in its /64.

**Raise a limit** if an office, school or mobile network where many people share one address shows up in the Activity tab. **Lower one** only if bots are getting through below it; the Activity tab's "would_refuse" lines in watch mode show what a lower limit would catch.

### Lists

| Setting | Default | Notes |
|---|---|---|
| Whitelist | (empty) | Never counted, checked or refused: your own office, an uptime monitor, a payment processor's callback addresses if they ever show up in the Activity tab. |
| Block List | (empty) | Always refused, in enforce mode. |

Both take single addresses or CIDR ranges (IPv4 and IPv6), separated by commas or new lines. They're easier to edit on the Lists tab of Tools > Bot Triage, which tells you about any entry it couldn't read and prints the block list as `.htaccess` lines.

**The `.htaccess` lines** let the web server refuse those addresses before PHP even starts, which costs nothing. The first form (`<RequireAll>` with `Require not ip`) is Apache 2.4's own, and LiteSpeed honors it. The second (`Order` / `Deny from`) is the older Apache form, for servers that need it. Paste one form, not both, into your store's root `.htaccess`. Bot Triage never edits `.htaccess` itself. On nginx, use `deny` lines in the server configuration instead. Bot Triage's own block list keeps working whatever the web server does.

### Blocked Countries and Networks

| Setting | Default | Notes |
|---|---|---|
| Blocked Countries | (empty) | Two-letter country codes, separated by commas. |
| Blocked Countries Apply To | signups | signups: only new accounts from the listed countries are refused. storewide: the listed countries are refused on every storefront page. |
| Blocked Networks (AS Numbers) | (empty) | Hosting companies and providers by their public AS number (for example AS64500), separated by commas. To find one, click an address on the Signups, Activity or Suspect Accounts tab, which opens its lookup page at bgp.he.net, or look the address up there yourself, and copy the AS number shown (for example AS55821). |
| Blocked Networks Apply To | signups | signups or storewide, as above. |

Both lists start empty, and Bot Triage never blocks a country or network you haven't listed. A store that sells into a country simply leaves it off.

**Save them on the Lists tab** of Tools > Bot Triage. Saving downloads each listed country's or network's address ranges from ipverse (free, CC0, updated daily) and keeps them in Bot Triage's own tables; each network's name is shown beside its number, so you can confirm it's the one you meant. **Refresh** downloads them all again, to pick up addresses they've gained since. A country or network added only on the Configuration page isn't blocked until you press Save on the Lists tab, and the Status tab warns about it. Taking one off works straight away from either page.

- **Countries** are matched by where their address ranges are registered. A visitor using a VPN in another country isn't caught by country; blocking the VPN provider's network catches that.
- **The whitelist always wins**, and Google, Bing, Apple and DuckDuckGo are never refused, even from a blocked country.
- **Your own server is never refused by these lists**, so cron jobs that call the store from its own server (Abandoned Carts, feeds, sitemaps) keep running even if you block the server's own country. The server is still counted toward the rate limits as usual.
- **On the whole storefront**, a refused visitor gets a short "Not Available" page with HTTP status 403, and no Retry-After, since waiting won't help. Each address is recorded in the Activity tab at most once an hour, not on every page.
- **At signup**, a listed country or network is refused under either choice, with its own message, and the Signups tab shows the reason as blocked_country or blocked_network.
- **The cost** is one indexed database read per storefront request for each list set to storewide, and nothing at all while the lists are empty or set to signups.

### Cart Guards

| Setting | Default | Notes |
|---|---|---|
| Buy Now Referer Guard (Zen Cart Before 2.2.1) | true | On Zen Cart 1.5.8 through 2.2.0, refuses `buy_now` links that don't come from your own pages. Bots use those links to fill carts without loading a product page. Zen Cart has done this itself since 2.2.1, so the setting does nothing there. |
| Guest Cart Line Limit | 0 | A guest whose cart already holds this many different products is sent to the login page, with a message, before adding another. 0 is off. Changing the quantity of something already in the cart is always allowed, and logged-in customers are never limited. |

### Signups

| Setting | Default | Notes |
|---|---|---|
| Signups From Hosting Networks | refuse | refuse: new accounts from hosting, datacenter and VPN networks are refused, in enforce mode. Browsing, guest checkout and logging in from those networks are never affected. off: not checked. |
| Signups per Address per Day | 3 | New accounts one address may open in 24 hours. 0 is no limit. |
| Signups per Network per Day | 10 | New accounts one network (IPv4 /24, IPv6 /48) may open in 24 hours. 0 is no limit. |
| Signup Form Seconds | 3 | A new account is refused, in enforce mode, unless the visitor was shown the form (on the Create Account or Login page) at least this many seconds before sending it. Scripts that send the form without loading it are caught. A refused visitor is asked to reload the page and send the form again. 0 is off. |
| Refuse Signups Quietly | false | false: a refused signup is told why and what to do (turn off a VPN, reload the page, try tomorrow). true: it sees Zen Cart's own "Thank you, your account request has been submitted for review" and nothing is created, which tells a bot nothing; but a real customer who is caught thinks the account is under review and won't know to contact you. One Page Checkout's registration form behaves the same way. |

These rules check every form that creates an account: the Create Account page, the Login page's new-customer form, and One Page Checkout's account-registration form. A refused signup creates no account and sends no welcome email; the visitor sees a message asking them to turn off their VPN or try again tomorrow. Every attempt, allowed or refused, is listed on the Signups tab.

**Hosting networks** are recognized by a list shipped with the plugin: about 980 hosting, cloud and VPN providers, with mobile and home internet providers kept out on purpose. Addresses on Apple's published list of iCloud Private Relay exits are never treated as hosting networks, even when the relay runs through one (Akamai and Fastly do), because many real Safari customers share them. When the AbuseIPDB plugin is installed with an API key, Bot Triage can also ask AbuseIPDB (next section).

**Suspect Accounts** (Tools > Bot Triage) lists accounts with no orders, two or fewer logins, and a flag: opened from a hosting network, or over a cap, while Bot Triage was watching; or three or more saved addresses, which also finds accounts made before Bot Triage was installed. Tick the ones you want and click **Export Selected**, or **Export and Remove Selected**. Removing always saves a CSV of those accounts to your logs folder first, and skips any account that has placed an order since the list was drawn. A removed account's archived emails (when Email Archiving is on) are deleted with it. The signup flags only cover signups made while Bot Triage was installed.

### Contact Us and Ask a Question

| Setting | Default | Notes |
|---|---|---|
| Messages per Address per Day | 5 | Contact Us and Ask a Question messages, counted together, that one address may send in 24 hours. 0 is no limit. |
| Messages per Network per Day | 20 | The same messages from one network (IPv4 /24, IPv6 /48) in 24 hours, for spam spread over neighboring addresses. 0 is no limit. |

The page limits don't stop a bot that sends one message every few minutes; these do. Only messages the store really sends are counted, so a customer who mistypes an email address doesn't use one up. IPv6 visitors are counted per /64 network, as they are for the page limits.

Over a limit, in enforce mode, the message isn't sent. The form comes back with a note saying so, and asks the visitor to try tomorrow or contact you another way. The Activity tab lists each one as message_refused (message_would_refuse in watch mode), with the form and the counts. Whitelisted addresses, and those in Down For Maintenance (exclude this IP-Address), are never limited or counted.

These limits don't ban anyone: the visitor can go on browsing and ordering. They won't catch spam that sends only a message or two from each of many unrelated addresses; a captcha such as the free Cloudflare Turnstile plugin helps there. **Raise the limits** if many of your customers write to you from one office, school or mobile network: everyone behind a shared address counts as one.

### AbuseIPDB

| Setting | Default | Notes |
|---|---|---|
| Use AbuseIPDB for the Network Check | true | When the AbuseIPDB plugin is installed with an API key, a signup attempt also asks AbuseIPDB whether the address is a datacenter. One lookup per signup attempt, cached for 7 days. Never used for ordinary page requests. |
| Report Abusers to AbuseIPDB | false | Reports confirmed abusers to AbuseIPDB with your key, as "Bad Web Bot". |
| AbuseIPDB Reports per Day | 100 | The most reports sent in 24 hours, so reports never use up your AbuseIPDB quota. |

A report goes out only when all of these are true:

- Mode is enforce.
- The address came from a trusted source: a direct connection, or a proxy you've set. A forwarded header Bot Triage didn't believe is never reported.
- It's a public address, and it hasn't been reported in the last 24 hours.
- The visitor crossed a limit and, if the human check is available, ignored or failed it and kept going. Without the human check, crossing a limit is the confirmation.

Block-list, blocked-country, blocked-network, signup and message refusals are never reported. Reporting sends the visitor's address and a one-line reason to AbuseIPDB, which publishes reports; mention it in your privacy policy if you switch it on.

### Housekeeping

| Setting | Default | Notes |
|---|---|---|
| Keep Logs (Days) | 30 | Refusal and would-refuse records older than this are removed. |
| Keep Signup Records (Days) | 90 | Signup attempt records (address, network, email address) older than this are removed. |
| Human Check Key | (generated) | Signs the human-check pass cookie. Generated at install; changing it ends every current pass. There's no need to change it. |

Message counts (the address, its network, the form and the time, never the message or the sender) are kept for two days. Old records are removed a few hundred at a time during normal traffic, so there's no cron job to set up.

## The Status Tab

Tools > Bot Triage > Status is the checklist. It shows your address as Bot Triage sees it, the proxy setting, Zen Cart's own `TRUSTED_PROXIES` (2.2.3 and later), whether AbuseIPDB and its Defer to External Triage setting are on, whether the Turnstile keys are set, Fraud Screen, the blocked countries and networks (with a warning for any that aren't downloaded yet), Zen Cart's Prevent Spider Sessions setting, the buy_now guard, the counter table's type and the size of the shipped lists.

Beside your address is an **Add My Address to the Whitelist** button. It adds the address this admin page sees (an IPv6 address as its /64) to the whitelist and lifts any ban on it, so an owner the storefront turned away can get back in. It isn't offered while Bot Triage is switched off, and it refuses an address that belongs to a proxy (a Cloudflare edge, or one of your trusted proxies), since that would let everyone behind the proxy through. For other ways back in, see If You're Locked Out in the README.

The button isn't needed for an address in **Down For Maintenance (exclude this IP-Address)** (Configuration > Website Maintenance), Zen Cart's own list of addresses that can use the store while it's down. Bot Triage never counts, checks or refuses those addresses, and the Status tab says so when yours is one of them. Each address has to match in full. A proxy's address on that list is ignored. If your provider changes your address, take the old one off that list.

It also checks **Show Newsletter Checkbox** (Configuration > Customer Details). If it's set to 2, the box is pre-checked, so every bot account joins your mailing list; set it to 1 (Display Unchecked).

## Outside Services

Bot Triage makes no outside calls unless you set it up to:

- AbuseIPDB (`api.abuseipdb.com`): the signup network check and reports, only with an AbuseIPDB key.
- Cloudflare (`challenges.cloudflare.com`): the human check, only with Turnstile keys.
- ipverse's lists on GitHub (`raw.githubusercontent.com`): the address ranges of the countries and networks you block, only when you save or refresh them on the Lists tab. This happens from the admin page, never while a visitor waits.

Every call has a short timeout (3 seconds to connect, 5 in all; the list downloads allow 30, since a large country's list is a megabyte or more). If a service doesn't answer, the signup is judged by the shipped list alone, a human check that can't be verified counts as not passed, and a country or network that couldn't be downloaded is named in a message and isn't blocked until a later save or Refresh succeeds.
