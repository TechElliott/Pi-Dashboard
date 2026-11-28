# Pi Dashboard: file structure

This describes the project **after step 4 is applied** (the database migration from step 1, the
authentication and permissions layer from step 2, user management from step 3, and the apps page upgrade plus
guest home page from step 4). It is built from the actual file tree.

**Status key**
- **S1** added in step 1 (database upgrade)
- **S2** added or changed in step 2 (auth, roles, permissions)
- **S3** added or changed in step 3 (user management)
- **S4** added or changed in step 4 (apps visibility UI, guest home page)
- no tag means unchanged from your original upload

---

## Tree

```
dashboard/
│
├── index.php                  Dashboard home (signed in) OR the guest home page           S2+S4
├── apps.php                   App launcher page: add / edit / reorder / delete / visibility  S2+S4
├── services.php               Managed services + Discover panel                           S2
├── apache-status.php          Live Apache mod_status view                                 S2
├── phpinfo.php                Dark-themed phpinfo() page                                  S2
├── account.php                Change password (also the forced-change page)               S2
├── login.php                  Sign in (lockout, CSRF, safe redirects)                     S2
├── logout.php                 Sign out                                                    S2
├── setup.php                  First-run page: creates the owner account                   S2  NEW
├── users.php                  User list (admins and owner only)                           S3  NEW
├── user.php                   Create / edit / view one user + permission editor           S3+S4
│
├── config.php                 Bootstrap: credentials, session, DB, loads auth/access      S1+S2
├── config.local.php           YOUR DB credentials. Not in git, you create it              S2  (you make this)
├── config.local.php.sample    Template for config.local.php                               S2  NEW
│
├── .htaccess                  Blocks web access to config.local.php and *.sample          S2
├── .gitignore                 Keeps config.local.php and *.sql out of git                 S2  NEW
├── README.md                  Install guide (out of date, see "Known stale docs")
│
├── dashboard-service-ctl.sh   Restricted sudo wrapper: start/stop/restart a service
├── dashboard-power-ctl.sh     Restricted sudo wrapper: reboot / shutdown
│
├── api/                       JSON endpoints used by the pages
│   ├── apps.php               GET (guests too) / POST / PUT / DELETE app tiles            S2+S4
│   ├── services.php           GET managed services / POST start-stop-restart              S2
│   ├── service_details.php    GET one service's status, uptime, memory, logs             S2
│   ├── discover_services.php  GET every systemd service / POST manage-unmanage-rename     S2
│   ├── power.php              POST reboot / shutdown (typed confirmation)                 S2
│   ├── stats.php              GET live CPU, memory, disk, temperature                     S2
│   ├── users.php              POST create, save access, set role/active, reset, delete    S3  NEW
│   ├── apache_status.php      GET Apache mod_status data                                  S2
│   └── ping.php               GET "am I still connected and signed in"                    S2
│
├── includes/                  Server-side code, never requested directly from a browser
│   ├── auth.php               Roles, permission list, can(), guards, CSRF, audit, throttle  S2  NEW
│   ├── access.php             Which apps / services a person may see or control          S2  NEW
│   ├── users.php              Who may manage whom, password generation, user loaders     S3  NEW
│   ├── migrations.php         Versioned database upgrades                                S1  NEW
│   ├── header.php             Shared top of page + nav (per permission; guest mode)      S2+S3+S4
│   ├── footer.php             Shared bottom of page + modals + JS (+ per-page scripts)   S2+S3
│   └── .htaccess              Denies all direct web access to this folder                S2  NEW
│
├── bin/                       Command-line tools. Refuse to run over the web
│   ├── migrate.php            Database upgrade tool (--status, --dry-run, --owner)       S1  NEW
│   ├── reset-password.php     Password recovery for any account                          S2  NEW
│   └── .htaccess              Denies all direct web access to this folder                S1  NEW
│
└── assets/                    Files the browser loads directly
    ├── css/custom.css         Dark theme on top of Bootstrap (+ app visibility labels)   S4
    ├── js/dashboard.js        Polling, service toggles, app tiles + visibility picker    S2+S4
    ├── js/users.js            User editor: live access panel, presets, save, actions     S3  NEW
    └── img/
        ├── favicon.ico
        └── apps/              Reserved for custom app icons (created automatically if missing)
```

