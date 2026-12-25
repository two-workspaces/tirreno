#!/bin/bash
# Railway start script for tirreno: checks the variables, prepares the volume and the database,
# then runs Apache and tirreno's scheduled jobs. When something has to be fixed first, the
# domain shows a page that says what.
set -u
log() { echo "railway: $*" >&2; }
is_number() { case "$1" in '' | *[!0-9]*) return 1 ;; *) return 0 ;; esac; }
app=/var/www/html
kit=/opt/railway

# Railway's image unpacking can bring back files a later layer deleted: tirreno's installer, and
# the Apache module that doesn't go together with PHP (seen on 2026-12-25).
rm -rf "$app/install" /etc/cron.d/tirreno-cron
rm -f /etc/apache2/mods-enabled/mpm_event.* /etc/apache2/mods-enabled/mpm_worker.*

is_number "${PORT:-}" || export PORT=8080
# An empty variable means "not set".
for name in ADMIN_EMAIL ADMIN_PASSWORD ALLOW_EMAIL_PHONE CRON_MINUTES DATABASE_URL DEBUG ENRICHMENT_API \
	LEAKY_BUCKET_RPS LEAKY_BUCKET_WINDOW LOG_TO_STDOUT LOGBOOK_LIMIT PEPPER PHP_MEMORY_LIMIT RULES_PRESET SITE WORKERS; do
	[ -n "${!name:-}" ] || unset "$name"
done
export PHP_MEMORY_LIMIT=${PHP_MEMORY_LIMIT:-256M} FORCE_HTTPS=${FORCE_HTTPS:-true}
as_app() { setpriv --reuid=www-data --regid=www-data --init-groups env HOME=/tmp "$@"; }

# Memory this service may use, in MB. A replica runs either as a container, where the cgroup
# holds the limit, or as a small VM that boots with about half its limit and whose cgroup file
# is missing on some boots (measured on 2026-11-29). So: the cgroup limit when there is one,
# otherwise the RAM of the machine, with anything under 900 MB counted as the smallest size,
# because it can be a 0.5 GB or a 1 GB service.
limit=$(cat /sys/fs/cgroup/memory.max 2>/dev/null || echo max)
is_number "$limit" && cgroup=$((limit / 1048576)) || cgroup=0
ram=$(awk '/^MemTotal:/ { print int($2 / 1024) }' /proc/meminfo)
if [ "$cgroup" -gt 0 ] && [ "$cgroup" -le $((ram * 3)) ]; then mem=$cgroup
elif [ "$ram" -lt 900 ]; then mem=476
else mem=$ram; fi
if ! is_number "${WORKERS:-}" || [ "$WORKERS" -lt 2 ]; then
	WORKERS=$(((mem - 100) / 30))
	[ "$WORKERS" -lt 5 ] && WORKERS=5
	[ "$WORKERS" -gt 40 ] && WORKERS=40
fi
export WORKERS
log "memory limit $mem MB (cgroup $cgroup, RAM $ram): up to $WORKERS requests at a time"

apache= jobs= sleeper=
stop() {
	trap '' TERM INT
	[ -n "$jobs" ] && kill -TERM "$jobs" 2>/dev/null
	# Apache finishes the open requests; the jobs finish the account they are on or are picked
	# up again at the next start.
	[ -n "$apache" ] && kill -WINCH "$apache" 2>/dev/null
	[ -n "$jobs" ] && wait "$jobs"
	[ -n "$apache" ] && wait "$apache"
	log "stopped"
	exit 0
}
trap stop TERM INT
pause() { sleep "$1" & sleeper=$!; wait "$sleeper"; }

serve() { # serve [options]: starts Apache without the values only the setup needs
	env -u ADMIN_PASSWORD apache2-foreground "$@" &
	apache=$!
}
shown=
notice() {
	[ "$shown" = "$1" ] && return
	log "$1"
	php "$kit/notice.php" "$1" > "$kit/notice/index.html"
	[ -n "$apache" ] || serve -D NOTICE
	shown=$1
}
hold() { # a variable has to change, which redeploys the service
	notice "$1"
	while :; do wait "$apache"; log "Apache ended"; sleep 2; serve -D NOTICE; done
}

