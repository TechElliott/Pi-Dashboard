<?php
/**
 * includes/migrations.php
 *
 * Versioned database migrations for the dashboard.
 *
 * How it works
 * ------------
 *  - Each step has a number. Applied steps are recorded in `schema_migrations`.
 *  - Every action inside a step is guarded (table/column/index/constraint
 *    existence is checked first), so a step that died halfway can simply be
 *    run again. MariaDB commits DDL immediately, so steps cannot be rolled
 *    back; restore your backup if you need to undo an upgrade.
 *  - A named database lock (GET_LOCK) makes sure two requests can't migrate
 *    at the same time.
 *  - Steps never delete or rewrite existing rows, apart from the deliberate
 *    owner assignment in step 3 and the service seeding in step 6.
 *
 * Run it by hand (recommended before deploying the new code):
 *     php bin/migrate.php --dry-run
 *     php bin/migrate.php
 */

final class Migrator
{
    public const LOCK_NAME = 'pi_dashboard_migrations';

    /** Services that, if stopped, would lock you out or break the LAN. */
    private const ADMIN_ONLY_SERVICES = [
        'apache2', 'nginx', 'mariadb', 'mysql', 'ssh', 'sshd',
        'tailscaled', 'ttyd', 'pihole-FTL',
    ];

    /** @var string[] */
    private array $log = [];

    public function __construct(
        private PDO $pdo,
        private bool $dryRun = false,
        private ?string $ownerUsername = null
    ) {
    }

    /** version => [name, method] */
    public static function steps(): array
    {
        return [
            1 => ['baseline_tables',  'step1Baseline'],
            2 => ['settings',         'step2Settings'],
            3 => ['users_roles',      'step3Users'],
            4 => ['user_permissions', 'step4Permissions'],
            5 => ['app_visibility',   'step5Apps'],
            6 => ['service_access',   'step6Services'],
            7 => ['audit_and_logins', 'step7Logging'],
        ];
    }

    /** @return int[] versions already recorded as applied */
    public static function appliedVersions(PDO $pdo): array
    {
        try {
            return array_map('intval', $pdo->query('SELECT version FROM schema_migrations')->fetchAll(PDO::FETCH_COLUMN));
        } catch (PDOException $e) {
            return []; // table doesn't exist yet
        }
    }

    public static function isUpToDate(PDO $pdo): bool
    {
        return count(array_diff(array_keys(self::steps()), self::appliedVersions($pdo))) === 0;
    }

    // ---- Runner ---------------------------------------------------------

    /** @return string[] human-readable log lines */
    public function run(): array
    {
        if (!$this->pendingSteps()) {
            $this->say('Database is up to date.');
            return $this->log;
        }

        if (!$this->dryRun) {
            $this->acquireLock();
        }
        try {
            // Re-check now that we hold the lock: another request may have finished the job.
            $pending = $this->pendingSteps();
            if (!$pending) {
                $this->say('Database is up to date.');
                return $this->log;
            }

            $this->preflight($pending);

            $this->exec(
                'CREATE TABLE IF NOT EXISTS schema_migrations (
                    version    INT NOT NULL PRIMARY KEY,
                    name       VARCHAR(100) NOT NULL,
                    applied_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
                 ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci',
                'create table schema_migrations'
            );

            foreach ($pending as $version => [$name, $method]) {
                $this->say("== Step $version: $name");
                try {
                    $this->$method();
                } catch (Throwable $e) {
                    throw new RuntimeException("Step $version ($name) failed: " . $e->getMessage(), 0, $e);
                }
                if (!$this->dryRun) {
                    $this->pdo->prepare('INSERT INTO schema_migrations (version, name) VALUES (?, ?)')
                        ->execute([$version, $name]);
                    $this->say("   recorded step $version as applied");
                }
            }
            $this->say($this->dryRun ? 'Dry run complete. Nothing was changed.' : 'Upgrade complete.');
        } finally {
            if (!$this->dryRun) {
                $this->releaseLock();
            }
        }
        return $this->log;
    }

