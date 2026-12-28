#!/bin/sh
# Runs FreeRADIUS, and starts it again when PHPNuxBill's NAS list changes: FreeRADIUS reads its clients (the routers and
# their secrets) from the nas table only when it starts.
export MYSQL_PWD="$DB_PASS"

# the secret goes into the form data the rest module posts as it is: a character such as & or % would change what radius.php reads
case "${RADIUS_REST_SECRET:-}" in
    *[!A-Za-z0-9]*)
        echo "RADIUS_REST_SECRET may hold letters and digits only: set one like that in .env and in Settings > FreeRadius." >&2
        exit 1
        ;;
esac
sql() { mysql -h "$DB_HOST" -P "$DB_PORT" -u "$DB_USER" -N -B "$DB_NAME" -e "$1" 2>/dev/null; }
say() { echo "$(date '+%Y-%m-%d %H:%M:%S') $*"; }

until sql "SELECT 1 FROM nas LIMIT 1" >/dev/null && sql "SELECT 1 FROM radcheck LIMIT 1" >/dev/null; do
    say "Waiting for PHPNuxBill's RADIUS tables (install PHPNuxBill with RADIUS, or turn RADIUS on in its settings)"
    sleep 15
done

# Where to listen: RADIUS_LISTEN lists addresses (space or comma separated), or * for all of them, for example only the
# server's VPN address. (This does not let it share ports 1812 and 1813 with another FreeRADIUS on the same server: one
# that listens on all addresses holds the port on every address.)
listen_file=/etc/freeradius/sites-enabled/listen
: > "$listen_file"
set -f # "*" is an address here, not a file pattern
# IPv4 only: a session's router is stored by its IPv4 address (radacct.nasipaddress and the NAS list hold IPv4 addresses, the
# accounting queries write Packet-Src-IP-Address), and "*" listens on every IPv4 address
for ip in $(echo "${RADIUS_LISTEN:-*}" | tr ',' ' '); do
    case "$ip" in
        *:*)
            echo "RADIUS_LISTEN lists IPv4 addresses only (or *): $ip is not one." >&2
            exit 1
            ;;
    esac
    for type in auth acct; do
        printf 'listen {\n\ttype = %s\n\tipaddr = %s\n\tport = 0\n\tvirtual_server = default\n}\n' "$type" "$ip" >> "$listen_file"
    done
done
set +f
say "Listening on ${RADIUS_LISTEN:-*} (ports 1812 and 1813)"

pid=""
stop() {
    [ -n "$pid" ] && kill -TERM "$pid" 2>/dev/null && wait "$pid"
    exit 0
}
trap stop TERM INT

nas_sum() { sql "CHECKSUM TABLE nas" | awk '{print $2}'; }

# PHPNuxBill writes an account's expiry (Expiration) as a time with no zone, in its own time zone (Settings > Localisation), and
# FreeRADIUS reads it in the zone it runs in: it runs in PHPNuxBill's, and starts again when that is changed. TZ (.env) is used
# when PHPNuxBill has none, or one this image does not know; when the database cannot be read, the zone stays as it is
tz_env=${TZ:-UTC}
tz=$tz_env
zone() {
    z=$(sql "SELECT value FROM tbl_appconfig WHERE setting = 'timezone' LIMIT 1") || { echo "$tz"; return; }
    case "$z" in
        '' | *[!A-Za-z0-9_+/-]*) z="" ;;
    esac
    if [ -n "$z" ] && [ -f "/usr/share/zoneinfo/$z" ]; then echo "$z"; else echo "$tz_env"; fi
}

start() {
    TZ=$tz freeradius -f "$@" &
    pid=$!
}

sum=$(nas_sum)
tz=$(zone)
start "$@"
say "FreeRADIUS started with $(sql 'SELECT COUNT(*) FROM nas') NAS, in the time zone $tz"
while :; do
    sleep 20 &
    wait $!
    if ! kill -0 "$pid" 2>/dev/null; then
        wait "$pid"
        code=$?
        say "FreeRADIUS stopped (exit $code)"
        exit "$code"
    fi
    now=$(nas_sum)
    now_tz=$(zone)
    if { [ -n "$now" ] && [ "$now" != "$sum" ]; } || [ "$now_tz" != "$tz" ]; then
        if [ "$now_tz" != "$tz" ]; then
            say "PHPNuxBill's time zone is now $now_tz: restarting FreeRADIUS in it"
        else
            say "The NAS list changed: restarting FreeRADIUS to load it"
        fi
        kill -TERM "$pid"
        wait "$pid"
        [ -n "$now" ] && sum=$now
        tz=$now_tz
        start "$@"
    fi
done
