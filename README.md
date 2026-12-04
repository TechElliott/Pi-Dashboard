# Pi Dashboard

<img width="1839" height="977" alt="Screenshot_20261204_135216" src="https://github.com/user-attachments/assets/07c6eb11-4082-422f-a791-c89272559e4d" />

A self-hosted PHP dashboard for your Raspberry Pi's web server: live system
monitoring, a launcher for your self-hosted apps, and start/stop control over
system services — auto-discovered from `systemctl`, with a toggle to pick
which ones you want manageable. Bootstrap 5, dark mode by default.

It supports **multiple people**: an owner, administrators, and regular users
whose access you control one permission at a time. Anyone who isn't signed in
sees a simple home page with just the apps you've chosen to make public.

## What it does

- **System overview** — CPU, memory, disk and temperature, updated live.
- **Apps launcher** — shortcuts to everything you host. Each app has its own
  visibility: hidden, shared with chosen people, anyone signed in, or public.
- **Services** — every systemd service on the machine, with a toggle to add it
  to your managed list; start/stop, status details, and recent logs. Services
  that would hurt if stopped (Apache, the database, SSH…) can be marked
  **admin-only** and always ask before stopping.
- **Power** — restart or shut down the Pi from the top bar, each behind a typed
  confirmation.
- **Apache status** and **PHP info** pages.
- **Accounts** — an owner, administrators, and regular users with individual
  permissions; a guest home page for everyone else.

## Requirements

- Raspberry Pi OS (or any Debian-based Linux) running Apache. Nginx is untested:
  the Apache status page and the `.htaccess` protections are Apache-specific.
- PHP 8.1+ with the `pdo_mysql` extension (`sudo apt install php-mysql`)
- MariaDB or MySQL running and reachable (can be on the same Pi).
  Developed and tested on MariaDB 10.11.
- `sudo` available for the web server user (setup below)

## Quick install (Debian / Raspberry Pi OS)

```bash
git clone https://github.com/TechElliott/Pi-Dashboard.git
cd Pi-Dashboard
chmod +x install.sh
sudo ./install.sh
```

The script installs Apache, PHP and MariaDB if they're missing, creates the database with a random
password (kept in `config.local.php`, readable only by root and the web server), copies the dashboard to
`/var/www/html/dashboard`, installs the two sudo wrapper scripts with a rule that lets the web server run
only those, adds the Apache setting that makes the `.htaccess` files work, and builds the tables. It then
prints the address to open; the first page creates the owner account, so open it right away.

Options: `--dir PATH` to install somewhere else, `--redirect` to send visitors of the web root to the
dashboard (skipped if that folder already has its own `.htaccess` or index page), `--journal` to let the web
server read the systemd journal (service logs in the Details popup), and `--yes` to skip the confirmation.
It is safe to run again: an existing `config.local.php`, database and password are never touched. It stops
with a message, without changing anything, if port 80 is used by another program, if the target folder
belongs to something else, or if PHP is older than 8.1. When it finishes, continue at **First sign-in** below.

## Manual installation

**Skip this section if you used the quick installer above.** It does steps 1 to 5 for you,
and step 6 if you pass `--journal`. Use these steps if you aren't on a Debian-based system, or you simply want
to control each part yourself. (Install Apache, PHP 8.1+ with `pdo_mysql`, and MariaDB first; see
*Requirements*.) When you've finished, continue at **First sign-in** below.

### Step 1. Install the files

Get the files (`git clone https://github.com/TechElliott/Pi-Dashboard.git`), then copy the *contents* of the
folder into a `dashboard` folder in your web root:

```bash
sudo mkdir -p /var/www/html/dashboard
sudo cp -r Pi-Dashboard/* Pi-Dashboard/.htaccess /var/www/html/dashboard/
sudo chown -R www-data:www-data /var/www/html/dashboard
```

The dashboard then lives at `http://<your-pi-ip>/dashboard/`. To serve it from the web root instead, copy
into `/var/www/html` and remove the default `index.html` there.

The `assets/img/apps/` folder needs to be writable by the web server user
(this happens automatically with the `chown` above).

