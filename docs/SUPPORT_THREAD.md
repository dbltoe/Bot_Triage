**Support thread:** not created yet. John creates it ("Bot Triage [Support Thread]", All Other Contributions/Addons, like Cloudflare Turnstile's thread 207429), and posts it himself; nothing goes up without his approval. Once it's up, its opening-post permalink (`/threads/N?page=1#post-M`) goes into the manifest's Forum Thread button, README.md (both copies) and PLUGIN_LIBRARY_LISTING.md, then the package is rebuilt. The download link below assumes the GitHub repo and release exist first.

Opening post below (forum Markdown). A short reply for the existing "Bots with Fake carts" thread (207233) follows it.

---

**Bot Triage** stops fake-cart and flood bots before they cost your store anything. It checks every storefront request before Zen Cart starts a session, so a refused bot never fills your sessions table, never reaches the cart and never sees a page.

Free and encapsulated (zc_plugins), for Zen Cart 1.5.8 through 3.0.0 on PHP 7.4 through 8.5. Download and source: https://github.com/dbltoe/Bot_Triage/releases/latest

**Why it exists**

One store we look after was getting about half a million requests a day from well over a hundred thousand addresses, each address making only a request or two. Fake carts and sessions piled up, and Cloudflare's free plan didn't stop it. What finally did was several tools working together: AbuseIPDB's reputation and country blocking, a few narrow blocks at the web server, and Zen Cart's buy_now check. Bot Triage puts the pieces Zen Cart was missing into one free plugin, so any store can do the same.

**What it does**

- **Finds the real visitor address.** Behind Cloudflare or another proxy, it believes forwarded headers only from that proxy and removes them from anyone else, so nobody can fake an address to dodge a limit.
- **Limits how fast one address can ask for pages**, with a short ban for anyone who goes over. The defaults come from a week of real traffic: the busiest real buyer made 11 page requests in 10 seconds, and the limit is 20. Instant search and One Page Checkout's ajax calls have their own, higher limit.
- **Lets search engines through, verified.** Google, Bing, Apple and DuckDuckGo are recognized by the address lists they publish. Calling yourself Googlebot gets you nothing.
- **Whitelist and block list.** The admin page prints the block list as `.htaccess` lines, so the web server can refuse those addresses for free.
- **Cart guards.** Zen Cart's buy_now check for stores older than 2.2.1, and an optional limit on how many different products a guest can put in a cart.
- **Signup rules against bogus accounts.** No new accounts from hosting, datacenter or VPN networks, a daily cap per address and per network, a record of every attempt, and a Suspect Accounts list to export and remove the fakes. Guest checkout is never affected.

**Watch mode first**

It installs in Watch mode: it records what it would refuse and refuses nothing. Let it watch for a few days, look at the Activity tab, whitelist anything that shouldn't be there, then switch to Enforce.

**Works with**

- **AbuseIPDB** (Zen Cart 2.2.2 and later): turn on its Defer to External Triage setting, and AbuseIPDB skips its lookups for visitors Bot Triage has already handled. Bot Triage can also report confirmed abusers back to AbuseIPDB; that's off unless you switch it on.
- **Cloudflare Turnstile** (free): with its keys set, a visitor who crosses a limit gets Cloudflare's human check instead of a refusal, so people sharing one address (phones, offices, privacy relays) can carry on.
- **Fraud Screen:** keep it for card testing at checkout. Bot Triage doesn't look at payments.

**What it doesn't change**

No core file, no template file and no `.htaccess` is edited. Uninstall removes everything it added.

**Things to know**

On Zen Cart 2.3 and 3.0 behind Cloudflare, also list Cloudflare's addresses in `TRUSTED_PROXIES` in `includes/configure.php`, so Zen Cart's own records show the real address. Bot Triage's Status tab tells you if that's missing.

Tested end to end in a 2.2.2 store and a 3.0.0 store: install, watch, enforce, the lists, the cart limit, a refused signup, every admin tab and a clean uninstall.

Questions, reports and suggestions are welcome here.

---

## Reply for "Bots with Fake carts" (thread 207233)

Draft; John posts it, after the support thread exists, with that thread's link in place of the placeholder.

For anyone still fighting this: we've put what worked for us into a free plugin, **Bot Triage**. It refuses floods before Zen Cart starts a session, lets verified search engines through, guards the cart, and stops bogus signups from hosting and VPN networks. It works with AbuseIPDB and Cloudflare Turnstile, and installs in a watch-only mode so you can see what it would catch before it refuses anything.

Zen Cart 1.5.8 through 3.0.0. Support thread: (permalink)
