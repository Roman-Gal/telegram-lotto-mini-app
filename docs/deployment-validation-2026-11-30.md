# Deployment validation — 30 November 2026

The Symfony Mini App frontend and backend are live at **https://lotto.rh-additional.usermd.net/**. In Telegram, open **@Lotto_6_numberes_bot** and use its **Відкрити Lotto** chat menu button or `/start` launch button.

## Release and isolation

- Installed application source: `21c33f3`; PHP 8.4.28 on myDevil.
- Dedicated PHP website: `lotto.rh-additional.usermd.net`, with a valid HTTPS certificate and HTTP-to-HTTPS redirect.
- Dedicated application tree: `/usr/home/RH-additional/apps/telegram-lotto-mini-app`.
- Only the release's `public/` is exposed. Production secrets and SQLite data are under its private `shared/` directory.
- PHP filesystem access was configured only for the new Lotto website. Existing website configurations, databases, source releases and bot services were not modified.
- The existing `https://rh-additional.usermd.net/` returned HTTP 200 after redirecting to `/login`, both before Lotto activation and after final cleanup. This is an availability check of the existing site, not an exhaustive regression test of every existing feature.

## Checks

The local suite passed: **19 tests, 649 assertions**, Symfony container/Twig validation, Composer validation and JavaScript syntax validation. GitHub Actions passed on PHP 8.2 and PHP 8.4 for the installed source. Production dependency installation, platform requirements, Symfony cache warmup and configuration checks also passed on myDevil.

The deployed application passed **17 HTTP checks**:

| Check | Result |
| --- | --- |
| Landing page, JavaScript and CSS | HTTP 200 over verified HTTPS |
| Cabinet without Telegram authorization | HTTP 401 |
| `.env.local`, `composer.json`, SQLite and vendor source paths | HTTP 404 |
| Webhook without its secret header | HTTP 403 |
| Webhook with its secret header and an empty update | HTTP 200 |
| Correctly signed test account | Cabinet loads; ticket creation returns HTTP 201 |
| Simulation batch | 25,000 independent draws, with consistent match counts |
| Retry of an already completed batch version | Returns existing progress without repeating the work |
| Second signed test account | Cannot see or modify the first account's run |
| Stop simulation | Run is saved as stopped |

HTTP authentication checks used synthetic accounts signed with the application's bot credential; they verify server behavior and account isolation. They do not represent a manual launch from a real user's Telegram client. The interface's number selection, simulation, pause, reload/resume and history were separately tested in the local browser, including a mobile-width view.

## Telegram and cleanup

- Telegram reports a `web_app` menu button labeled **Відкрити Lotto** pointing at the live HTTPS URL.
- The configured webhook points at `/telegram/webhook`; Telegram reported **zero pending updates and no webhook delivery error**.
- Public access is enabled for every verified Telegram account. Each account has its own history.
- A profile Launch App button and `?startapp` link require optional Main Mini App configuration in @BotFather. Launching from the configured chat menu does not require it.
- The two synthetic accounts' records were removed from the Lotto database after validation.
- The dedicated temporary Lotto SSH key was removed from `authorized_keys`, preserving all other entries. A subsequent login attempt using that key was rejected, confirming revocation. HTTP availability remained healthy afterward.
- Bot tokens and production secrets are excluded from Git and were not included in the source archive.
