<?php

declare(strict_types=1);

/**
 * Schema installer.
 *
 * Usage (SSH):        php tools/install.php
 * Usage (no SSH):     run database/schema/install.sql in phpMyAdmin instead,
 *                     adjusting the table prefix to match DB_PREFIX.
 *
 * Applies the prefix from .env to the shipped SQL, so a customer who changes
 * DB_PREFIX does not have to hand-edit the schema file.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("This installer must be run from the command line.\n");
}

require_once dirname(__DIR__) . '/bootstrap.php';

use Hostorio\Core\Config;
use Hostorio\Database\AppDatabase;

$db = AppDatabase::instance();

if (!$db->isConfigured()) {
    fwrite(STDERR, "Error: the application database is not configured.\n");
    fwrite(STDERR, "Copy .env.example to .env and fill in DB_NAME, DB_USER and DB_PASS.\n");
    exit(1);
}

/*
 * Schema files are applied in order. Every statement is CREATE TABLE IF NOT
 * EXISTS or an idempotent upsert, so re-running the installer is safe and is
 * how an existing install picks up a later phase's tables.
 */
$schemaFiles = ['install.sql', 'phase3.sql', 'phase5.sql', 'phase6.sql', 'phase7.sql'];

$prefix = $db->prefix();

echo "Installing schema into `" . Config::get('database.app.name') . "` with prefix `{$prefix}`…\n";

$applied = 0;

$statementSummary = static fn (string $sql): string => trim(preg_replace('/\s+/', ' ', $sql) ?? $sql);

foreach ($schemaFiles as $name) {
    $schemaFile = HOAI_ROOT . '/database/schema/' . $name;

    if (!is_readable($schemaFile)) {
        fwrite(STDERR, "Error: schema file not found at {$schemaFile}\n");
        exit(1);
    }

    $sql = (string) file_get_contents($schemaFile);

    // Re-prefix the shipped table names to whatever DB_PREFIX is set to.
    if ($prefix !== 'hoai_') {
        $sql = str_replace('`hoai_', '`' . $prefix, $sql);
    }

    // Split on semicolons at end of line — sufficient for these schemas, which
    // contain no stored routines or semicolons inside string literals.
    //
    // A chunk is only dropped when EVERY line in it is blank or a `--`
    // comment. Checking just the first line (as this used to) silently
    // discarded a chunk whose real statement was preceded by its own
    // explanatory comment block — exactly how phase7.sql onward is written —
    // which let install.php report success while the statement never ran.
    $isCommentOnly = static function (string $statement): bool {
        foreach (preg_split('/\r\n|\r|\n/', $statement) ?: [] as $line) {
            $line = trim($line);

            if ($line !== '' && !str_starts_with($line, '--')) {
                return false;
            }
        }

        return true;
    };

    $statements = array_filter(
        array_map('trim', preg_split('/;\s*[\r\n]+/', $sql) ?: []),
        static fn (string $s): bool => $s !== '' && !$isCommentOnly($s)
    );

    foreach ($statements as $statement) {
        try {
            $db->execute($statement);
            $applied++;
        } catch (Throwable $e) {
            // CREATE TABLE IF NOT EXISTS and the settings upsert are already
            // idempotent by construction; a plain ALTER TABLE (phase6+,
            // adding a column to a table that may predate it) is not, and
            // MySQL's own IF NOT EXISTS clause for that needs a newer server
            // version than shared hosting can be assumed to run. Re-running
            // the installer against an already-migrated database is meant to
            // be safe, so "this column/index already exists" is treated the
            // same as success rather than aborting the whole run.
            $alreadyApplied = str_contains($e->getMessage(), 'Duplicate column name')
                || str_contains($e->getMessage(), 'Duplicate key name');

            if ($alreadyApplied) {
                echo "  (skipped — already applied) " . $statementSummary($statement) . "\n";
                continue;
            }

            fwrite(STDERR, "Failed in {$name}: " . $e->getMessage() . "\n");
            exit(1);
        }
    }

    echo "  applied {$name}\n";
}

echo "Applied {$applied} statement(s).\n";
echo $db->isInstalled()
    ? "Schema installed successfully.\n"
    : "Warning: schema applied but verification failed.\n";
