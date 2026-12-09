<?php

namespace Gemvc\CLI\Commands;

use Gemvc\CLI\Command;
use Gemvc\CLI\Commands\DbConnect;

class DbInit extends Command
{
    use ResolvesDatabaseEnvironment;

    public function execute(): bool
    {
        $this->loadProjectEnv();

        try {
            $this->info("Initializing database...");
            $pdo = DbConnect::connectAsRoot();
            if (!$pdo) {
                return false;
            }

            $dbName = $this->resolveDatabaseName();
            if ($dbName === null) {
                $this->error("Database name not found in environment variables");
                return false;
            }

            $this->initializeDatabase($pdo, $dbName);
            // Non-terminating: allows nested use from SetAdmin (F-20); dispatcher maps execute() bool to exit code.
            $this->success("Database '{$dbName}' initialized successfully!", false);

            return true;
        } catch (\Exception $e) {
            $this->error("Failed to initialize database: " . $e->getMessage());
            return false;
        }
    }

    protected function buildCreateDatabaseSql(string $dbName): string
    {
        $driver = $this->resolveDriver();

        if ($driver === 'pgsql') {
            $escaped = str_replace('"', '""', $dbName);
            return "CREATE DATABASE \"{$escaped}\"";
        }

        return "CREATE DATABASE IF NOT EXISTS `{$dbName}`";
    }

    protected function initializeDatabase(\PDO $pdo, string $dbName): void
    {
        $driver = $this->resolveDriver();

        if ($driver === 'pgsql') {
            $stmt = $pdo->prepare("SELECT 1 FROM pg_database WHERE datname = :dbName");
            $stmt->execute([':dbName' => $dbName]);

            if ($stmt->fetchColumn() !== false) {
                return;
            }
        } elseif ($driver === 'sqlite') {
            return;
        }

        $pdo->exec($this->buildCreateDatabaseSql($dbName));
    }
}
