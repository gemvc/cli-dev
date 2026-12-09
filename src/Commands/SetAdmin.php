<?php

namespace Gemvc\CLI\Commands;

use Gemvc\CLI\Command;
use Gemvc\Helper\ProjectHelper;
use Gemvc\CLI\Commands\DbInit;
use Gemvc\CLI\Commands\DbMigrate;
use Gemvc\CLI\Commands\DbConnect;
use Gemvc\Database\DatabaseManagerFactory;
use App\Model\UserModel;

class SetAdmin extends Command
{
    use ResolvesDatabaseEnvironment;

    protected function readInput(string $prompt): string
    {
        echo $prompt;
        $handle = fopen('php://stdin', 'r');
        if ($handle === false) {
            return '';
        }
        $input = fgets($handle);
        fclose($handle);

        return $input !== false ? trim($input) : '';
    }

    /**
     * @return string|null null on EOF/failure; only the line terminator is stripped
     */
    protected function readPassword(string $prompt): ?string
    {
        echo $prompt;

        $hidden = false;
        if (DIRECTORY_SEPARATOR !== '\\' && function_exists('shell_exec')) {
            shell_exec('stty -echo 2>/dev/null');
            $hidden = true;
        }

        try {
            $line = fgets(STDIN);
            if ($line === false) {
                return null;
            }

            return preg_replace("/(?:\r\n|\n|\r)\z/", '', $line) ?? $line;
        } finally {
            if ($hidden) {
                shell_exec('stty echo 2>/dev/null');
                echo "\n";
            }
        }
    }

    protected function isValidEmail(string $email): bool
    {
        return filter_var($email, FILTER_VALIDATE_EMAIL) !== false;
    }

    protected function newDbInit(): DbInit
    {
        return new DbInit();
    }

    /**
     * @param array<int, mixed> $args
     */
    protected function newDbMigrate(array $args): DbMigrate
    {
        return new DbMigrate($args);
    }

    protected function ensureDatabaseInitialized(): bool
    {
        ProjectHelper::loadEnv();
        $driver = $this->resolveDriver();

        if ($driver === 'sqlite') {
            // SQLite databases are just files; db:init lazily creates them on first connect.
            return true;
        }

        $pdoRoot = DbConnect::connectAsRoot();
        if ($pdoRoot === null) {
            $this->error("Cannot connect to database server. Please check your database configuration.");
            return false;
        }

        $dbName = is_string($_ENV['DB_NAME'] ?? null) ? $_ENV['DB_NAME'] : '';
        if ($dbName === '') {
            $this->error("Database name not found in environment variables");
            return false;
        }

        try {
            if ($driver === 'pgsql') {
                $stmt = $pdoRoot->prepare("SELECT 1 FROM pg_database WHERE datname = ?");
            } else {
                $stmt = $pdoRoot->prepare("SELECT SCHEMA_NAME FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = ?");
            }
            if ($stmt === false) {
                $this->error("Failed to check if database exists");
                return false;
            }
            $stmt->execute([$dbName]);
            $result = $stmt->fetch();
            $dbExists = $result !== false && is_array($result);

            if ($dbExists) {
                $pdo = DbConnect::connect();
                if ($pdo !== null) {
                    return true;
                }
            }

            $this->warning("Database '{$dbName}' is not initialized.");
            $response = strtolower(trim($this->readInput("Do you want to initialize it now? [Y/n]: ")));

            if ($response === '' || $response === 'y' || $response === 'yes') {
                $this->info("Initializing database...");
                $dbInit = $this->newDbInit();
                if (!$dbInit->execute()) {
                    $this->error("Failed to initialize database");
                    return false;
                }
            } else {
                $this->warning("Database initialization skipped. You can run 'gemvc db:init' later.");
            }

            return true;
        } catch (\Exception $e) {
            $this->error("Error checking database: " . $e->getMessage());
            return false;
        }
    }

    protected function ensureUserTableMigrated(): bool
    {
        ProjectHelper::loadEnv();
        $pdo = DbConnect::connect();
        if ($pdo === null) {
            $this->error("Cannot connect to database to check UserTable");
            return false;
        }

        $driver = $this->resolveDriver();
        $dbName = is_string($_ENV['DB_NAME'] ?? null) ? $_ENV['DB_NAME'] : '';
        try {
            if ($driver === 'pgsql') {
                $stmt = $pdo->prepare("SELECT COUNT(*) as count FROM information_schema.tables WHERE table_schema = current_schema() AND table_name = 'users'");
                $params = [];
            } elseif ($driver === 'sqlite') {
                $stmt = $pdo->prepare("SELECT COUNT(*) as count FROM sqlite_master WHERE type = 'table' AND name = 'users'");
                $params = [];
            } else {
                $stmt = $pdo->prepare("SELECT COUNT(*) as count FROM information_schema.tables WHERE table_schema = ? AND table_name = 'users'");
                $params = [$dbName];
            }

            if ($stmt === false) {
                $this->error("Failed to prepare query to check if users table exists");
                return false;
            }
            $stmt->execute($params);
            $result = $stmt->fetch();
            $count = (is_array($result) && isset($result['count']) && is_numeric($result['count'])) ? (int) $result['count'] : 0;
            $tableExists = $count > 0;
        } catch (\Exception $e) {
            $tableExists = false;
        }

        if ($tableExists) {
            return true;
        }

        $this->warning("UserTable is not migrated. You can migrate it with command: gemvc db:migrate UserTable");
        $response = strtolower(trim($this->readInput("Do you want to migrate it now? [Y/n]: ")));

        if ($response === '' || $response === 'y' || $response === 'yes') {
            $this->info("Migrating UserTable...");
            $dbMigrate = $this->newDbMigrate(['UserTable']);
            if (!$dbMigrate->execute()) {
                $this->error("Failed to migrate UserTable");
                return false;
            }
        } else {
            $this->warning("UserTable migration skipped. You can run 'gemvc db:migrate UserTable' later.");
        }

        return true;
    }