    private function pendingSteps(): array
    {
        $applied = self::appliedVersions($this->pdo);
        return array_filter(self::steps(), fn($v) => !in_array($v, $applied, true), ARRAY_FILTER_USE_KEY);
    }

    private function acquireLock(): void
    {
        $got = $this->scalar('SELECT GET_LOCK(?, 30)', [self::LOCK_NAME]);
        if ((int) $got !== 1) {
            throw new RuntimeException('Another upgrade is already running (could not get the migration lock).');
        }
    }

    private function releaseLock(): void
    {
        try {
            $this->scalar('SELECT RELEASE_LOCK(?)', [self::LOCK_NAME]);
        } catch (Throwable $e) {
            // Lock is released automatically when the connection closes.
        }
    }

    /** Read-only checks that must pass before anything is changed. */
    private function preflight(array $pending): void
    {
        foreach (['users', 'apps', 'service_settings'] as $t) {
            if (!$this->tableExists($t)) {
                continue; // step 1 will create it
            }
            $engine = (string) $this->scalar(
                'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?',
                [$t]
            );
            if (strcasecmp($engine, 'InnoDB') !== 0) {
                throw new RuntimeException("Table `$t` uses the $engine engine; InnoDB is required for foreign keys.");
            }
        }
        foreach (['users', 'apps'] as $t) {
            if (!$this->tableExists($t)) {
                continue;
            }
            $row = $this->pdo->prepare(
                "SELECT DATA_TYPE, COLUMN_TYPE FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = 'id'"
            );
            $row->execute([$t]);
            $c = $row->fetch();
            if (!$c || strtolower($c['DATA_TYPE']) !== 'int' || stripos($c['COLUMN_TYPE'], 'unsigned') !== false) {
                throw new RuntimeException("`$t`.id is {$c['COLUMN_TYPE']}; this migration expects a signed INT.");
            }
        }

        // If step 3 is pending, make sure we know who the owner will be BEFORE changing
        // anything, so a refusal leaves the database exactly as it was.
        if (isset($pending[3]) && $this->tableExists('users') && (int) $this->scalar('SELECT COUNT(*) FROM users') > 0) {
            $hasOwner = $this->columnExists('users', 'role')
                && (int) $this->scalar("SELECT COUNT(*) FROM users WHERE role = 'owner'") > 0;
            $name = $this->ownerUsername ?? 'admin';
            if (!$hasOwner && (int) $this->scalar('SELECT COUNT(*) FROM users WHERE username = ?', [$name]) === 0) {
                throw new RuntimeException(
                    "There are users, but none named '$name'. Choose who becomes the permanent owner: "
                    . 'php bin/migrate.php --owner=<username>'
                );
            }
        }
        $this->say('Preflight checks passed.');
    }

    // ---- Steps ----------------------------------------------------------

