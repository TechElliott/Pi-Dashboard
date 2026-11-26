<?php
/**
 * bin/migrate.php  -  command-line database upgrade tool.
 *
 *   php bin/migrate.php --status          show applied / pending steps
 *   php bin/migrate.php --dry-run         show what would change, change nothing
 *   php bin/migrate.php                   apply pending steps
 *   php bin/migrate.php --owner=NAME      choose which existing user becomes the
 *                                         permanent owner (default: "admin")
 *
 * Run it as the web server user so it can read config.php:
 *   sudo -u www-data php bin/migrate.php --dry-run
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../config.php';
ini_set('display_errors', '1'); // config.php silences errors for the web; the CLI wants them

$opts = getopt('', ['dry-run', 'status', 'owner:', 'help']);

if (isset($opts['help'])) {
    echo "Usage: php bin/migrate.php [--status] [--dry-run] [--owner=USERNAME]\n";
    exit(0);
}

try {
    $pdo = connect_db(); // raw connection: does NOT auto-migrate
} catch (Throwable $e) {
    fwrite(STDERR, 'Could not connect to the database: ' . $e->getMessage() . "\n");
    exit(1);
}

if (isset($opts['status'])) {
    $applied = Migrator::appliedVersions($pdo);
    foreach (Migrator::steps() as $version => [$name]) {
        printf("  %d  %-20s %s\n", $version, $name, in_array($version, $applied, true) ? 'applied' : 'PENDING');
    }
    exit(0);
}

$owner = isset($opts['owner']) && is_string($opts['owner']) ? $opts['owner'] : null;

try {
    $migrator = new Migrator($pdo, isset($opts['dry-run']), $owner);
    foreach ($migrator->run() as $line) {
        echo $line, "\n";
    }
} catch (Throwable $e) {
    fwrite(STDERR, "\nFAILED: " . $e->getMessage() . "\n");
    fwrite(STDERR, "Nothing is recorded for the failed step, so it is safe to fix the problem and run this again.\n");
    exit(1);
}
