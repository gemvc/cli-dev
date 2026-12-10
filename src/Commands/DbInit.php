<?php

declare(strict_types=1);

namespace Gemvc\CLI\Commands;

use Gemvc\CLI\Command;
use Gemvc\CLI\Commands\DbConnect;
use Gemvc\Helper\ProjectHelper;
use PDO;

/**
 * Initializes the configured database for local development.
 *
 * MySQL / PostgreSQL: administrative root connection then CREATE DATABASE.
 * SQLite: never uses connectAsRoot(); creates/verifies an on-disk file via PDO.
 *
 * SQLite path contract (must match library DbConnect::connectSqlite DSN usage):
 * - DB_NAME is passed to PDO as `sqlite:{DB_NAME}` with no rewriting.
 * - Absolute paths are OS-absolute; relative paths are CWD-relative (same as PDO).
 * - Relative DB_NAME requires process CWD to be the project root so init and runtime
 *   open the same file. If CWD ≠ project root, initialization fails explicitly.
 * - Parent directory must exist; its realpath (symlink-resolved) must stay inside the
 *   project root for relative names. Intermediate ancestor symlinks that redirect
 *   outside the project are rejected.
 * - Failed create may leave an empty file; this command does not delete files it
 *   cannot prove it exclusively created (no size-only unlink).
 * - DB_NAME / .env are never rewritten.
 *
 * Library finding (not fixed here): DbConnect::connectSqlite remains CWD-relative.
 */
class DbInit extends Command
{
    use ResolvesDatabaseEnvironment;

    public function execute(): bool
    {
        $this->loadProjectEnv();

        try {
            $this->info('Initializing database...');

            $driver = $this->resolveDriver();
            $dbName = $this->resolveDatabaseName();
            if ($dbName === null) {
                // Soft-fail for nestable use from SetAdmin (F-02); dispatcher maps false → exit 1.
                $this->warning('Database name not found in environment variables');

                return false;
            }

            if ($driver === 'sqlite') {
                return $this->initializeSqliteDatabase($dbName);
            }

            $nameError = $this->validateServerDatabaseName($dbName);
            if ($nameError !== null) {
                $this->warning($nameError);

                return false;
            }

            $pdo = $this->openServerRootConnection();
            if (!$pdo) {
                return false;
            }

            $this->initializeDatabase($pdo, $dbName);
            // Non-terminating: allows nested use from SetAdmin (F-20); dispatcher maps execute() bool to exit code.
            $this->success("Database '{$dbName}' initialized successfully!", false);

            return true;
        } catch (\Exception $e) {
            // Soft-fail for nestable use from SetAdmin (F-02); dispatcher maps false → exit 1.
            $this->warning('Failed to initialize database: ' . $e->getMessage());

            return false;
        }
    }

    /**
     * @internal Test seam — production delegates to DbConnect::connectAsRoot().
     */
    protected function openServerRootConnection(): ?PDO
    {
        return DbConnect::connectAsRoot();
    }

    /**
     * Build CREATE DATABASE SQL for MySQL / PostgreSQL.
     *
     * F-60: identifiers are always driver-quoted; embedded MySQL backticks / PG quotes are doubled.
     */
    protected function buildCreateDatabaseSql(string $dbName): string
    {
        $quoted = $this->quoteSqlIdentifier($dbName);

        if ($this->resolveDriver() === 'pgsql') {
            return 'CREATE DATABASE ' . $quoted;
        }

        return 'CREATE DATABASE IF NOT EXISTS ' . $quoted;
    }

    /**
     * MySQL / PostgreSQL initialization. SQLite never reaches this method.
     */
    protected function initializeDatabase(PDO $pdo, string $dbName): void
    {
        $nameError = $this->validateServerDatabaseName($dbName);
        if ($nameError !== null) {
            throw new \RuntimeException($nameError);
        }

        $driver = $this->resolveDriver();

        if ($driver === 'pgsql') {
            $stmt = $pdo->prepare('SELECT 1 FROM pg_database WHERE datname = :dbName');
            $stmt->execute([':dbName' => $dbName]);

            if ($stmt->fetchColumn() !== false) {
                return;
            }
        }

        // Distinguish false (failure) from 0 (success with zero affected rows).
        $result = $pdo->exec($this->buildCreateDatabaseSql($dbName));
        if ($result === false) {
            throw new \RuntimeException('Failed to create database (PDO::exec returned false)');
        }
    }

