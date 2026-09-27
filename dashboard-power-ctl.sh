#!/bin/bash
# dashboard-power-ctl.sh
#
# Restricted wrapper so the dashboard's web server user can reboot or power
# off the machine via sudo WITHOUT being granted broad systemctl access.
# Install to /usr/local/bin/ and grant NOPASSWD sudo on this exact script
# path only (see README.md). Accepts exactly one argument: "reboot" or
# "poweroff" — anything else is rejected.
set -euo pipefail

ACTION="${1:-}"

case "$ACTION" in
    reboot|poweroff) ;;
    *)
        echo "Invalid action: $ACTION" >&2
        exit 1
        ;;
esac

exec /bin/systemctl "$ACTION"
