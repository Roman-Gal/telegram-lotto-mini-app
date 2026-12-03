# Telegram Lotto Mini App

A Telegram Mini App built with Symfony 7.4 LTS, Twig and PHP 8.2+. It adapts the six-of-49 simulator from [java-lotto-simulator](https://github.com/Roman-Gal/java-lotto-simulator).

**Live:** open [@Lotto_6_numberes_bot](https://t.me/Lotto_6_numberes_bot) in Telegram and press **Відкрити Lotto** in its chat menu, or send `/start` for the launch button. The HTTPS application is hosted at [lotto.rh-additional.usermd.net](https://lotto.rh-additional.usermd.net/). A regular browser displays the launch screen; the personal cabinet requires Telegram launch authorization.

Choose six numbers, simulate independent draws until an exact match, and keep the results in your personal history. Everyone with a Telegram account can enter. Signed Telegram launch data is checked on the server, and every account has its own runs. The code repository can remain private while the deployed application is open to all Telegram users.

## Features

- A Ukrainian interface with an accessible 1–49 number picker and random tickets.
- Server-generated independent draws, with a maximum of 25,000 draws per HTTP request and an additional elapsed-time budget.
- Pause, resume, best match, match distribution and ten further draws after a full match.
- Optional server background mode and private Telegram completion messages after explicit opt-in.
- SQLite persistence and the 30 most recent runs for the signed-in account.
- Versioned batch requests that safely recover from uncertain network outcomes without executing the same batch twice.
- Server-side Telegram HMAC and launch-age checks, per-user API limits, and a secret-authenticated webhook.
- Mobile layout, Telegram theme support and reduced-motion support.

Each six-number combination has a 1 in 13,983,816 chance in each independent draw. Simulations can take millions of draws; a full match is not guaranteed within any fixed number of draws. Foreground mode advances while its view is active. Optional background mode is processed by a scheduled server worker and persists after closing the view. Background processing is live on myDevil as of 3 December 2026. See [background processing and deployment](docs/background-simulations.md) and [the scheduled-worker validation](docs/deployment-validation-2026-12-03.md).

## Local setup

Requirements: 64-bit PHP 8.2+, Composer 2, `pdo_sqlite`, `ctype`, `iconv`, `mbstring`, DOM/XML and standard PHP extensions.

```sh
composer install
```

Create `.env.local` with a random `APP_SECRET` and the Telegram bot token. Never place the token in JavaScript, source control, logs or command arguments. Keep `APP_DEBUG=0` with a real bot token.

For an isolated local preview, create a git-ignored `.env.dev.local` containing:

```dotenv
LOTTO_DEMO=1
```

```sh
php bin/console cache:clear
php -S 127.0.0.1:8094 -t public router.php
```

Open [the local preview](http://127.0.0.1:8094). The demo account works only with `APP_ENV=dev` and a direct loopback connection. Production ignores the demo flag. Do not use the PHP development server for hosting.

## Checks

```sh
composer validate --strict
composer test
php bin/console lint:container
php bin/console lint:twig templates
node --check public/app.js
```

The test suite covers signatures, modified launch data, expiry, optional access restrictions, account isolation, batch retries, per-user limits and deterministic winning/missing draws. GitHub Actions repeats the checks with PHP 8.2 and PHP 8.4. The frontend uses plain JavaScript and CSS without a build step; Node.js is needed only for the optional JavaScript syntax check.

## How users find it in Telegram

The bot is [@Lotto_6_numberes_bot](https://t.me/Lotto_6_numberes_bot). Its chat menu and webhook are configured. Users can press the menu button or receive an Open Lotto button by sending `/start`. The app opens as a web view inside Telegram.

The bot's Main Mini App is configured: users can also open its profile launch button or [the direct app link](https://t.me/Lotto_6_numberes_bot?startapp), including from a group. The bot can be found by username and its link can be shared. There is no automatic Mini App Store listing. All verified accounts can enter; their histories remain separate. A normal browser visit shows the launch screen without access to personal records.

See [the initial deployment record](docs/deployment-validation-2026-11-30.md) and [the background release validation](docs/deployment-validation-2026-12-03.md) for verified releases and the scope of their checks.

## Hosting and configuration

See [myDevil deployment](docs/mydevil-deployment.md). Only `public/` is exposed. PHP handles the application and webhook on demand. Optional background runs use the bounded [cron worker](docs/background-simulations.md); no always-running bot process is required.

| Variable | Purpose |
| --- | --- |
| `APP_ENV` | `prod` on the host, `dev` locally |
| `APP_DEBUG` | Keep `0` with production secrets |
| `APP_SECRET` | Random private application secret |
| `APP_URL` | HTTPS origin of the deployed Mini App |
| `TELEGRAM_BOT_TOKEN` | Private bot credential, server only |
| `TELEGRAM_WEBHOOK_SECRET` | Independent random secret for Telegram webhook requests |
| `TELEGRAM_ALLOWED_IDS` | Empty for public access; optional comma-separated account IDs |
| `LOTTO_DEMO` | Loopback-only development preview; ineffective in production |

The SQLite database and its WAL files are in `var/`; preserve them during updates and use an online SQLite backup. Never commit `.env.local`, local demo settings, database files, deployment keys or bot tokens.