    /** Original three tables, so a fresh install still gets them. No-op on existing installs. */
    private function step1Baseline(): void
    {
        $this->createTable('users', "CREATE TABLE IF NOT EXISTS `users` (
            id            INT AUTO_INCREMENT PRIMARY KEY,
            username      VARCHAR(64) NOT NULL,
            password_hash VARCHAR(255) NOT NULL,
            created_at    TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uniq_username (username)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");

        $this->createTable('apps', "CREATE TABLE IF NOT EXISTS `apps` (
            id          INT AUTO_INCREMENT PRIMARY KEY,
            name        VARCHAR(100) NOT NULL,
            url         VARCHAR(500) NOT NULL,
            icon        VARCHAR(64) NOT NULL DEFAULT 'bi-app',
            color       VARCHAR(7) NOT NULL DEFAULT '#0d6efd',
            sort_order  INT NOT NULL DEFAULT 0,
            created_at  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");

        $this->createTable('service_settings', "CREATE TABLE IF NOT EXISTS `service_settings` (
            service     VARCHAR(150) NOT NULL PRIMARY KEY,
            label       VARCHAR(150) NOT NULL,
            sort_order  INT NOT NULL DEFAULT 0,
            created_at  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");
    }

    private function step2Settings(): void
    {
        $this->createTable('settings', "CREATE TABLE IF NOT EXISTS `settings` (
            `key`      VARCHAR(64) NOT NULL PRIMARY KEY,
            `value`    TEXT NOT NULL,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");

        $this->exec(
            "INSERT IGNORE INTO settings (`key`, `value`) VALUES
                ('site_name', 'Pi Dashboard'),
                ('session_idle_minutes', '120'),
                ('maintenance_mode', '0'),
                ('max_failed_logins', '5'),
                ('lockout_minutes', '15')",
            'seed default settings (existing values are never overwritten)'
        );
    }

    private function step3Users(): void
    {
        $this->addColumn('users', 'role', "ENUM('owner','admin','user') NOT NULL DEFAULT 'user' AFTER `password_hash`");
        $this->addColumn('users', 'owner_flag', 'TINYINT NULL DEFAULT NULL AFTER `role`');
        $this->addColumn('users', 'is_active', 'TINYINT(1) NOT NULL DEFAULT 1 AFTER `owner_flag`');
        $this->addColumn('users', 'must_change_password', 'TINYINT(1) NOT NULL DEFAULT 0 AFTER `is_active`');
        $this->addColumn('users', 'auth_version', 'INT NOT NULL DEFAULT 1 AFTER `must_change_password`');
        $this->addColumn('users', 'created_by', 'INT NULL DEFAULT NULL AFTER `auth_version`');
        $this->addColumn('users', 'last_login_at', 'TIMESTAMP NULL DEFAULT NULL AFTER `created_at`');
        $this->addColumn('users', 'last_login_ip', 'VARCHAR(45) NULL DEFAULT NULL AFTER `last_login_at`');
        $this->addColumn('users', 'updated_at', 'TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP AFTER `last_login_ip`');

        // A UNIQUE index allows many NULLs but only one non-NULL value: non-owners
        // hold NULL, the owner holds 1, so the database itself rejects a second owner.
        $this->addIndex('users', 'uniq_owner_flag', 'UNIQUE KEY `uniq_owner_flag` (`owner_flag`)');
        $this->addConstraint(
            'users',
            'fk_users_created_by',
            'FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE SET NULL'
        );

        $this->assignOwner();
        $this->flagDefaultPasswords();

        // Added last, after the data is consistent. Keeps role and owner_flag in lockstep.
        $this->addConstraint(
            'users',
            'chk_users_owner',
            // Written so NULL can never slip through: SQL treats a CHECK that evaluates to NULL as passing.
            "CHECK ((`role` = 'owner' AND `owner_flag` IS NOT NULL AND `owner_flag` = 1) OR (`role` <> 'owner' AND `owner_flag` IS NULL))"
        );
    }

    private function step4Permissions(): void
    {
        $this->createTable('user_permissions', "CREATE TABLE IF NOT EXISTS `user_permissions` (
            user_id    INT NOT NULL,
            permission VARCHAR(64) NOT NULL,
            granted_by INT NULL DEFAULT NULL,
            granted_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (user_id, permission),
            CONSTRAINT fk_userperm_user    FOREIGN KEY (user_id)    REFERENCES users (id) ON DELETE CASCADE,
            CONSTRAINT fk_userperm_grantor FOREIGN KEY (granted_by) REFERENCES users (id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");
    }

    private function step5Apps(): void
    {
        $existing = $this->tableExists('apps') ? (int) $this->scalar('SELECT COUNT(*) FROM apps') : 0;

        // DEFAULT 'hidden' is what turns every existing app Hidden. Because the column
        // is only added when missing, re-running never resets visibility you've chosen.
        if ($this->addColumn('apps', 'visibility', "ENUM('public','signed_in','specific','hidden') NOT NULL DEFAULT 'hidden' AFTER `color`")) {
            $this->say("   $existing existing app(s) will be Hidden (admin-only) until you change them");
        }
        $this->addColumn('apps', 'created_by', 'INT NULL DEFAULT NULL AFTER `created_at`');
        $this->addConstraint('apps', 'fk_apps_created_by', 'FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE SET NULL');

        $this->createTable('app_user_access', "CREATE TABLE IF NOT EXISTS `app_user_access` (
            app_id  INT NOT NULL,
            user_id INT NOT NULL,
            PRIMARY KEY (app_id, user_id),
            CONSTRAINT fk_appaccess_app  FOREIGN KEY (app_id)  REFERENCES apps (id)  ON DELETE CASCADE,
            CONSTRAINT fk_appaccess_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");
    }

    private function step6Services(): void
    {
        $this->addColumn('service_settings', 'admin_only', 'TINYINT(1) NOT NULL DEFAULT 0 AFTER `sort_order`');

        // The FK column must match service_settings.service exactly (charset + collation).
        [$cs, $coll] = $this->columnCollation('service_settings', 'service');

        $this->createTable('user_service_access', "CREATE TABLE IF NOT EXISTS `user_service_access` (
            user_id     INT NOT NULL,
            service     VARCHAR(150) CHARACTER SET $cs COLLATE $coll NOT NULL,
            can_control TINYINT(1) NOT NULL DEFAULT 0,
            PRIMARY KEY (user_id, service),
            CONSTRAINT fk_svcaccess_user    FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
            CONSTRAINT fk_svcaccess_service FOREIGN KEY (service) REFERENCES service_settings (service) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");

        // Stopping these can lock you out, kill the dashboard, or take down DNS for the LAN.
        // A step only runs until it succeeds, so this can't overwrite choices made in the UI later.
        $in = implode(',', array_fill(0, count(self::ADMIN_ONLY_SERVICES), '?'));
        $this->exec(
            "UPDATE service_settings SET admin_only = 1 WHERE service IN ($in)",
            'mark as admin-only: ' . implode(', ', self::ADMIN_ONLY_SERVICES) . ' (those you manage)',
            self::ADMIN_ONLY_SERVICES
        );
    }

    private function step7Logging(): void
    {
        $this->createTable('audit_log', "CREATE TABLE IF NOT EXISTS `audit_log` (
            id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            user_id    INT NULL DEFAULT NULL,
            username   VARCHAR(64) NULL DEFAULT NULL,
            action     VARCHAR(64) NOT NULL,
            target     VARCHAR(255) NULL DEFAULT NULL,
            details    TEXT NULL,
            ip         VARCHAR(45) NULL DEFAULT NULL,
            KEY idx_audit_created (created_at),
            KEY idx_audit_user (user_id),
            KEY idx_audit_action (action),
            CONSTRAINT fk_audit_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");

        $this->createTable('login_attempts', "CREATE TABLE IF NOT EXISTS `login_attempts` (
            id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            username     VARCHAR(64) NOT NULL,
            ip           VARCHAR(45) NOT NULL,
            success      TINYINT(1) NOT NULL DEFAULT 0,
            attempted_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            KEY idx_la_user_time (username, attempted_at),
            KEY idx_la_ip_time (ip, attempted_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");
    }

    // ---- Data helpers for step 3 ----------------------------------------

    private function assignOwner(): void
    {
        if (!$this->tableExists('users') || (int) $this->scalar('SELECT COUNT(*) FROM users') === 0) {
            $this->say('   no users yet: first-run setup will create the owner');
            return;
        }

        $owners = $this->columnExists('users', 'role')
            ? (int) $this->scalar("SELECT COUNT(*) FROM users WHERE role = 'owner' OR owner_flag IS NOT NULL")
            : 0;
        if ($owners > 1) {
            throw new RuntimeException('More than one owner exists. Fix this by hand before upgrading.');
        }
        if ($owners === 1) {
            $this->say('   skip: an owner already exists');
            return;
        }

        $name = $this->ownerUsername ?? 'admin';
        $id = $this->scalar('SELECT id FROM users WHERE username = ?', [$name]);
        if ($id === false || $id === null) {
            // Refuse to guess who should own the server.
            throw new RuntimeException(
                "There are users, but none named '$name'. Choose who becomes the permanent owner: "
                . 'php bin/migrate.php --owner=<username>'
            );
        }
        $this->exec(
            "UPDATE users SET role = 'owner', owner_flag = 1 WHERE id = ?",
            "make user '$name' (id $id) the permanent owner",
            [$id]
        );
    }

    /** Anyone still using the default password from the public code must change it. */
    private function flagDefaultPasswords(): void
    {
        if (!$this->tableExists('users')) {
            return;
        }
        $found = 0;
        foreach ($this->pdo->query('SELECT id, username, password_hash FROM users')->fetchAll() as $u) {
            if (password_verify('changeme', $u['password_hash'])) {
                $found++;
                $this->exec(
                    'UPDATE users SET must_change_password = 1 WHERE id = ?',
                    "require a password change for '{$u['username']}' (still using the default password)",
                    [$u['id']]
                );
            }
        }
        if ($found === 0) {
            $this->say('   no account is using the default password');
        }
    }

    // ---- Low-level helpers ----------------------------------------------

    private function say(string $line): void
    {
        $this->log[] = $line;
    }

    private function scalar(string $sql, array $params = [])
    {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchColumn();
    }

    /** Executes a statement, or just reports it in dry-run mode. */
    private function exec(string $sql, string $describe, array $params = []): void
    {
        if ($this->dryRun) {
            $this->say("   [dry-run] would: $describe");
            return;
        }
        if ($params) {
            $this->pdo->prepare($sql)->execute($params);
        } else {
            $this->pdo->exec($sql);
        }
        $this->say("   done: $describe");
    }

    private function tableExists(string $table): bool
    {
        return (bool) $this->scalar(
            'SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?',
            [$table]
        );
    }

    private function columnExists(string $table, string $column): bool
    {
        return (bool) $this->scalar(
            'SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?',
            [$table, $column]
        );
    }

    private function indexExists(string $table, string $index): bool
    {
        return (bool) $this->scalar(
            'SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ?',
            [$table, $index]
        );
    }

    private function constraintExists(string $table, string $name): bool
    {
        return (bool) $this->scalar(
            'SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND CONSTRAINT_NAME = ?',
            [$table, $name]
        );
    }

    /** @return array{0:string,1:string} [charset, collation] */
    private function columnCollation(string $table, string $column): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT CHARACTER_SET_NAME, COLLATION_NAME FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?'
        );
        $stmt->execute([$table, $column]);
        $r = $stmt->fetch();
        $cs = $r['CHARACTER_SET_NAME'] ?? 'utf8mb4';
        $coll = $r['COLLATION_NAME'] ?? 'utf8mb4_general_ci';
        // These get interpolated into DDL, so only accept plain identifiers.
        if (!preg_match('/^[a-z0-9_]+$/i', $cs) || !preg_match('/^[a-z0-9_]+$/i', $coll)) {
            throw new RuntimeException("Unexpected charset/collation on $table.$column.");
        }
        return [$cs, $coll];
    }

    private function createTable(string $table, string $ddl): void
    {
        if ($this->tableExists($table)) {
            $this->say("   skip: table $table already exists");
            return;
        }
        $this->exec($ddl, "create table $table");
    }

    /** @return bool true if the column was added (or would be, in dry-run) */
    private function addColumn(string $table, string $column, string $definition): bool
    {
        if ($this->columnExists($table, $column)) {
            $this->say("   skip: $table.$column already exists");
            return false;
        }
        $this->exec("ALTER TABLE `$table` ADD COLUMN `$column` $definition", "add column $table.$column");
        return true;
    }

    private function addIndex(string $table, string $name, string $definition): void
    {
        if ($this->indexExists($table, $name)) {
            $this->say("   skip: index $table.$name already exists");
            return;
        }
        $this->exec("ALTER TABLE `$table` ADD $definition", "add index $name on $table");
    }

    private function addConstraint(string $table, string $name, string $definition): void
    {
        if ($this->constraintExists($table, $name)) {
            $this->say("   skip: constraint $name already exists");
            return;
        }
        $this->exec("ALTER TABLE `$table` ADD CONSTRAINT `$name` $definition", "add constraint $name on $table");
    }
}
