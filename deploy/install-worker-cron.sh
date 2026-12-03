#!/bin/sh
# Run on the authorized Lotto host, after installing and validating the new release.
set -eu
app=/usr/home/RH-additional/apps/telegram-lotto-mini-app
test "$(id -un)" = RH-additional
test -f "$app/current/bin/console"
test -d "$app/shared/var"
test -x /usr/local/devil/php84/bin/php
umask 077
stamp=$(date +%Y%m%d-%H%M%S)
before="$app/shared/var/crontab-before-background-$stamp.txt"
errors="$app/shared/var/crontab-read-errors-$stamp.txt"
candidate="$app/shared/var/crontab-background-$stamp.txt"
recheck="$app/shared/var/crontab-recheck-$stamp.txt"
if crontab -l > "$before" 2> "$errors"; then
    :
elif grep -qi 'no crontab' "$errors"; then
    : > "$before"
else
    printf '%s\n' 'Cannot read the existing crontab; nothing changed.' >&2
    exit 1
fi
if grep -Fq "$app/current/bin/console app:lotto:work" "$before"; then
    printf '%s\n' 'A Lotto worker schedule already exists; inspect it before changing.'
    exit 0
fi
cat "$before" > "$candidate"
printf '\n%s\n' '# Lotto background simulation: bounded runtime, own shared lock, own log.' >> "$candidate"
printf '%s\n' '* * * * * /usr/bin/nice -n 10 /usr/local/devil/php84/bin/php /usr/home/RH-additional/apps/telegram-lotto-mini-app/current/bin/console app:lotto:work --env=prod --no-debug --seconds=45 --compute-seconds=5 >> /usr/home/RH-additional/apps/telegram-lotto-mini-app/shared/var/background-worker.log 2>&1' >> "$candidate"
if crontab -l > "$recheck" 2> "$errors"; then
    :
elif grep -qi 'no crontab' "$errors"; then
    : > "$recheck"
else
    exit 1
fi
if ! cmp -s "$before" "$recheck"; then
    printf '%s\n' 'The crontab changed during preparation; nothing installed.' >&2
    exit 1
fi
# FreeBSD crontab can truncate a long filename argument; stdin avoids that limit.
crontab - < "$candidate"
printf '%s\n' 'Added the Lotto-only worker entry; the prior crontab is preserved in the private Lotto var directory.'
