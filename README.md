# Pi Dashboard

A self-hosted PHP dashboard for your Raspberry Pi's web server: live system
monitoring, a launcher for your self-hosted apps, and start/stop control over
system services — auto-discovered from `systemctl`, with a toggle to pick
which ones you want manageable. Bootstrap 5, dark mode by default.

## Requirements

- Raspberry Pi OS (or any Debian-based Linux) running Apache or Nginx
- PHP 8.1+ with the `pdo_mysql` extension (`sudo apt install php-mysql`)
- MySQL or MariaDB running and reachable (can be on the same Pi)
- `sudo` available for the web server user (setup below)

## 1. Configure the database connection

Connection settings live at the top of `config.php` and can be overridden
with environment variables (`DB_HOST`, `DB_USER`, `DB_PASS`, `DB_NAME`) or
edited directly. By default it connects to a database named `dashboard`,
kept separate from any other databases you have (e.g. for other projects):

```php
define("DB_HOST", getenv("DB_HOST") ?: "localhost");
define("DB_USER", getenv("DB_USER") ?: "root");
define("DB_PASS", getenv("DB_PASS") ?: "your_password");
define("DB_NAME", getenv("DB_NAME") ?: "dashboard");
```

Create the database first — in phpMyAdmin, or from the `mysql` CLI:

```sql
CREATE DATABASE dashboard;
```

The dashboard creates its own `users` and `apps` tables inside it
automatically the first time it runs.

**Using a dedicated MySQL user instead of root (recommended):** root works
but is more access than this app needs. To scope it down, run this in
phpMyAdmin's SQL tab or the `mysql` CLI:

```sql
CREATE USER 'dashboard'@'localhost' IDENTIFIED BY 'a-strong-password-here';
GRANT ALL PRIVILEGES ON dashboard.* TO 'dashboard'@'localhost';
FLUSH PRIVILEGES;
```

Then set `DB_USER`/`DB_PASS` to match.

## 2. Install the files

Copy the *contents* of this folder directly into your web root (not the
folder itself — that would put it at `/dashboard`):

```bash
sudo cp -r rpi-dashboard/* rpi-dashboard/.htaccess /var/www/html/
sudo chown -R www-data:www-data /var/www/html
```

If `/var/www/html` already has an `index.html` in it from a default Apache
install, remove it first (`sudo rm /var/www/html/index.html`) so Apache
serves this dashboard's `index.php` instead.

The `assets/img/apps/` folder needs to be writable by the web server user
(this happens automatically with the `chown` above).

## 3. Log in

Visit `http://<your-pi-ip>/` and sign in with:

- **Username:** `admin`
- **Password:** `changeme`

Change this password immediately from the account menu (top right → *Change
password*) — it's a real login gate, but the default credentials are public
in this README.

## 4. Allow the web server to control services (required for the Services page)

Services are now discovered live from `systemctl` and managed entirely from
the UI — you don't edit a whitelist in code anymore. To make that work
without having to touch `sudoers` every time you toggle a new service on,
the dashboard calls a small restricted wrapper script instead of `systemctl`
directly.

**Install the wrapper script:**

```bash
sudo cp dashboard-service-ctl.sh /usr/local/bin/dashboard-service-ctl.sh
sudo chmod 755 /usr/local/bin/dashboard-service-ctl.sh
sudo chown root:root /usr/local/bin/dashboard-service-ctl.sh
```

**Grant the web server passwordless sudo on that one script (and nothing else):**

```bash
sudo visudo -f /etc/sudoers.d/dashboard
```

Add this single line:

```
www-data ALL=(root) NOPASSWD: /usr/local/bin/dashboard-service-ctl.sh
```

Save and exit (visudo validates the syntax for you). That's it — this is a
one-time setup. From now on, whichever services you toggle "on" in the
Discover Services panel become controllable immediately, with no further
sudoers edits.