**Let Apache read the `.htaccess` files.** The folder contains three small
`.htaccess` files (the project root, `includes/` and `bin/`). They stop the
web server from handing out your private files — `config.local.php`, the
internal PHP code and the command-line tools. They only take effect if Apache
allows overrides for this folder (`AllowOverride All` in your site's
`<Directory>` block; the quick installer adds this for you in `/etc/apache2/conf-available/dashboard.conf`). If overrides are disabled the dashboard still works, but
those protections aren't applied. After installing, check that
`http://<your-pi-ip>/dashboard/includes/auth.php` and
`http://<your-pi-ip>/dashboard/config.local.php` do **not** show you any code (a
"Forbidden" page is what you want).

### Step 2. Create the database and connect to it

Create the database — in phpMyAdmin, or from the `mysql` CLI:

```sql
CREATE DATABASE dashboard;
```

**Use a dedicated MySQL user instead of root (recommended):** root works but
is more access than this app needs.

```sql
CREATE USER 'dashboard'@'localhost' IDENTIFIED BY 'a-strong-password-here';
GRANT ALL PRIVILEGES ON dashboard.* TO 'dashboard'@'localhost';
FLUSH PRIVILEGES;
```

Then tell the dashboard how to connect. Your database password goes in its own file:

```bash
cd /var/www/html/dashboard
sudo cp config.local.php.sample config.local.php
sudo nano config.local.php          # fill in DB_USER, DB_PASS (and DB_HOST / DB_NAME if different)
sudo chown root:www-data config.local.php
sudo chmod 640 config.local.php
```

(You can set `DB_HOST`, `DB_USER`, `DB_PASS` and `DB_NAME` as environment
variables instead; `config.local.php` wins if both are present.)

You don't create any tables yourself — the dashboard creates its own tables the
first time it runs.

### Step 3. Allow the web server to control services (required for the Services page)

Services are discovered live from `systemctl` and managed entirely from the
UI — you don't edit a whitelist in code. To make that work without having to
touch `sudoers` every time you toggle a new service on, the dashboard calls a
small restricted wrapper script instead of `systemctl` directly.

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

Save and exit (visudo validates the syntax for you). That's a one-time setup.
From now on, whichever services you toggle "on" in the Discover Services panel
become controllable immediately, with no further sudoers edits.

