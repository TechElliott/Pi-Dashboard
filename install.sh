#!/usr/bin/env bash
# Installs Pi Dashboard on Debian / Raspberry Pi OS: packages, database, files, sudo rules, Apache config.
# Run from a clone of the repository:  sudo ./install.sh [--dir PATH] [--redirect] [--journal] [--yes]
set -Eeuo pipefail

DIR=/var/www/html/dashboard
DOCROOT=/var/www/html
DB_NAME=dashboard
DB_USER=dashboard
WEB_USER=www-data
REDIRECT=0
JOURNAL=0
ASSUME_YES=0

say()  { printf '\033[1m==>\033[0m %s\n' "$*"; }
warn() { printf '\033[33mnote:\033[0m %s\n' "$*" >&2; }
die()  { printf '\033[31merror:\033[0m %s\n' "$*" >&2; exit 1; }
trap 'die "failed on line $LINENO. Nothing is rolled back; fix the problem and re-run (it is safe to repeat)."' ERR

usage() {
    cat <<EOF
Usage: sudo ./install.sh [options]

  --dir PATH    install location (default: $DIR)
  --redirect    send visitors of $DOCROOT/ to the dashboard (skipped if that folder already has its
                own .htaccess or index page)
  --journal     let the web server read the systemd journal (for service logs in the Details popup)
  -y, --yes     don't ask for confirmation
  -h, --help    this text

Safe to run again: an existing config.local.php, database and password are never touched.
EOF
}

while [ $# -gt 0 ]; do
    case "$1" in
        --dir)      [ $# -ge 2 ] || die "--dir needs a path"; DIR=${2%/}; shift 2 ;;
        --redirect) REDIRECT=1; shift ;;
        --journal)  JOURNAL=1; shift ;;
        -y|--yes)   ASSUME_YES=1; shift ;;
        -h|--help)  usage; exit 0 ;;
        *)          die "unknown option: $1 (try --help)" ;;
    esac
done

