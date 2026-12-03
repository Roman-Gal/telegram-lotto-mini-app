# Background simulations and completion messages

## User flow

Select six numbers and enable **Продовжувати у фоні на сервері**. Optionally select **Написати мені в Telegram після повного збігу**. Telegram asks for permission to receive bot messages; declining leaves the choice of running without notifications. Start the run, then close Telegram if desired.

The background worker picks up the run on its next scheduled invocation, normally within a minute. A full six-number match still has a random waiting time. The app polls saved progress while visible. Pause/resume and Stop update the server state. Stopping does not send a completion message. A completed run is retained even if its message cannot be delivered.

The completion message is sent privately to the run's verified owner and links to that result via the bot's Main Mini App. The linked API checks record ownership again. Group chats remain silent.

Foreground mode remains the default. Old runs without a mode are treated as foreground runs and are never silently enqueued. A paused background run occupies the account's unfinished-run slot until resumed or stopped.

## Processing and storage

The existing SQLite database gets two additive tables: `background_jobs` and `notifications`. No existing records are removed or converted. Jobs rotate between accounts. Computation occurs outside the database write transaction; the saved version is checked before committing. A simultaneous pause or stop prevents an obsolete worker result from overwriting the user's action.

A win and its optional notification event are committed together. One unique notification row is created per run. Delivery claims use an expiring lease token; stale claims cannot acknowledge a newer attempt. Temporary errors retry with backoff and Telegram `retry_after`; permanent errors such as a blocked bot finish as failed. There are at most five delivery attempts. The result remains available in the cabinet.

Telegram does not provide an idempotency key for `sendMessage`. If Telegram accepts a message but the response is lost, or the worker dies before recording its acknowledgement, a later retry can send a duplicate. The implementation prevents duplicate queue events and concurrent delivery, but does not claim exactly-once network delivery.

## Worker

```sh
php84 bin/console app:lotto:work --env=prod --no-debug --seconds=45 --compute-seconds=5
```

Each invocation is bounded by a wall-clock budget and a separate simulation-processing budget, with at most 25,000 draws per batch and a small delay between batches. The same shared `var/background-worker.lock` is used across releases; a second worker exits without doing work. Network delivery has its own HTTP timeout. No permanent daemon is needed.

Use `--once` for one batch and at most one delivery. For a live smoke test, create a synthetic account with notifications disabled. Do not generate a real user's notification just to verify deployment.

## myDevil deployment

1. Verify the current release and the existing site's availability. Use a new isolated release directory under the existing Lotto application tree.
2. Before loading the new code against production, take an online SQLite backup into the private Lotto backup directory; include a tested restore/rollback path. Preserve the existing shared environment and database. Do not upload a development database or replace production secrets.
3. Install production dependencies, attach the same shared `.env.local` and `var/`, and validate the Symfony container, Twig and command registration. Compiled cache paths are namespaced by the release directory, so preparing one release does not overwrite the running release's container. Switch only Lotto's `current` symlink.
4. Run `sh deploy/install-worker-cron.sh` from the new release on the authorized host. It saves the existing crontab, checks that it has not changed during preparation and appends only the Lotto worker entry. It does not replace other jobs with a new unrelated crontab.
5. Verify the appended entry, advance a synthetic background run using the real command, check its persisted progress, stop it and remove only that synthetic data. Check anonymous access, per-account authorization and the existing site's availability again.
6. Observe one scheduled invocation before calling the background feature live. Notification delivery tests use mocks unless the user explicitly opts into a real test message.
7. Revoke the temporary deployment key after all checks.

If rollback is needed, remove only the Lotto worker entry first, then switch Lotto's release pointer back. The two additive tables can remain; do not overwrite the database with an old backup if new real-user writes have occurred.

## Verification

Tests cover server-only advancement, legacy compatibility, persistence across database reopen, fair scheduling, pauses racing with winning computation, opted-out notifications, blocked delivery, rate-limit retries, expired/exhausted leases, a second worker lock and API account isolation.

The background feature must not be described as deployed until both the application release and its cron entry are verified on the host. A source push alone does not activate server processing.

References: [Telegram write permission](https://core.telegram.org/bots/webapps#initializing-mini-apps), [Telegram response parameters](https://core.telegram.org/bots/api#responseparameters).