**Why this is safe:** the wrapper script only accepts `start`, `stop`, or
`restart` as the first argument and a well-formed `*.service` unit name as
the second — anything else is rejected before `systemctl` is ever called
(see the script's source for the exact check). Separately, the PHP app
itself only ever sends a service through this path if it has a row in the
`service_settings` table, which only exists because you explicitly toggled
it on in the UI. Nothing is controllable by default.

If you're running Nginx instead of Apache, the web server user is often
`www-data` too, but double check with `ps aux | grep nginx`.

## 5. Enable restart / shutdown (optional, for the Power Controls card)

The Services page also has buttons to restart or shut down the whole Pi,
each requiring you to type a confirmation phrase before anything happens.
This uses the same restricted-wrapper pattern as service control, via a
separate script scoped to only `reboot` and `poweroff`:

```bash
sudo cp dashboard-power-ctl.sh /usr/local/bin/dashboard-power-ctl.sh
sudo chmod 755 /usr/local/bin/dashboard-power-ctl.sh
sudo chown root:root /usr/local/bin/dashboard-power-ctl.sh
sudo visudo -f /etc/sudoers.d/dashboard
```

Add this line alongside the service-control one from step 4:

```
www-data ALL=(root) NOPASSWD: /usr/local/bin/dashboard-power-ctl.sh
```

If you skip this step, the service management features still work fine —
you'll just get an error if you try to use the restart/shutdown buttons.

## 6. Enable Apache status (optional, for the Apache Status page)

The Apache Status page reads live data from Apache's built-in `mod_status`
module — request rate, throughput, worker states, etc. It's not enabled by
default.

**Enable the module:**

```bash
sudo a2enmod status
```

**Edit its config** at `/etc/apache2/mods-enabled/status.conf` — it's
created automatically by `a2enmod` with a safe default (restricted to
localhost), but add `ExtendedStatus On` if it's not already there, since
that's what turns on the detailed request-rate/throughput numbers:

```apache
<IfModule mod_status.c>
    <Location /server-status>
        SetHandler server-status
        Require local
    </Location>
    ExtendedStatus On
</IfModule>
```

`Require local` is important — it keeps `/server-status` reachable only
from the Pi itself (which is all the dashboard needs, since it fetches it
from `127.0.0.1`), not from the network at large.

**Restart Apache:**

```bash
sudo systemctl restart apache2
```

Then visit the *Apache* page in the dashboard — if you see a warning
banner instead of live numbers, double-check the module is actually
enabled with `apache2ctl -M | grep status`.

## 7. Enable log access for service details (optional, for the "Details" button)

Clicking "Details" on a managed service shows its status, uptime, memory
use, and recent log lines — pulled via `systemctl show` (works out of the
box, no extra setup) and `journalctl` (needs one small permission grant,
since the systemd journal is normally only readable by `root` and members
of the `systemd-journal` group).

```bash
sudo usermod -aG systemd-journal www-data
sudo systemctl restart apache2
```

Without this, everything else on the Details panel still works — you'll
just see a message saying logs aren't accessible instead of recent log
lines.

## 8. Reading CPU temperature

Temperature reads from `/sys/class/thermal/thermal_zone0/temp`, which is
present on virtually all Raspberry Pi OS installs with no extra setup. If
that path doesn't exist on your system, the dashboard falls back to
`vcgencmd measure_temp`.

## 9. Managing services and apps

- **Services:** go to the *Services* page. The "Discover Services" panel
  lists every systemd service on the machine (search to filter), each with
  a toggle switch — flip one on to add it to your managed list up top,
  where you can start/stop it, rename its display label (pencil icon), or
  remove it from the dashboard again (✕ icon, doesn't stop the service,
  just unmanages it).
- **Apps:** add these from the *Apps* page in the UI — no file editing
  needed. Each app is a name, URL, Bootstrap Icon, and accent color, stored
  in the `apps` table in your MySQL database.

## Project structure

```
rpi-dashboard/
├── index.php                    Main dashboard (live stats + previews)
├── services.php                  Managed services + service discovery panel
├── apps.php                       Full app launcher management page
├── apache-status.php               Live Apache mod_status view
├── phpinfo.php                     Dark-themed phpinfo() page
├── account.php                    Change password
├── login.php / logout.php
├── config.php                     Session, DB, auth helpers, systemd helpers
├── dashboard-service-ctl.sh       Restricted sudo wrapper for service control
├── dashboard-power-ctl.sh          Restricted sudo wrapper for reboot/shutdown
├── api/
│   ├── stats.php                 GET  -> live system stats (JSON)
│   ├── services.php              GET  -> managed service statuses, POST -> start/stop/restart
│   ├── discover_services.php     GET  -> every systemd service on the box, POST -> manage/unmanage/rename
│   ├── power.php                  POST -> reboot/shutdown (requires typed confirmation)
│   └── apps.php                   GET/POST/PUT/DELETE -> app shortcuts
│   └── apache_status.php           GET -> live Apache mod_status data
│   └── service_details.php         GET -> one managed service's status/uptime/memory/logs
├── includes/
│   ├── header.php / footer.php   Shared layout
├── assets/
│   ├── css/custom.css     Dark theme styling on top of Bootstrap
│   ├── js/dashboard.js    Polling, service discovery/toggles, app CRUD
│   └── img/apps/          (reserved for future custom icon uploads)
```

The `users`, `apps`, and `service_settings` tables live in your MySQL/MariaDB
`dashboard` database (configured in `config.php`) — created automatically on
first run.

## Security notes

- This dashboard can start/stop services and is protected by a login only —
  don't expose it directly to the internet. If you need remote access, put
  it behind a VPN (e.g. WireGuard) rather than port-forwarding.
- All service actions require the service to have been explicitly toggled
  "on" in the Discover Services panel (a row in `service_settings`) — the
  API rejects anything else before it ever runs a shell command, and the
  wrapper script independently re-validates the action and unit name too.
- Restart/shutdown require typing an exact confirmation phrase, checked
  server-side (not just in the browser) before the wrapper script runs —
  a stray click can't reboot or power off the Pi.
- Every state-changing request (service toggle, app add/edit/delete,
  password change) requires a CSRF token tied to the logged-in session.
- **`config.php` contains your database password in plain text.** Treat it
  like any other secrets file — don't commit it to a public repo, and set
  its permissions so only the web server user can read it
  (`sudo chmod 640 config.php && sudo chown www-data:www-data config.php`).
  For extra safety, set `DB_PASS` via an environment variable instead of
  hardcoding it, and consider using the dedicated `dashboard` MySQL user
  from step 1 rather than root.