    /**
     * Create or verify an on-disk SQLite database without a server root connection.
     */
    protected function initializeSqliteDatabase(string $dbName): bool
    {
        $validationError = $this->validateSqliteDatabaseName($dbName);
        if ($validationError !== null) {
            $this->warning($validationError);

            return false;
        }

        $fsPath = $this->resolveSqliteFilesystemPath($dbName);
        if ($fsPath === null) {
            return false;
        }

        if (is_link($fsPath)) {
            $this->warning('Refusing to initialize SQLite database: destination is a symbolic link');

            return false;
        }

        if (is_dir($fsPath)) {
            $this->warning('Refusing to initialize SQLite database: destination is a directory');

            return false;
        }

        if (file_exists($fsPath) && !is_file($fsPath)) {
            $this->warning('Refusing to initialize SQLite database: destination is not a regular file');

            return false;
        }

        $parent = dirname($fsPath);
        $parentReal = realpath($parent);
        if ($parentReal === false || !is_dir($parentReal)) {
            $this->warning('Refusing to initialize SQLite database: parent directory does not exist or is inaccessible');

            return false;
        }
        if (!is_writable($parentReal)) {
            $this->warning('Refusing to initialize SQLite database: parent directory is not writable');

            return false;
        }

        if (!$this->isAbsoluteFilesystemPath($dbName)) {
            $rootReal = realpath(ProjectHelper::rootDir());
            if ($rootReal === false || !$this->realpathIsInsideRoot($parentReal, $rootReal)) {
                $this->warning(
                    'Refusing to initialize SQLite database: resolved parent directory is outside the project root'
                );

                return false;
            }
        }

        if (!is_file($fsPath)) {
            try {
                $pdo = $this->openSqlitePdo($dbName);
                if ($pdo === null) {
                    // May leave an empty file; do not delete without proven exclusive ownership.
                    return false;
                }
                if (!$this->verifySqliteSchemaAccessible($pdo)) {
                    $this->warning('SQLite database verification failed after create');

                    return false;
                }
            } catch (\Throwable $e) {
                $this->warning('Failed to create SQLite database');

                return false;
            }
        } else {
            try {
                $pdo = $this->openSqlitePdo($dbName);
                if ($pdo === null) {
                    return false;
                }
                if (!$this->verifySqliteSchemaAccessible($pdo)) {
                    $this->warning('Existing file is not a usable SQLite database');

                    return false;
                }
            } catch (\Throwable $e) {
                $this->warning('Existing file is not a usable SQLite database');

                return false;
            }
        }

        clearstatcache(true, $fsPath);
        if (!is_file($fsPath)) {
            $this->warning('SQLite initialization did not produce an on-disk database file');

            return false;
        }

        $this->success("Database '{$dbName}' initialized successfully!", false);

        return true;
    }

    protected function validateSqliteDatabaseName(string $dbName): ?string
    {
        if ($dbName === '') {
            return 'Database name cannot be empty';
        }
        if (str_contains($dbName, "\0") || str_contains($dbName, "\n") || str_contains($dbName, "\r")) {
            return 'Database name contains unsupported control characters';
        }
        if (strcasecmp($dbName, ':memory:') === 0) {
            return 'In-memory SQLite databases are not supported by db:init';
        }
        if (str_starts_with($dbName, 'file:')) {
            return 'Unsupported SQLite URI-style database name';
        }
        if (preg_match('#^(sqlite3?:)?/:memory:#i', $dbName) === 1) {
            return 'In-memory SQLite databases are not supported by db:init';
        }
        // Windows drive-relative (e.g. C:foo) without a root separator is ambiguous vs PDO.
        if (DIRECTORY_SEPARATOR === '\\' && preg_match('#^[A-Za-z]:(?![\\\\/])#', $dbName) === 1) {
            return 'Unsupported Windows drive-relative SQLite database path; use an absolute path or a project-relative path';
        }

        return null;
    }

    /**
     * Resolve DB_NAME to a filesystem path for existence/containment checks.
     * PDO always receives the original DB_NAME string (library contract).
     *
     * @return string|null Filesystem path to the DB file, or null after warning
     */
    protected function resolveSqliteFilesystemPath(string $dbName): ?string
    {
        if ($this->isAbsoluteFilesystemPath($dbName)) {
            return $dbName;
        }

        $projectRoot = ProjectHelper::rootDir();
        $cwd = getcwd();
        if ($cwd === false) {
            $this->warning('Cannot determine current working directory for SQLite path resolution');

            return null;
        }

        $rootReal = realpath($projectRoot);
        $cwdReal = realpath($cwd);
        if ($rootReal === false || $cwdReal === false || $rootReal !== $cwdReal) {
            $this->warning(
                'SQLite db:init with a relative DB_NAME requires the process working directory '
                . 'to be the project root (same contract as library DbConnect::connectSqlite). '
                . 'Change directory to the project root or use an absolute DB_NAME path.'
            );

            return null;
        }

        // Preserve DB_NAME bytes; only prefix CWD (PDO resolves relative names the same way).
        return $cwd . DIRECTORY_SEPARATOR . $dbName;
    }

    /**
     * Absolute path detection for the running OS only.
     */
    protected function isAbsoluteFilesystemPath(string $path): bool
    {
        if ($path === '') {
            return false;
        }

        if (DIRECTORY_SEPARATOR === '\\') {
            // Windows: "C:\..." or "C:/..." or UNC "\\server\share".
            if (preg_match('#^[A-Za-z]:[\\\\/]#', $path) === 1) {
                return true;
            }
            if (str_starts_with($path, '\\\\')) {
                return true;
            }

            return false;
        }

        return str_starts_with($path, '/');
    }

    /**
     * True when $pathReal is the project root or a descendant (both realpath results).
     */
    protected function realpathIsInsideRoot(string $pathReal, string $rootReal): bool
    {
        if ($pathReal === $rootReal) {
            return true;
        }

        $rootPrefix = $rootReal . DIRECTORY_SEPARATOR;

        return str_starts_with($pathReal, $rootPrefix);
    }

    /**
     * Open SQLite using the exact DB_NAME string (matches DbConnect::connectSqlite DSN).
     *
     * @internal Test seam
     */
    protected function openSqlitePdo(string $dbName): ?PDO
    {
        try {
            $pdo = new PDO('sqlite:' . $dbName, null, null, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            ]);

            return $pdo;
        } catch (\Throwable $e) {
            $this->warning('Failed to open SQLite database');

            return null;
        }
    }

    /**
     * Require real SQLite schema metadata access (not merely file existence / SELECT 1).
     */
    protected function verifySqliteSchemaAccessible(PDO $pdo): bool
    {
        try {
            $stmt = $pdo->query('PRAGMA schema_version');
            if ($stmt === false) {
                return false;
            }
            $value = $stmt->fetchColumn();

            return is_numeric($value);
        } catch (\Throwable $e) {
            return false;
        }
    }
}