# ---- checks -----------------------------------------------------------------
[ "$(id -u)" -eq 0 ] || die "run as root: sudo ./install.sh"
[ -f /etc/debian_version ] && command -v apt-get >/dev/null || die "this installer supports Debian-based systems only (Debian, Raspberry Pi OS, Ubuntu)"
[[ $DIR == /* && $DIR =~ ^[A-Za-z0-9_./-]+$ ]] || die "--dir must be an absolute path using only letters, digits and _ . / -"

SRC=$(cd "$(dirname "${BASH_SOURCE[0]:-$0}")" 2>/dev/null && pwd) || SRC=""
for f in config.php includes/auth.php bin/migrate.php dashboard-service-ctl.sh dashboard-power-ctl.sh; do
    [ -f "$SRC/$f" ] || die "run this from a clone of the repository (missing $f next to install.sh)"
done

owner_of_port80=$(ss -ltnpH 'sport = :80' 2>/dev/null | head -n 1 || true)
if [ -n "$owner_of_port80" ] && ! grep -q apache2 <<<"$owner_of_port80"; then
    die "port 80 is already used by another program (Pi-hole's web server is a common one):
    $owner_of_port80
Move it to another port first, then re-run."
fi

UPDATING=0
if [ -e "$DIR" ] && [ -n "$(ls -A "$DIR" 2>/dev/null)" ]; then
    [ -f "$DIR/includes/auth.php" ] || die "$DIR already exists and is not a Pi Dashboard install. Choose another place with --dir."
    UPDATING=1
fi

# ---- plan and confirmation --------------------------------------------------
say "This will:"
echo "    - install Apache, PHP, and MariaDB (if missing) with apt"
echo "    - $([ "$UPDATING" -eq 1 ] && echo update the files in || echo copy the files to) $DIR"
echo "    - create database '$DB_NAME' and user '$DB_USER' with a random password (kept in $DIR/config.local.php)"
echo "    - install the two sudo wrapper scripts and a rule letting '$WEB_USER' run only those"
echo "    - add an Apache config so the dashboard's .htaccess files take effect"
[ "$REDIRECT" -eq 1 ] && echo "    - redirect $DOCROOT/ to the dashboard (if nothing else lives there)"
[ "$JOURNAL" -eq 1 ] && echo "    - give '$WEB_USER' read access to the systemd journal"
if [ "$ASSUME_YES" -ne 1 ]; then
    reply=""
    read -r -p "Continue? [y/N] " reply </dev/tty 2>/dev/null || die "no terminal to ask on; re-run with --yes"
    [[ $reply == [yY]* ]] || die "cancelled"
fi

# ---- packages and services ---------------------------------------------------
say "Installing packages"
PKGS=(apache2 php libapache2-mod-php php-mysql openssl ca-certificates sudo)
command -v mariadbd >/dev/null || command -v mysqld >/dev/null || PKGS+=(mariadb-server)
export DEBIAN_FRONTEND=noninteractive
apt-get update -qq
apt-get install -y -qq "${PKGS[@]}" >/dev/null
php -r 'exit(PHP_VERSION_ID >= 80100 ? 0 : 1);' \
    || die "PHP 8.1 or newer is required, but this system has PHP $(php -r 'echo PHP_VERSION;'). Use a newer OS release (for example Raspberry Pi OS Bookworm)."

HAVE_SYSTEMD=0
[ -d /run/systemd/system ] && HAVE_SYSTEMD=1
svc() { [ "$HAVE_SYSTEMD" -eq 1 ] && systemctl "$@" || true; }
if [ "$HAVE_SYSTEMD" -eq 1 ]; then
    systemctl enable --now apache2 >/dev/null 2>&1 || warn "could not start Apache"
    systemctl enable --now mariadb >/dev/null 2>&1 || systemctl enable --now mysql >/dev/null 2>&1 || warn "could not start the database server"
else
    warn "no systemd here; not starting services (start Apache and the database yourself)"
fi

# ---- files ---------------------------------------------------------------------
say "Copying files to $DIR"
mkdir -p "$DIR"
tar -C "$SRC" --exclude='./.git' --exclude='./.gitignore' --exclude='./install.sh' \
    --exclude='./config.local.php' --exclude='*.sql' -cf - . | tar -C "$DIR" -xf -
chown -R root:"$WEB_USER" "$DIR"
find "$DIR" -type d -exec chmod 750 {} +
find "$DIR" -type f -exec chmod 640 {} +
install -d -o "$WEB_USER" -g "$WEB_USER" -m 770 "$DIR/assets/img/apps"
chown -R "$WEB_USER":"$WEB_USER" "$DIR/assets/img/apps"

# ---- database and credentials ---------------------------------------------------
CONF="$DIR/config.local.php"
if [ -f "$CONF" ]; then
    say "Keeping the existing $CONF and its database login"
else
    say "Creating the database and its login"
    DBCLI=mysql
    command -v mariadb >/dev/null && DBCLI=mariadb
    for _ in $(seq 1 30); do "$DBCLI" -e 'SELECT 1' >/dev/null 2>&1 && break; sleep 1; done
    "$DBCLI" -e 'SELECT 1' >/dev/null 2>&1 \
        || die "could not connect to the database server as its root user over the local socket. If your MySQL root account has a password, create the database yourself (README, step 2) and re-run."
    PW=$(openssl rand -hex 18)
    "$DBCLI" <<SQL
CREATE DATABASE IF NOT EXISTS \`$DB_NAME\` CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci;
CREATE USER IF NOT EXISTS '$DB_USER'@'localhost' IDENTIFIED BY '$PW';
ALTER USER '$DB_USER'@'localhost' IDENTIFIED BY '$PW';
GRANT ALL PRIVILEGES ON \`$DB_NAME\`.* TO '$DB_USER'@'localhost';
FLUSH PRIVILEGES;
SQL
    ( umask 077; cat >"$CONF" <<PHP
<?php
define('DB_HOST', 'localhost');
define('DB_USER', '$DB_USER');
define('DB_PASS', '$PW');
define('DB_NAME', '$DB_NAME');
PHP
    )
    unset PW
    chown root:"$WEB_USER" "$CONF"
    chmod 640 "$CONF"
fi

# ---- sudo wrappers ---------------------------------------------------------------
say "Installing the service and power wrapper scripts"
install -m 0755 -o root -g root "$SRC/dashboard-service-ctl.sh" /usr/local/bin/dashboard-service-ctl.sh
install -m 0755 -o root -g root "$SRC/dashboard-power-ctl.sh"   /usr/local/bin/dashboard-power-ctl.sh
SUDOERS_TMP=$(mktemp)
cat >"$SUDOERS_TMP" <<EOF
$WEB_USER ALL=(root) NOPASSWD: /usr/local/bin/dashboard-service-ctl.sh
$WEB_USER ALL=(root) NOPASSWD: /usr/local/bin/dashboard-power-ctl.sh
EOF
visudo -cf "$SUDOERS_TMP" >/dev/null || die "the sudo rule failed validation, so nothing was installed"
install -d -m 0750 /etc/sudoers.d
if [ -f /etc/sudoers.d/dashboard ] && ! cmp -s "$SUDOERS_TMP" /etc/sudoers.d/dashboard; then
    cp /etc/sudoers.d/dashboard "/etc/sudoers.d/dashboard.bak-$(date +%s)"   # files with a dot in the name are ignored by sudo
    warn "replaced your existing /etc/sudoers.d/dashboard (a backup was kept next to it)"
fi
install -m 0440 -o root -g root "$SUDOERS_TMP" /etc/sudoers.d/dashboard
rm -f "$SUDOERS_TMP"

# ---- Apache ------------------------------------------------------------------------
say "Configuring Apache"
APACHE_CONF=/etc/apache2/conf-available/dashboard.conf
KEPT_REDIRECT=$(grep -s '^RedirectMatch' "$APACHE_CONF" || true)   # a redirect added by an earlier run survives re-runs
{
    echo "<Directory \"$DIR\">"
    echo "    AllowOverride All"
    echo "</Directory>"
} >"$APACHE_CONF"

REDIRECT_URL=""
if [ "$REDIRECT" -ne 1 ] && [ -n "$KEPT_REDIRECT" ]; then
    echo "$KEPT_REDIRECT" >>"$APACHE_CONF"
    REDIRECT_URL=/
fi
if [ "$REDIRECT" -eq 1 ]; then
    reason=""
    [[ $DIR == "$DOCROOT"/* ]] || reason="the install location is not inside $DOCROOT"
    [ -e "$DOCROOT/.htaccess" ] && reason="$DOCROOT/.htaccess already exists"
    [ -e "$DOCROOT/index.php" ] && reason="$DOCROOT/index.php already exists"
    if [ -e "$DOCROOT/index.html" ] && ! grep -qs "Default Page" "$DOCROOT/index.html"; then
        reason="$DOCROOT/index.html is not the stock Apache page"
    fi
    if [ -n "$reason" ]; then
        warn "not adding the redirect: $reason. To do it yourself, add this line to your Apache config or .htaccess:  RedirectMatch 302 ^/\$ ${DIR#"$DOCROOT"}/"
    else
        echo "RedirectMatch 302 ^/\$ ${DIR#"$DOCROOT"}/" >>"$APACHE_CONF"
        REDIRECT_URL=/
    fi
fi

a2enconf -q dashboard >/dev/null
a2enmod -q status >/dev/null || true
if ! apache2ctl configtest >/dev/null 2>&1; then
    a2disconf -q dashboard >/dev/null || true
    rm -f "$APACHE_CONF"
    die "Apache rejected the new configuration, so it was removed again. Run 'apache2ctl configtest' to see why."
fi

if [ "$JOURNAL" -eq 1 ]; then
    usermod -aG systemd-journal "$WEB_USER"
    svc restart apache2
else
    svc reload apache2
fi
[ "$HAVE_SYSTEMD" -eq 1 ] || warn "reload Apache so the new configuration takes effect:  apache2ctl graceful"

# ---- tables ----------------------------------------------------------------------------
say "Setting up the database tables"
sudo -u "$WEB_USER" php "$DIR/bin/migrate.php" | sed 's/^/    /'

# ---- done ----------------------------------------------------------------------------------
IP=$(hostname -I 2>/dev/null | awk '{print $1}')
URL="http://${IP:-<your-pi-ip>}${REDIRECT_URL:-${DIR#"$DOCROOT"}/}"
echo
say "Done. Open $URL"
echo "    The first page asks you to create the owner account. Do it now: whoever opens it first becomes the owner."
echo "    Database login: $CONF (readable only by root and $WEB_USER)."