---

## What lives outside the project folder

| Location | What | Set up by |
|---|---|---|
| `/usr/local/bin/dashboard-service-ctl.sh` | Copy of the service wrapper script | README step 4 |
| `/usr/local/bin/dashboard-power-ctl.sh` | Copy of the power wrapper script | README step 5 |
| `/etc/sudoers.d/dashboard` | Lets the web server run those two wrappers without a password | README steps 4 and 5 |
| MariaDB database `dashboard` | All users, apps, permissions, logs, settings | Created by you; tables by `bin/migrate.php` |
| PHP session files (`/var/lib/php/sessions` on Debian) | Active logins | PHP |

---

## Database tables

| Table | Holds | Added |
|---|---|---|
| `users` | Accounts, role (owner / admin / user), enabled flag, forced-password-change flag | original, extended in S1 |
| `apps` | App tiles, plus who can see each one and who created it | original, extended in S1 |
| `service_settings` | Which system services are managed, plus an admin-only flag | original, extended in S1 |
| `settings` | Site-wide values (session timeout, lockout limits, maintenance flag) | S1 |
| `user_permissions` | One row per permission granted to a user | S1 |
| `app_user_access` | Which users a "specific users" app is shared with | S1 |
| `user_service_access` | Which services a user may see or control | S1 |
| `audit_log` | Who did what, when, from where | S1 (written to from S2) |
| `login_attempts` | Failed and successful sign-ins, for lockout | S1 (used from S2) |
| `schema_migrations` | Which database upgrades have been applied | S1 |

---

## Where to look for things

| If you want to change... | Look in |
|---|---|
| What permissions exist, and their names | `includes/auth.php` (`permission_registry()`) |
| Who can see which app | `includes/access.php` (`app_visibility_where()`) |
| Who can see or control which service | `includes/access.php` (`visible_services()`) |
| Lockout, password rules, session behavior | `includes/auth.php`, `config.php`, and the `settings` table |
| What's logged | `audit(...)` calls throughout `api/` and the pages; storage in `audit_log` |
| Database credentials | `config.local.php` |
| A database schema change | add a numbered step in `includes/migrations.php` |
| Which nav links appear (and what a guest sees at the top) | `includes/header.php` |
| The guest home page | the top of `index.php` (the block that runs when nobody is signed in) |
| The visibility picker and the labels on tiles | `apps.php` (markup), `assets/js/dashboard.js` (Apps section), `assets/css/custom.css` (`.app-vis`) |
| Which app links are allowed (http/https only) | `api/apps.php` (`validate_url()`) and `safeHref()` in `assets/js/dashboard.js` |
| Who may manage whom (owner / admin / user rules) | `includes/users.php` (`can_manage_user()`) |
| Presets, risk confirmation, user actions | `includes/users.php` (presets), `api/users.php` (actions) |
| The editor's live "what can they do" wording | `assets/js/users.js` (`PHRASES`) |
| Loading an extra script on one page | set `$extraScripts` on that page before including the header/footer |
| Recovering a locked-out account | `bin/reset-password.php` |

---

## Known stale docs
- `README.md` still lists the old default login, says credentials go in `config.php`, and has its own older
  "Project structure" section that omits everything marked NEW above. This file replaces that section.
- `dashboard-service-ctl.sh` and `dashboard-power-ctl.sh` are unchanged.

## Not built yet
The tree above has no files for these, so none appear: an audit log viewer, an admin settings page, and an
admin-only toggle (plus per-user access) on the services page. User management and the permission editor were built
in step 3; the app visibility editor and the guest home page in step 4.
