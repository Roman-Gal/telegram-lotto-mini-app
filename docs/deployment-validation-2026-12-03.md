# Background release validation — 3 December 2026

Background simulations and optional private completion messages are live at [Lotto](https://lotto.rh-additional.usermd.net/), opened through [@Lotto_6_numberes_bot](https://t.me/Lotto_6_numberes_bot?startapp).

## Release and data protection

- Installed runtime source: `44f414a`, PHP 8.4.28. Source and cron fixes were committed with `roman.halaiko@gmail.com` and pushed to the personal GitHub repository.
- Only Lotto's `current` symlink was switched, to `/usr/home/RH-additional/apps/telegram-lotto-mini-app/releases/44f414a`. Previous releases remain intact.
- The existing shared environment and SQLite database were retained. New queue tables are additive; legacy simulations stay in foreground mode.
- An online SQLite backup was created before activation at `shared/backups/before-background-20261203-160520.sqlite`. Its integrity and restoration into a separate probe database were checked.
- Compiled caches are isolated by release directory, preventing staging from replacing the active release's compiled container.
- No other website configuration was changed. The previous website returned HTTP 200 after redirecting to `/login` before and after deployment; this is an availability check, not a full regression test of its features.

## Worker schedule

The dedicated worker runs every minute with a 45-second invocation budget, a five-second simulation budget, low process priority and a shared lock. It writes only to Lotto's own database and log. It does not need a permanent process.

The installer saved the old crontab, checked it again before installation and appended one Lotto entry. The final crontab retained the complete original byte prefix and contained exactly one `app:lotto:work` entry. The original snapshot is `shared/var/crontab-preflight-background-20261203.txt`, SHA-256 `9898fb7c1531bda848fcacaecf627fa1085786e9005953e5f7688dcbd32ddac2`.

FreeBSD's `crontab` truncated the initial long filename argument, so that attempt installed nothing. The committed installer now uses its documented standard-input interface, `crontab - < "$candidate"`; installation and preservation checks then passed.

## Verification

- PHPUnit: **33 tests, 712 assertions**. Composer validation, Symfony container/Twig validation and JavaScript syntax checks passed. GitHub Actions passed for runtime source `44f414a` on PHP 8.2 and PHP 8.4.
- Production dependency installation, platform checks, production cache warmup, container/Twig validation and shell syntax checks passed on myDevil.
- The deployed API passed the existing 17 HTTP checks, including signed account isolation and foreground simulation compatibility.
- A notification-disabled synthetic background run advanced **25,000 draws** through the real CLI. Pause/resume/stop worked; direct client advancement was rejected with HTTP 409.
- A second synthetic run started at zero and advanced **450,000 draws through an actual cron invocation**, without a client advancing it. It was then stopped.
- Only the four reserved synthetic deployment accounts were removed from the queue, notification, run and rate-limit tables. Real run counts were preserved; SQLite integrity remained `ok`.
- The live page includes both background and notification controls. HTML, JavaScript and CSS returned HTTP 200; anonymous cabinet access returned HTTP 401.
- The bot's app menu and webhook URLs remained correct. Telegram reported no pending updates or webhook error.
- The dedicated temporary deployment SSH key was removed from `authorized_keys`, preserving all other entries. A new connection with that key was rejected; its local private/public files were then deleted.

Notification behavior, retries, blocked-bot errors and delivery leases were tested with mocks. No real user's completion message was generated for deployment testing, and this record does not claim a Telegram-client device test. A real opted-in run sends a private message only after finding a full match; its waiting time is random. The result remains in the cabinet if delivery fails. See [background processing](background-simulations.md) for retry and duplicate-delivery limits.
