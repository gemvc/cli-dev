<?php

declare(strict_types=1);

namespace Gemvc\CliDev\Tests\Unit\Commands;

use Gemvc\CLI\Commands\DbConnect;
use Gemvc\CLI\Commands\DbInit;
use Gemvc\CliDev\Tests\Support\CommandTestCase;
use Gemvc\CliDev\Tests\Support\PdoMock;

final class DbInitTest extends CommandTestCase
{
    public function testInitializeDatabase(): void
    {
        $pdo = PdoMock::create($this);
        DbConnect::configure(null, $pdo);

        $command = $this->makeCommand(DbInit::class);
        $this->assertTrue($command->execute());
    }

    public function testFailsWhenRootConnectionMissing(): void
    {
        DbConnect::configure(null, null);

        $command = $this->makeCommand(DbInit::class);
        $this->assertFalse($command->execute());
    }

    public function testFailsWhenDatabaseNameMissing(): void
    {
        $pdo = PdoMock::create($this);
        DbConnect::configure(null, $pdo);
        \Gemvc\Helper\ProjectHelper::configure($this->projectRoot, [], true);
        unset($_ENV['DB_NAME']);
        putenv('DB_NAME');

        $command = $this->makeCommand(DbInit::class);
        $this->assertFalse($command->execute());
    }

    public function testResolveDatabaseName(): void
    {
        \Gemvc\Helper\ProjectHelper::loadEnv();
        $command = $this->makeCommand(DbInit::class);
        $this->assertSame('test_db', $this->invokeMethod($command, 'resolveDatabaseName'));
    }

    public function testBuildCreateDatabaseSql(): void
    {
        $command = $this->makeCommand(DbInit::class);
        $this->assertSame(
            'CREATE DATABASE IF NOT EXISTS `my_app`',
            $this->invokeMethod($command, 'buildCreateDatabaseSql', ['my_app'])
        );
    }

    public function testInitializeDatabaseExecutesSql(): void
    {
        $pdo = PdoMock::create($this);
        $command = $this->makeCommand(DbInit::class);
        $this->invokeMethod($command, 'initializeDatabase', [$pdo, 'test_db']);

        $this->assertTrue(true);
    }

    public function testBuildCreateDatabaseSqlOnPostgres(): void
    {
        \Gemvc\Helper\ProjectHelper::configure($this->projectRoot, [
            'DB_NAME' => 'test_db',
            'DB_HOST' => 'localhost',
            'DB_DRIVER' => 'pgsql',
        ]);
        \Gemvc\Helper\ProjectHelper::loadEnv();

        $command = $this->makeCommand(DbInit::class);
        $this->assertSame(
            'CREATE DATABASE "my_app"',
            $this->invokeMethod($command, 'buildCreateDatabaseSql', ['my_app'])
        );
    }

    public function testInitializeDatabaseSkipsCreateWhenPostgresDatabaseExists(): void
    {
        \Gemvc\Helper\ProjectHelper::configure($this->projectRoot, [
            'DB_NAME' => 'test_db',
            'DB_HOST' => 'localhost',
            'DB_DRIVER' => 'pgsql',
        ]);
        \Gemvc\Helper\ProjectHelper::loadEnv();

        $pdo = PdoMock::create($this, [
            'pg_database' => 1,
        ]);
        $command = $this->makeCommand(DbInit::class);
        $this->invokeMethod($command, 'initializeDatabase', [$pdo, 'test_db']);

        $this->assertTrue(true);
    }

    public function testSqliteExecuteUsesDedicatedPathNotServerInitialize(): void
    {
        mkdir($this->projectRoot . '/database', 0777, true);
        \Gemvc\Helper\ProjectHelper::configure($this->projectRoot, [
            'DB_NAME' => 'database/legacy.sqlite',
            'DB_DRIVER' => 'sqlite',
        ]);
        \Gemvc\Helper\ProjectHelper::loadEnv();
        putenv('DB_DRIVER=sqlite');
        $_ENV['DB_DRIVER'] = 'sqlite';
        DbConnect::configure(null, null);

        $serverInit = 0;
        $cmd = new class($serverInit) extends DbInit {
            private int $serverInit;

            public function __construct(int &$serverInit)
            {
                parent::__construct();
                $this->serverInit = &$serverInit;
            }

            protected function initializeDatabase(\PDO $pdo, string $dbName): void
            {
                $this->serverInit++;
                parent::initializeDatabase($pdo, $dbName);
            }
        };

        ob_start();
        $ok = $cmd->execute();
        ob_end_clean();

        $this->assertTrue($ok);
        $this->assertSame(0, $serverInit);
        $this->assertFileExists($this->projectRoot . '/database/legacy.sqlite');
    }
}
