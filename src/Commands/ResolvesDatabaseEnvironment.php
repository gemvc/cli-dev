<?php

declare(strict_types=1);

namespace Gemvc\CLI\Commands;

use Gemvc\Helper\ProjectHelper;

trait ResolvesDatabaseEnvironment
{
    protected function loadProjectEnv(): void
    {
        ProjectHelper::loadEnv();
    }

    protected function resolveDatabaseName(): ?string
    {
        $dbName = $_ENV['DB_NAME'] ?? null;

        if (!is_string($dbName) || $dbName === '') {
            return null;
        }

        return $dbName;
    }

    /**
     * @return string One of: 'mysql', 'pgsql', 'sqlite'
     */
    protected function resolveDriver(): string
    {
        $driver = $_ENV['DB_DRIVER'] ?? 'mysql';
        if (!is_string($driver)) {
            return 'mysql';
        }

        $driver = strtolower($driver);

        return in_array($driver, ['mysql', 'pgsql', 'sqlite'], true) ? $driver : 'mysql';
    }

    /**
     * Quote a SQL identifier for the active driver (MySQL backticks / PostgreSQL & SQLite double quotes).
     * Embedded delimiter characters are doubled — never use value-style quoting for identifiers.
     */
    protected function quoteSqlIdentifier(string $identifier): string
    {
        $driver = $this->resolveDriver();

        if ($driver === 'pgsql' || $driver === 'sqlite') {
            return '"' . str_replace('"', '""', $identifier) . '"';
        }

        return '`' . str_replace('`', '``', $identifier) . '`';
    }

    /**
     * Validate a MySQL/PostgreSQL database name for CREATE / metadata use.
     *
     * Prefers correct quoting over restrictive ASCII allowlists. Accepts hyphens,
     * leading digits, internal spaces, and valid Unicode (BMP for MySQL) when
     * within engine rules. Rejects empty names, NUL, invalid UTF-8, and hard
     * engine limits — not arbitrary character-class restrictions.
     *
     * @return string|null Error message, or null when acceptable
     */
    protected function validateServerDatabaseName(string $dbName): ?string
    {
        if ($dbName === '') {
            return 'Database name cannot be empty';
        }

        if (str_contains($dbName, "\0")) {
            return 'Database name contains unsupported NUL bytes';
        }

        if (!mb_check_encoding($dbName, 'UTF-8')) {
            return 'Database name contains invalid UTF-8';
        }

        $driver = $this->resolveDriver();

        if ($driver === 'pgsql') {
            // Assumes standard server NAMEDATALEN (64) → max identifier length 63 bytes.
            // Custom builds with a raised NAMEDATALEN are outside this contract.
            if (strlen($dbName) > 63) {
                return 'PostgreSQL database name exceeds the 63-byte identifier limit (standard NAMEDATALEN)';
            }

            return null;
        }

        // MySQL / MariaDB (quoted identifiers, refman 8.4 §11.2):
        // - Database names cannot end with space characters.
        // - ASCII NUL and supplementary-plane characters (U+10000+) are not permitted.
        // - Maximum length is 64 characters (Unicode/UTF-8 character count).
        if (preg_match('/\s$/u', $dbName) === 1) {
            return 'MySQL database name cannot end with a space character';
        }

        if (preg_match('/[\x{10000}-\x{10FFFF}]/u', $dbName) === 1) {
            return 'MySQL database name cannot contain Unicode supplementary characters';
        }

        if (mb_strlen($dbName, 'UTF-8') > 64) {
            return 'MySQL database name exceeds the 64-character identifier limit';
        }

        return null;
    }
}