**Why this is safe:** the wrapper script only accepts `start`, `stop`, or
`restart` as the first argument and a well-formed `*.service` unit name as the
second — anything else is rejected before `systemctl` is ever called (see the
script's source for the exact check). Separately, the PHP app itself only ever
sends a service through this path if it has a row in the `service_settings`
table, which only exists because someone explicitly toggled it on in the UI,
and only if the signed-in person has access to that particular service.
Nothing is controllable by default.

If you're running Nginx instead of Apache, the web server user is often
`www-data` too, but double check with `ps aux | grep nginx`.

### Step 4. Enable restart / shutdown (optional, for the power buttons)

The top bar has buttons to restart or shut down the whole Pi, each requiring
you to type a confirmation phrase before anything happens. (They only appear
for people who've been given those permissions.) This uses the same
restricted-wrapper pattern as service control, via a separate script scoped to
only `reboot` and `poweroff`:

```bash
sudo cp dashboard-power-ctl.sh /usr/local/bin/dashboard-power-ctl.sh
sudo chmod 755 /usr/local/bin/dashboard-power-ctl.sh
sudo chown root:root /usr/local/bin/dashboard-power-ctl.sh
sudo visudo -f /etc/sudoers.d/dashboard
```

Add this line alongside the service-control one from step 3:

```
www-data ALL=(root) NOPASSWD: /usr/local/bin/dashboard-power-ctl.sh
```

If you skip this step, the service management features still work fine —
you'll just get an error if you try to use the restart/shutdown buttons.

### Step 5. Enable Apache status (optional, for the Apache Status page)

The Apache Status page reads live data from Apache's built-in `mod_status`
module — request rate, throughput, worker states, etc. It's not enabled by
default.

**Enable the module:**

```bash
sudo a2enmod status
```

**Edit its config** at `/etc/apache2/mods-enabled/status.conf` — it's created
automatically by `a2enmod` with a safe default (restricted to localhost), but
add `ExtendedStatus On` if it's not already there, since that's what turns on
the detailed request-rate/throughput numbers:

```apache
<IfModule mod_status.c>
    <Location /server-status>
        SetHandler server-status
        Require local
    </Location>
    ExtendedStatus On
</IfModule>
```

`Require local` is important — it keeps `/server-status` reachable only from
the Pi itself (which is all the dashboard needs, since it fetches it from
`127.0.0.1`), not from the network at large.

**Restart Apache:**

```bash
sudo systemctl restart apache2
```

Then visit the *Apache* page in the dashboard — if you see a warning banner
instead of live numbers, double-check the module is actually enabled with
`apache2ctl -M | grep status`.

### Step 6. Enable log access for service details (optional, for the "Details" button)

Clicking "Details" on a managed service shows its status, uptime, memory use,
and recent log lines — pulled via `systemctl show` (works out of the box, no
extra setup) and `journalctl` (needs one small permission grant, since the
systemd journal is normally only readable by `root` and members of the
`systemd-journal` group).

```bash
sudo usermod -aG systemd-journal www-data
sudo systemctl restart apache2
```

Without this, everything else on the Details panel still works — you'll just
see a message saying logs aren't accessible instead of recent log lines.
Remember that log lines can contain sensitive details, which is why seeing a
service's details is its own permission.

## First sign-in: create the owner account

Visit `http://<your-pi-ip>/dashboard/`. On a fresh install you'll be taken to a setup
page that asks you to choose a username and password. That account becomes the
**owner**: permanent, with full control, including over administrators. There
is no default username or password.

- Passwords need at least 10 characters (72 at most), can't be the username, and
  can't be on a short list of very common passwords.
- **Whoever opens the setup page first becomes the owner**, so do this right
  after installing, before anyone else on your network finds the page.

## CPU temperature

Temperature reads from `/sys/class/thermal/thermal_zone0/temp`, which is
present on virtually all Raspberry Pi OS installs with no extra setup. If that
path doesn't exist on your system, the dashboard falls back to
`vcgencmd measure_temp`.

## Accounts, roles and permissions

### Roles

| Role | How many | What they can do |
|---|---|---|
| **Owner** | exactly one, permanent | Everything, including managing administrators. Can't be demoted, disabled or deleted. |
| **Admin** | any number | Everything except managing other administrators. Can create and manage regular users. |
| **User** | any number | Only what an admin has switched on for them. A new user starts with **no access at all**. |

**Guests** (not signed in) can see only the apps marked *Public*, on the home
page, and nothing else.

### Managing people

<img width="1839" height="977" alt="Screenshot_20261204_135216" src="https://github.com/user-attachments/assets/bd19477e-a5bb-4acd-9845-5a9da114cc32" />


Admins and the owner get a **Users** page. **New user** creates an account with
a randomly generated temporary password, shown once (or you can type one); the
person must choose their own at first sign-in. Each person's page lets you:

- choose their **permissions**, with one-click presets (Viewer, Operator, App
  manager) and a live "what can this person do" summary;
- give them access to **individual services** (None / View / Control) and share
  **specific apps** with them;
- **disable** the account, **reset their password**, **sign them out
  everywhere**, or **delete** them (you type their username to confirm).
  The owner can also promote a user to admin and back.

Changes apply on that person's next request — they don't need to sign in again.
If two admins edit the same person at once, the second save is refused with a
"reload and try again" message rather than silently overwriting the first.

### Permissions

<img width="1839" height="977" alt="Screenshot_20261204_135235" src="https://github.com/user-attachments/assets/9f796ed1-c53f-437d-9879-194d8d0a92c5" />


| Permission | Risk | Lets them |
|---|---|---|
| View system overview | low | See CPU, memory, disk and temperature |
| View all services | low | See every service that isn't admin-only |
| View service details | medium | Read a service's PID, uptime, memory and recent log lines |
| View Apache status | low | Open the Apache status page |
| View PHP info | medium | Open the PHP info page (shows file paths and settings) |
| Control all services | high | See, start, stop and restart every service that isn't admin-only |
| Manage service list | high | Choose which services appear in the dashboard, and rename them |
| Add apps | low | Create app tiles (they start hidden) |
| Edit apps | medium | Edit and reorder apps they can see |
| Delete apps | medium | Delete apps they can see |
| Set app visibility | medium | Choose who can see an app |
| Restart the server | high | Reboot the Pi |
| Shut down the server | high | Power the Pi off (it can't be turned back on remotely) |

Granting any **high**-risk permission asks you to confirm first. Managing
users, changing permissions and the admin-only lock are **never** delegable —
only admins and the owner can do those.

### App visibility

Each app has one of four settings: **hidden** (administrators, and whoever
created it), **specific people**, **anyone signed in**, or **public**
(everyone, including people who aren't signed in). New apps start hidden. This
only controls who sees the tile: Jellyfin, Nextcloud and the rest are still
protected by their own logins, and a public tile shows its name and address to
anyone who can reach the dashboard.

### Service access

Alongside the "View all" / "Control all" permissions, you can give someone
access to individual services. A service marked **admin-only** (the lock on its
row in the Services page) can't be seen or controlled by regular users at all,
whatever they've been given. Stopping an admin-only service asks for
confirmation and says what will break, for example that stopping Apache takes
the dashboard itself offline. Services you add start open, so lock the ones that would hurt if stopped (Apache, the database, SSH,
Tailscale, Pi-hole, a web terminal). A service added by a
non-admin starts locked until an admin opens it up.

### Signing in safely

- Passwords are stored hashed (bcrypt), never in plain text.
- Repeated wrong guesses lock the sign-in for a while: 5 failures for the same
  username from the same address, or 20 from one address or against one
  username, then 15 minutes. These limits and the idle timeout live in the
  `settings` table (`max_failed_logins`, `lockout_minutes`,
  `session_idle_minutes`, default 120, minimum 5). There's no screen for them
  yet; edit them in phpMyAdmin. (`site_name` and `maintenance_mode` are stored
  there too but aren't used yet.)
- Background updates in an open tab don't count as activity, so an idle session
  really does expire. Note that Debian's PHP also clears idle sessions after
  about 24 minutes by default; raise `session.gc_maxlifetime` in `php.ini` if
  you want longer.
- Disabling an account, changing someone's permissions, or resetting a password
  takes effect immediately, even for people who are already signed in.

### If you're locked out

The owner can reset any admin's or user's password from the Users page, and
admins can reset regular users'. If the **owner** password is lost, use the recovery tool on the Pi itself (it only runs from the
command line, never over the web):

```bash
cd /var/www/html/dashboard
sudo -u www-data php bin/reset-password.php USERNAME
```

It asks for a new password, signs that account out everywhere, clears any
sign-in lockout, re-enables the account if it was disabled, and requires a
password change at next sign-in.

### Activity log

Notable events — sign-ins and failures, power actions, service starts and
stops, refused attempts, changes to users, permissions, apps and the
admin-only lock — are recorded in the `audit_log` table. There's no page for it
in the dashboard (yet); read it in phpMyAdmin or with:

```sql
SELECT created_at, username, action, target, ip
  FROM audit_log ORDER BY id DESC LIMIT 50;
```

Passwords, including temporary ones, are never logged.

## Managing services and apps

- **Services:** go to the *Services* page. The "Discover Services" panel lists
  every systemd service on the machine (search to filter), each with a toggle
  switch — flip one on to add it to your managed list up top. On each row you
  can start/stop it, open its details, rename it (pencil), remove it from the
  dashboard (✕, doesn't stop the service, just unmanages it), and — as an
  admin — lock it (padlock) or see who has access (people icon). You only see
  the buttons you're allowed to use.

  <img width="1836" height="970" alt="Screenshot_20261204_135058" src="https://github.com/user-attachments/assets/07bb6d9c-811d-4d51-b851-266086704a67" />
  
- **Apps:** add these from the *Apps* page — no file editing needed. Each app
  is a name, a web address (http or https), a Bootstrap Icon, an accent color,
  and who can see it. The label on each tile shows its visibility.

  <img width="1836" height="970" alt="Screenshot_20261204_135122" src="https://github.com/user-attachments/assets/e4a64916-f39a-4cd6-a496-34d918239402" />

## Troubleshooting

- **HTTP 500 error:** look at the last lines of Apache's error log —
  `sudo tail -n 30 /var/log/apache2/error.log` — they name the exact cause.
  Common ones: `config.local.php` is missing or unreadable by `www-data`
  (check manual step 2); a `.htaccess` directive Apache doesn't allow in your setup
  (try temporarily renaming the `.htaccess` files to see if the error goes
  away, then fix `AllowOverride`); or a file copied with the wrong owner or
  permissions (`sudo chown -R www-data:www-data /var/www/html/dashboard`).
- **"Could not connect to the database":** wrong user, password or database
  name in `config.local.php`.
- **"Database upgrade failed":** the server error log has the reason. Fix it
  and run `php bin/migrate.php` again — it's safe to re-run.
- **Can't sign in:** wait out the lockout, or reset the password (see
  *If you're locked out*).
- **Start/stop gives an error:** the sudoers rule and wrapper from manual step 3
  aren't installed, or `www-data` can't run them.

## Project structure

```
Pi-Dashboard/
├── index.php                    Dashboard home (signed in) / guest home page
├── apps.php                     Apps launcher: add, edit, reorder, visibility
├── services.php                 Managed services + discovery panel
├── users.php                    User list (admins and owner)
├── user.php                     Create / edit one user and their permissions
├── apache-status.php            Live Apache mod_status view
├── phpinfo.php                  Dark-themed phpinfo() page
├── account.php                  Change your own password
├── login.php / logout.php       Sign in / out
├── setup.php                    First-run page that creates the owner account
├── config.php                   Bootstrap: credentials, session, database, systemd helpers
├── config.local.php.sample      Template for your private config.local.php
├── install.sh                   One-shot installer for Debian / Raspberry Pi OS
├── dashboard-service-ctl.sh     Restricted sudo wrapper for service control
├── dashboard-power-ctl.sh       Restricted sudo wrapper for reboot/shutdown
├── api/
│   ├── stats.php                GET  live system stats
│   ├── services.php             GET  services you can see; POST start/stop/restart
│   ├── service_details.php      GET  one service's status/uptime/memory/logs
│   ├── service_access.php       GET  who has access to one service (admins)
│   ├── discover_services.php    GET  every systemd service; POST manage/unmanage/rename/lock
│   ├── power.php                POST reboot/shutdown (typed confirmation)
│   ├── apps.php                 GET (guests too) / POST / PUT / DELETE app tiles
│   ├── users.php                POST all user-management actions (admins)
│   ├── apache_status.php        GET  live Apache mod_status data
│   └── ping.php                 GET  "still connected and signed in?"
├── includes/
│   ├── header.php / footer.php  Shared layout
│   ├── auth.php                 Roles, permissions, guards, CSRF, audit log, sign-in throttling
│   ├── access.php               Which apps and services a person may see or control
│   ├── users.php                Who may manage whom, temporary passwords
│   └── migrations.php           Creates the database tables, in versioned steps
├── bin/                         Command-line tools (they refuse to run over the web)
│   ├── migrate.php              Creates the database tables (the installer runs it)
│   └── reset-password.php       Password recovery
└── assets/
    ├── css/custom.css           Dark theme on top of Bootstrap
    ├── js/dashboard.js          Polling, services, apps
    ├── js/users.js              The user/permission editor
    └── img/                     favicon.ico, apps/ (reserved for custom icons)
```

The database tables are created automatically: `users`, `apps`,
`service_settings`, `settings`, `user_permissions`, `app_user_access`,
`user_service_access`, `audit_log`, `login_attempts` and `schema_migrations`.

## Security notes

- This dashboard can start/stop services and restart the machine. It is meant
  for your own network — don't expose it directly to the internet. If you need
  remote access, put it behind a VPN (e.g. WireGuard or Tailscale) rather than
  port-forwarding. Over plain HTTP, passwords travel unencrypted, so use HTTPS
  if you can't trust everything on your network.
- **Hiding a tile doesn't protect the app behind it.** Other services you run
  (a web terminal such as ttyd, Pi-hole, Jellyfin…) listen on their own ports
  and are protected only by their own logins. Anyone on your network who knows
  the address can reach them, whatever this dashboard shows. If one of them
  matters (especially anything that gives a shell), give it its own password.
- All service actions require the service to be in the managed list, and the
  signed-in person to have access to that specific service — the API rejects
  anything else before it ever runs a shell command, and the wrapper script
  independently re-validates the action and unit name too.
- Restart/shutdown require typing an exact confirmation phrase, checked
  server-side (not just in the browser) before the wrapper script runs — a
  stray click can't reboot or power off the Pi.
- Every state-changing request requires a CSRF token tied to the signed-in
  session. Access is checked on the server for every request: hiding a button
  in the page is never the only protection.
- App links must start with `http://` or `https://`; anything else (such as
  `javascript:`) is rejected.
- **`config.local.php` holds your database password in plain text.** The root
  `.htaccess` blocks it from being served. Keep it readable only by the web
  server (`chown root:www-data`, `chmod 640`).
- Database dumps (`*.sql`) contain password hashes. Keep backups private.