    protected function configureCliDatabaseHost(bool $verbose = true): void
    {
        $currentHost = is_string($_ENV['DB_HOST'] ?? null) ? $_ENV['DB_HOST'] : 'localhost';
        $dockerHostnames = ['db', 'mysql', 'database', 'postgres', 'pgsql'];

        if (!in_array(strtolower($currentHost), $dockerHostnames, true)) {
            return;
        }

        $_ENV['DB_HOST'] = 'localhost';
        putenv('DB_HOST=localhost');
        $_ENV['DB_HOST_CLI_DEV'] = 'localhost';
        putenv('DB_HOST_CLI_DEV=localhost');
        DatabaseManagerFactory::resetInstance();

        if ($verbose) {
            $this->info("Using localhost for database connection (CLI mode)");
        }
    }

    /**
     * Parse a COUNT(*) row into a verified non-negative integer user count.
     *
     * Accepts int 0 and canonical digit strings "0", "1", …
     * Rejects null, bool, float, negative, scientific notation, missing fields.
     *
     * @return int|null null when the payload is unverifiable (fail closed)
     */
    protected function parseVerifiedUserCount(mixed $result): ?int
    {
        if (!is_array($result) || !array_key_exists('count', $result)) {
            return null;
        }

        $raw = $result['count'];
        if (is_int($raw)) {
            return $raw >= 0 ? $raw : null;
        }
        if (is_string($raw) && preg_match('/^(0|[1-9][0-9]*)$/', $raw) === 1) {
            return (int) $raw;
        }

        return null;
    }

    /**
     * Query existing users with fail-closed semantics.
     *
     * @return int|null Verified count, or null when the check cannot be trusted
     */
    protected function queryExistingUserCount(): ?int
    {
        try {
            $pdo = DbConnect::connect();
            if ($pdo === null) {
                return null;
            }

            $stmt = $pdo->prepare('SELECT COUNT(*) as count FROM users');
            if ($stmt === false) {
                return null;
            }

            $executed = $stmt->execute();
            if ($executed !== true) {
                return null;
            }

            $result = $stmt->fetch();

            return $this->parseVerifiedUserCount($result);
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Administrator creation must not proceed unless count is verified as zero.
     *
     * @phpstan-impure Depends on live database state (re-checked after prompts).
     */
    protected function ensureNoExistingUsers(): bool
    {
        $userCount = $this->queryExistingUserCount();
        if ($userCount === null) {
            $this->warning('Could not verify whether users already exist. Aborting administrator creation for safety.');

            return false;
        }

        if ($userCount > 0) {
            $this->warning('Cannot perform this operation: users already exist in the database.');
            $this->warning('This command can only be used when the users table is empty.');

            return false;
        }

        return true;
    }

    /**
     * @return array{name: string, email: string, password: string}|null
     */
    protected function promptAdminDetails(): ?array
    {
        $name = '';
        while ($name === '') {
            $name = $this->readInput("Enter admin name: ");
            if ($name === '') {
                $this->warning("Name cannot be empty. Please try again.");
            }
        }

        $email = '';
        while ($email === '') {
            $email = $this->readInput("Enter admin email: ");
            if ($email === '') {
                $this->warning("Email cannot be empty. Please try again.");
            } elseif (!$this->isValidEmail($email)) {
                $this->warning("Invalid email format. Please try again.");
                $email = '';
            }
        }

        $password = null;
        while ($password === null || $password === '') {
            $password = $this->readPassword('Enter admin password: ');
            if ($password === null) {
                $this->warning('Failed to read password');

                return null;
            }
            if ($password === '') {
                $this->warning('Password cannot be empty. Please try again.');
            }
        }

        $confirmPassword = $this->readPassword('Confirm admin password: ');
        if ($confirmPassword === null || $password !== $confirmPassword) {
            $this->warning('Passwords do not match');

            return null;
        }

        return ['name' => $name, 'email' => $email, 'password' => $password];
    }

    protected function createAdminUser(string $name, string $email, string $password): bool
    {
        ProjectHelper::loadEnv();
        $this->configureCliDatabaseHost(false);

        $userModel = new UserModel();
        $response = $userModel->firstAdminUser($email, $password, $name);

        if ($response->response_code === 201) {
            $this->success("Admin user created successfully!");
            $this->info("Name: {$name}");
            $this->info("Email: {$email}");
            $this->info("Role: admin");

            return true;
        }

        if ($response->response_code === 403) {
            $this->error($response->message ?? "Admin user already exists");
            return false;
        }

        $errorMessage = $response->service_message ?? $response->message ?? "Unknown error";
        $this->error("Failed to create admin user: {$errorMessage}");

        return false;
    }

    public function execute(): bool
    {
        try {
            $this->info("Creating first admin user...");

            ProjectHelper::loadEnv();

            if (!$this->ensureDatabaseInitialized()) {
                return false;
            }

            if (!$this->ensureUserTableMigrated()) {
                return false;
            }

            $this->configureCliDatabaseHost();

            if (!$this->ensureNoExistingUsers()) {
                return false;
            }

            $details = $this->promptAdminDetails();
            if ($details === null) {
                return false;
            }

            // Second fail-closed check immediately before create (narrows TOCTOU; does not eliminate it).
            if (!$this->ensureNoExistingUsers()) {
                return false;
            }

            return $this->createAdminUser($details['name'], $details['email'], $details['password']);
        } catch (\Exception $e) {
            $this->warning('Failed to create admin user');

            return false;
        }
    }
}
