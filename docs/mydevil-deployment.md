# Deploying Lotto on myDevil

Use a dedicated PHP website/subdomain. This project does not need Docker, Node.js in production or a permanently running bot process. PHP handles Telegram webhook calls and short simulation requests on demand. Foreground simulations advance while the view is active; optional background simulations use a bounded, once-per-minute [cron worker](background-simulations.md).

## Runtime and storage

- Symfony 7.4 LTS, 64-bit PHP 8.2 or newer; this deployment uses PHP 8.4.
- Composer 2 and `ctype`, `iconv`, `pdo`, `pdo_sqlite`, `mbstring`, XML and the standard PHP extensions.
- One writable `var/` directory outside the document root. It contains `lotto.sqlite`, its WAL files and Symfony cache/logs. Preserve it during upgrades.
- The bot token and application secrets live in `.env.local` outside the document root. Set that file to mode `600`.
- Use HTTPS with a valid certificate. Expose **only** `public/`; never serve the application root.

Provider references: [PHP](https://pomoc.mydevil.net/PHP/), [Composer](https://pomoc.mydevil.net/Composer/), [websites](https://pomoc.mydevil.net/Strona_WWW/), [rewrite rules](https://pomoc.mydevil.net/htaccess/).

## Prepare an isolated website

1. In DevilWEB, add the selected subdomain as a PHP website and configure its DNS and SSL certificate. Verify the selected name resolves to this account before proceeding.
2. Choose PHP 8.4 for this website. If using the provider's `.htaccess` method, put `AddType application/x-httpd-php84 .php` in the **domain's** `.htaccess`.
3. Upload the source archive to a new private application directory such as `/usr/home/LOGIN/apps/telegram-lotto-mini-app`. Do not upload a Windows `vendor/` directory; install dependencies on the server.
4. Point the dedicated website's `public_html` at that application's `public/`, using a symlink if necessary. First verify `public_html` is empty and belongs to the new Lotto website. Preserve any existing contents instead of overwriting another website.
5. Verify `public/.htaccess` was transferred, so `/api/cabinet` and `/telegram/webhook` reach Symfony's front controller.

myDevil's default PHP `open_basedir` allows only the document root and standard system paths. A Symfony installation with its code outside `public/` also needs access to **its own application directory**. Configure that option only for the Lotto website, preserving the provider's standard paths. The deployed instance uses:

```sh
devil www options lotto.rh-additional.usermd.net php_openbasedir /usr/home/RH-additional/apps/telegram-lotto-mini-app:/usr/home/RH-additional/domains/lotto.rh-additional.usermd.net:/tmp:/usr/share:/usr/local/share:/dev
```

This is a per-website setting. Do not change account-wide PHP settings or another website's configuration. `open_basedir` does not publish the private application directory; the document root remains `public/`.

## Private configuration and installation

Copy `deploy/production.env.example` to `.env.local` and fill it on the server through the private deployment channel. Do not send the token as a command argument or put it in the archive. Generate independent secrets using `php84 -r 'echo bin2hex(random_bytes(32)), PHP_EOL;'`.

```sh
chmod 600 .env.local
mkdir -p var
chmod 700 var
php84 /usr/local/bin/composer install --no-dev --no-interaction --prefer-dist --optimize-autoloader
php84 /usr/local/bin/composer check-platform-reqs --no-dev
php84 bin/console cache:clear --env=prod --no-debug
php84 bin/console lint:container --env=prod --no-debug
php84 bin/console lint:twig templates --env=prod --no-debug
```

The account's verified Composer executable is `/usr/local/bin/composer`. Invoke it explicitly with `php84`; a `composer84` shortcut is not installed on this account.

If the host's web PHP process uses a different user, set the narrow group permissions required by that hosting configuration. Do not use `777`. Configure PHP to hide errors from HTTP responses and log them outside `public/`. Avoid generic HTTP-client debug/profiler logging in production: Telegram's API URLs contain the bot token.

## Verify before connecting Telegram

- `GET /` succeeds and offers the Telegram launch link when opened in a normal browser.
- `GET /api/cabinet` without signed Telegram data returns `401`.
- A webhook request without its secret header returns `403`.
- Requests for `/.env.local`, `/composer.json` and `/var/lotto.sqlite` must not expose files. Through Symfony they can return `404`; private-file bytes must never be served.
- Check HTTPS, the selected PHP version and SQLite write access.

Then configure the bot using private environment variables:

```sh
php84 bin/console app:telegram:setup --env=prod --no-debug
```

This sets the chat menu button, `/start` command and webhook with a random secret header. It does not publish the source code or put the app in a catalogue.

In **@BotFather**, select this bot and configure **Bot Settings → Configure Mini App / Main Mini App** with the same HTTPS URL. Labels may vary between Telegram versions. This adds the profile launch button and enables the main-app direct link `https://t.me/Lotto_6_numberes_bot?startapp`. The chat menu works independently of that profile configuration.

## Public access and private history

`TELEGRAM_ALLOWED_IDS=` is intentionally empty: every user with valid Telegram launch data may enter. Symfony verifies the HMAC signature and launch age, then uses the signed user ID for every database query. Opening the bot is public; one user's simulation records are not public to other users. A direct browser visit displays only the landing screen because it lacks Telegram authorization.

## Backups and upgrades

Back up SQLite through its online backup API (for example SQLite's `.backup`), rather than copying the database while WAL writes are active. Keep backups and `.env.local` outside `public/`. On an upgrade, preserve `var/lotto.sqlite` and any active WAL files together; replace application code and dependencies, then clear the production cache. Do not mix this application's database or credentials with other hosted projects.

## Deployment status

The application was deployed on 30 November 2026 at [lotto.rh-additional.usermd.net](https://lotto.rh-additional.usermd.net/) and connected to [@Lotto_6_numberes_bot](https://t.me/Lotto_6_numberes_bot). See the separate deployment validation record for the checks and their scope.

As of 3 December 2026, the installed runtime source release is `44f414a`, with `current` pointing to `apps/telegram-lotto-mini-app/releases/44f414a`. The initial `21c33f3` release remains available for rollback. The production environment and SQLite data are in the app's `shared/` directory; a later source release must preserve them. Compiled Symfony caches are separated by release directory within shared `var/`. The new site's initial provider landing directory was preserved as `public_html.initial-lotto-20261130`.

The chat menu, webhook and Main Mini App are configured. The Lotto worker schedule was installed with the previous crontab entries preserved byte-for-byte; an actual scheduled invocation advanced a synthetic run without an open client. See [the background release validation](deployment-validation-2026-12-03.md) for backup, isolation and verification details.