# ---- variables
[ -n "${DATABASE_URL:-}" ] || hold "DATABASE_URL is empty. Set it to \${{Postgres.DATABASE_URL}}."
[[ $DATABASE_URL =~ ^postgres(ql)?://[^:@/]+:[^:@/]+@[^:@/]+(:[0-9]+)?/[^/?]+$ ]] ||
	hold "DATABASE_URL is not a complete Postgres address. It has to look like postgresql://user:password@host:5432/database, with a password of letters and digits. For the Postgres in this project it is \${{Postgres.DATABASE_URL}}."
[ "${#PEPPER}" -ge 32 ] 2>/dev/null || hold "PEPPER needs at least 32 characters. If tirreno ran before, put the old value back: it is part of every stored password."
[ -n "${ADMIN_PASSWORD:-}" ] && [ "${#ADMIN_PASSWORD}" -ge 12 ] || hold "ADMIN_PASSWORD needs at least 12 characters."
[[ ${ADMIN_EMAIL:-} =~ ^[a-zA-Z0-9.!#%\&\'*+/=?^_\`{|}~-]+@[a-zA-Z0-9-]+(\.[a-zA-Z0-9-]+)+$ ]] ||
	hold "ADMIN_EMAIL has to be an email address, for example you@example.com. You sign in with it."
SITE=$(echo "${SITE:-${RAILWAY_PUBLIC_DOMAIN:-}}" | tr -d ' ' | tr ',' '\n' | sed -E 's#^https?://##; s#/.*$##' | grep . | paste -sd, -)
[[ $SITE =~ ^[a-zA-Z0-9.-]+(:[0-9]+)?(,[a-zA-Z0-9.-]+(:[0-9]+)?)*$ ]] ||
	hold "SITE has to be the domain people open tirreno on, for example \${{RAILWAY_PUBLIC_DOMAIN}} or tirreno.example.com. If the service has no domain yet, add one under Settings, Networking."
export SITE
case "${CRON_MINUTES:=5}" in 1 | 2 | 5 | 10) ;; *) hold "CRON_MINUTES has to be 1, 2, 5 or 10." ;; esac

# ---- files
[ -n "${RAILWAY_ENVIRONMENT_ID:-}" ] && [ -z "${RAILWAY_VOLUME_MOUNT_PATH:-}" ] &&
	log "no volume at $app/assets: custom rules, pages, lists and log files are lost on a redeploy. Events and accounts are in Postgres."
# The volume is mounted over assets/. What tirreno ships there is brought up to date; files you
# added stay, and so do the shipped ones you changed (the lists), except in rules/core.
sums=$app/assets/.shipped
[ -f "$sums" ] || : > "$sums"
rm -rf "$app/assets/rules/core"
kept=0
while read -r sum file; do
	new=$kit/assets/$file old=$app/assets/$file
	if [ -f "$old" ]; then
		now=$(sha256sum "$old" | cut -d' ' -f1)
		[ "$now" = "$sum" ] && continue
		grep -qF "$now  $file" "$sums" || { kept=$((kept + 1)); continue; }
	fi
	mkdir -p "${old%/*}" && cp "$new" "$old"
done < "$kit/assets.sums"
cp "$kit/assets.sums" "$sums"
[ "$kept" -gt 0 ] && log "$kept shipped file(s) in assets/ were changed by you and stay as they are"
mkdir -p "$app/assets/logs" "$app/assets/rules/custom" "$app/assets/pages/views"
chown -R www-data:www-data "$app/assets" "$app/tmp"

# ---- database
tries=0
while :; do
	message=$(as_app php "$kit/setup.php" 3>&1 1>&2)
	code=$?
	[ "$code" = 0 ] && break
	tries=$((tries + 1))
	case "$code" in
	2) notice "$message" ;;
	3) [ "$tries" -lt 40 ] || notice "Postgres can't be reached at the address in DATABASE_URL. Check that the Postgres service is running. tirreno starts by itself as soon as it answers." ;;
	*) [ "$tries" -lt 5 ] || notice "The database couldn't be prepared. The deploy logs of this service say why. It is tried again every few seconds." ;;
	esac
	pause 3
done
if [ -n "$apache" ]; then # the page is no longer needed
	kill -TERM "$apache"; wait "$apache"; apache=
fi

# ---- run
jobs_loop() {
	unset ADMIN_PASSWORD
	child=
	trap 'trap "" TERM; [ -n "$child" ] && { kill -TERM "$child"; wait "$child"; }; exit 0' TERM
	while :; do
		# At minutes 0, 5, 10, …: the hourly jobs are due when the minute is 0 to 10.
		now=$(date +%s)
		sleep $((CRON_MINUTES * 60 - now % (CRON_MINUTES * 60))) & child=$!; wait "$child"
		as_app php "$app/index.php" /cron > /dev/null & child=$!
		wait "$child" || {
			log "the scheduled jobs ended with code $?; what they left open goes back in the queue"
			as_app env ADMIN_PASSWORD= php "$kit/setup.php" queues 3>&2 & child=$!; wait "$child"
		}
		child=
		find "$app/tmp" -name 'sign-in-*.txt' -mmin +15 -delete
		for file in "$app"/assets/logs/*.log; do
			[ -f "$file" ] && [ "$(stat -c %s "$file")" -gt 20000000 ] && mv "$file" "$file.1"
		done
	done
}
serve
jobs_loop & jobs=$!
log "tirreno is starting on port $PORT for $SITE; jobs run every $CRON_MINUTES minute(s)"
wait "$apache"
log "Apache ended with code $?"
kill -TERM "$jobs"
exit 1
