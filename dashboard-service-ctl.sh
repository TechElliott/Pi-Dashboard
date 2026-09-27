#!/bin/bash
# dashboard-service-ctl.sh
#
# Restricted wrapper so the dashboard's web server user can start/stop/
# restart systemd services via sudo WITHOUT being granted broad systemctl
# access. Install to /usr/local/bin/ and grant NOPASSWD sudo on this exact
# script path only (see README.md) — which service is actually allowed to
# be touched is decided by the PHP app (service_settings table), not by
# this script; this script's only job is to stop shell injection and
# reject anything that isn't a plain start/stop/restart of a *.service unit.
set -euo pipefail

ACTION="${1:-}"
SERVICE="${2:-}"

case "$ACTION" in
    start|stop|restart) ;;
    *)
        echo "Invalid action: $ACTION" >&2
        exit 1
        ;;
esac

# Must be a well-formed unit name ending in .service — no spaces, no shell
# metacharacters, no path separators.
if [[ ! "$SERVICE" =~ ^[a-zA-Z0-9:_.@-]+\.service$ ]]; then
    echo "Invalid service name: $SERVICE" >&2
    exit 1
fi

exec /bin/systemctl "$ACTION" "$SERVICE"
