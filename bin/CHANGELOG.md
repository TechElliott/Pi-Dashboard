# Changelog: Step 2 (authentication, roles, permissions)
 
This was written **before you approved it**. Nothing has been deployed anywhere. It was only run against a
test copy of your database in my sandbox. Review it before using it.
 
No database changes in this step. Step 1's migration is all the schema this needs.
 
---
 
## Before you deploy
 
1. **Back up** the current files and the database.
2. **Create `config.local.php`** (the new `config.php` has no database password in it):
   copy `config.local.php.sample` to `config.local.php`, fill in your DB user and password,
   then `chmod 640` and `chown root:www-data` it.
3. Copy the files in (destinations below). Rename the three `.txt` dotfiles as shown.
4. **You will be signed out once.** The session cookie was renamed and the session format changed.
   Sign in again with your existing `admin` account (it is the owner).
5. The README is now out of date. It still describes the old default login and old DB setup. I did not touch it.
---
 
## Files and where they go
 
Files in `api/`, `includes/`, `assets/js/` and `bin/` keep those folders. The cards are listed in this same order.
 
### New files
| File | Destination | Purpose |
|---|---|---|
| `includes/auth.php` | `includes/auth.php` | Roles, permission list, `can()`, request guards, CSRF, audit logging, password rules, login throttling |
| `includes/access.php` | `includes/access.php` | Which apps and services a person may see or act on |
| `setup.php` | `setup.php` | First-run page that creates the owner account on a fresh install |
| `bin/reset-password.php` | `bin/reset-password.php` | Command-line password recovery (refuses to run over the web) |
| `config.local.php.sample` | `config.local.php.sample` | Template for your private DB credentials |
| `gitignore.txt` | rename to **`.gitignore`** (project root) | Keeps `config.local.php` and `*.sql` out of git |
| `includes/htaccess-includes.txt` | rename to **`includes/.htaccess`** | Blocks direct web access to `includes/` |
 
### Changed files
| File | What changed |
|---|---|
| `config.php` | See below |
| `htaccess-root.txt` | Rename to **`.htaccess`** (replaces yours). Keeps `Options -Indexes`; adds a rule denying web access to `config.local.php` and `*.sample` |
| `login.php` | Rewritten (see below) |
| `logout.php` | Writes an audit entry and deletes the session cookie |
| `account.php` | Forced password change flow; new password rules; signs out other sessions on change |
| `index.php` | Sections shown by permission; notice for accounts with no access |
| `apps.php` | "Add App" button only for people allowed to add apps |
| `services.php` | Page needs access to at least one service; the Discover panel needs "manage services" |
| `apache-status.php` | Requires the "view Apache status" permission |
| `phpinfo.php` | Requires the "view PHP info" permission |
| `includes/header.php` | Nav links, power buttons and PHP Info link shown only if permitted; role label in the user menu |
| `includes/footer.php` | Power and service-details popups only included for people who can use them |
| `api/apps.php` | Rewritten with visibility filtering and permissions |
| `api/services.php` | Per-service view/control checks |
| `api/service_details.php` | Needs a permission plus access to that service |
| `api/discover_services.php` | Needs the "manage services" permission |
| `api/power.php` | Separate reboot and shutdown permissions |
| `api/stats.php` | Needs "view overview" |
| `api/apache_status.php` | Needs "view Apache status" |
| `api/ping.php` | Any signed-in user, including during a forced password change |
| `assets/js/dashboard.js` | Redirects to sign-in when the session ends |
 
---
 
## Details
 
### config.php
- **Removed the hardcoded database password** and the `root` default. Credentials now come from `config.local.php`, or `DB_*` environment variables. The default user is now `dashboard` and the default password is empty.
- If it can't connect, it shows "Could not connect to the database" and logs the real error.
- Session is hardened: its own cookie name (`pidash_session`), HttpOnly, SameSite=Lax, Secure when on HTTPS, strict mode, cookies-only.
- Auth helpers moved out to `includes/auth.php`; loads `auth.php` and `access.php`.
- Session start and the uploads-folder creation are skipped when run from the command line.
- Systemd helper functions unchanged.
### includes/auth.php
- **Roles:** owner, admin, user. The current user is re-read from the database on every request, so disabling an account, removing a permission, or bumping its sign-in version takes effect immediately.
- **Permission list** (a single list that everything checks against; anything not on it is refused): view overview, view services, view service details, view Apache, view PHP info, control services, manage services, add apps, edit apps, delete apps, set app visibility, reboot, shutdown, view audit log.
- **Guards:** `require_login`, `require_permission`, `require_any_permission`, `require_admin`, `require_owner`. API calls get JSON errors; pages get a redirect or an "Access denied" page.
- API detection now uses the script path, so it works when installed in a subfolder (the old check broke there).
- **CSRF check fixed.** The old check passed when both the session and the request had no token. Both must now be non-empty.
- **Audit log writer** that never breaks the action being logged.
- **Password rules:** 10 to 72 characters, not the username, and a short blocklist of common passwords.
- **Login throttling:** 5 failures per username+IP, 20 per IP, 20 per username; 15-minute window; all adjustable in the `settings` table.
- Idle timeout from the `settings` table (default 120 minutes, minimum 5). Background polling doesn't count as activity.
### includes/access.php
- **App visibility** rules in SQL: admins see everything; guests see public only; users see public, signed-in, apps they created, and "specific" apps they're named on.
- **Service access:** admins see everything. Users never see admin-only services. Otherwise they see everything with the "view services" permission, or just the services they were given. Controlling needs "control services" or a per-service control grant.
### login.php
- Redirects to setup if no owner exists.
- Lockout and a wait-time message; correct password is refused while locked.
- Same error message for wrong password, unknown user and disabled account.
- Always runs one password check, even for unknown users, so response time doesn't reveal usernames.
- CSRF token on the form; new session ID on login; records last login time and IP; upgrades old password hashes when needed.
- `next=` only accepts plain same-site page names.
- Shows "session expired" notices.
- Logs success and failure (reason recorded; password never).
### setup.php
Only works while no owner exists. Username 3 to 64 characters, password rules, CSRF token. If two people submit at the same moment, exactly one owner is created. After that, it redirects to login. **Whoever opens it first on a fresh install becomes the owner.**
 
