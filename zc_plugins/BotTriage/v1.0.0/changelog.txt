# Changelog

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
