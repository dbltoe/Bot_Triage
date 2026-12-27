# Customizing Bot Triage

## Changing What Visitors Read

Bot Triage's visitor-facing wording is in `zc_plugins/BotTriage/v1.1.9/catalog/includes/languages/english/extra_definitions/lang.bot_triage.php`. Don't edit that file: an upgrade replaces it. Instead, define the ones you want to change in a file of your own that Zen Cart loads early, for example `includes/extra_configures/bot_triage_wording.php`:

```
<?php
define('BOT_TRIAGE_REFUSED_TEXT', 'Easy there! Please wait a few minutes and try again.');
define('BOT_TRIAGE_SIGNUP_REFUSED', 'Please turn off your VPN to create an account, or call us on 555-0100.');
```

Your wording wins on every page, including the refused and human-check pages that Bot Triage sends before the rest of Zen Cart loads. The file sits outside the plugin, so upgrades leave it alone.

| Constant | Shown |
|---|---|
| BOT_TRIAGE_REFUSED_TITLE | Title of the "Too Many Requests" page |
| BOT_TRIAGE_REFUSED_TEXT | Text of the "Too Many Requests" page |
| BOT_TRIAGE_CHALLENGE_TITLE | Title of the human-check page |
| BOT_TRIAGE_CHALLENGE_TEXT | Text of the human-check page |
| BOT_TRIAGE_CHALLENGE_BUTTON | The human-check page's button |
| BOT_TRIAGE_CART_LIMIT_LOGIN | On the login page, when a guest reaches the cart limit (`%s` is the limit) |
| BOT_TRIAGE_SIGNUP_REFUSED | On the create-account form, for a hosting or VPN network |
| BOT_TRIAGE_SIGNUP_TOO_MANY | On the create-account form, over a daily signup cap |
| BOT_TRIAGE_SIGNUP_RELOAD | On the create-account form, when it was sent without being loaded first, or too soon after (Signup Form Seconds) |
| BOT_TRIAGE_SIGNUP_BLOCKED | On the create-account form, from a country or network you've blocked |
| BOT_TRIAGE_MESSAGE_TOO_MANY | On the Contact Us and Ask a Question forms, over a daily message limit |
| BOT_TRIAGE_NOT_AVAILABLE_TITLE | Title of the "Not Available" page (a country or network blocked on the whole storefront) |
| BOT_TRIAGE_NOT_AVAILABLE_TEXT | Text of the "Not Available" page |

Bot Triage ships English only. A store in another language can define all thirteen the same way.

## The Refused and Human-Check Pages

These are deliberately small, plain pages with no template, no session and no database work beyond the check itself. That's what keeps a refused bot cheap. Their look isn't meant to be themed.

## Running Alongside Your Own Blocks

Bot Triage doesn't mind other blocks in front of it. Addresses refused by `.htaccess` (including the lines AbuseIPDB writes there) or by Cloudflare rules never reach it, so they simply don't show up in its Activity tab. AbuseIPDB's own page check runs later than Bot Triage, while the page is being built, so Bot Triage sees those visitors first; with Defer to External Triage on, AbuseIPDB then skips the ones Bot Triage has already handled.