### account.php
- If a password change is forced, it is the only page you can use.
- Checks current password, applies the new rules, requires a different password.
- Changing your password signs you out everywhere else (this session stays).
- Shows your username and role. Audit logged.
### index.php, apps.php, services.php, apache-status.php, phpinfo.php, header.php, footer.php
Everything above in the table. In particular `index.php` shows an "extra access" notice to accounts with nothing granted. **Also fixed:** the header and footer cache-busting pointed at files that don't exist (`style.css`, `script.js`); they now point at `custom.css` and `dashboard.js`.
 
### api/apps.php
- **GET** works for guests too (they get public apps only).
- **POST** needs "add apps". New apps are Hidden and record who created them. Choosing a visibility needs "set app visibility".
- **PUT** needs "edit apps" and the app must be visible to the person (otherwise 404). Changing visibility needs "set app visibility". Reorder only moves apps the person can see and leaves hidden apps in place.
- **DELETE** needs "delete apps" and visibility of that app.
- Accepts `visibility` and `allowed_users` (for "specific users"). **There is no screen for these yet.**
- All changes are audit logged.
### api/services.php
Lists only services you may see, with a `can_control` flag. Start/stop/restart needs control of that specific service. Non-admins get the same 403 whether a service is unmanaged, admin-only or just not theirs. Refusals are logged.
 
### api/service_details.php
Needs "view service details" **and** access to that service. Note: details include the last 30 log lines.
 
### api/discover_services.php
Needs "manage services". Non-admins can't change a service marked admin-only. **Services added by non-admins start as admin-only; services added by an admin start available.** Changes are logged.
 
### api/power.php
Reboot and shutdown are separate permissions. The action is logged before it runs, since a successful reboot never returns.
 
### api/stats.php, api/apache_status.php, api/ping.php
Permission checks as listed. Ping stays open to any signed-in user so the connection indicator keeps working.
 
### assets/js/dashboard.js
Two additions: if the server says the session ended (401) it goes to the login page; if it says a password change is required it goes to the account page. The connection check does the same on 401.
 
### bin/reset-password.php
`sudo -u www-data php bin/reset-password.php USERNAME`. Prompts for a new password, signs the account out everywhere, clears its lockouts, **re-enables the account if it was disabled**, forces a password change at next sign-in, and logs it.
 
---
 
## Decisions I made that you didn't specify
1. Password minimum of 10 characters (applies to new passwords only; existing ones still work).
2. Lockout numbers: 5 / 20 / 20 failures, 15-minute window.
3. Idle timeout 120 minutes, 5-minute minimum.
4. Guests can call the apps API, but only get public apps.
5. Hidden apps return 404, not 403, to avoid confirming they exist.
6. Services added by non-admins start admin-only.
7. "View service details" includes recent log lines.
8. Ping works during a forced password change.
9. `.gitignore` ignores **all `*.sql` files**. Remove that line if you commit SQL files.
10. The session cookie name changed to `pidash_session`.
11. Signing out is still a plain link (GET), as before.
## Not done, and known limits
- **No screens yet** for users, permissions, app visibility, the audit log, or settings. Right now users and permissions are managed with SQL.
- **No guest home page.** Guests visiting the site are still redirected to login.
- **The apps page still shows edit controls** to anyone who can see an app. The server blocks them, but the buttons are visible.
- The "view audit log" permission exists but there is no page. Maintenance mode is seeded in settings but not implemented.
- **TTYD (port 8585) is not protected by any of this.**
- Debian cleans up idle PHP sessions after about 24 minutes by default, which can make real timeouts shorter than the setting.
- I couldn't test the `.htaccess` files (my test server wasn't Apache). Check that `includes/` and `config.local.php` can't be opened in a browser.
- If your database password was ever committed to git, it's still in the history. Change it.
- README not updated.
## Testing done (sandbox only, real HTTP against a copy of your data)
- 105 permission checks across guest, owner, admin, and five user profiles (no access, partial, per-service, forced password change, disabled).
- 23 checks on lockout, idle timeout, logout and the audit log.
- 20 checks on fresh-install setup, including two simultaneous submissions.
- Also checked: subfolder install, credentials loading, recovery script.
- Not tested: a real Apache server, real systemd service control, a real reboot or shutdown, or your actual Pi.
