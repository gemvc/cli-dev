<?php

declare(strict_types=1);

namespace Gemvc\CliDev\Tests\Unit\Commands;

use App\Model\UserModel;
use Gemvc\CLI\Commands\DbConnect;
use Gemvc\CLI\Commands\DbInit;
use Gemvc\CLI\Commands\DbMigrate;
use Gemvc\CLI\Commands\SetAdmin;
use Gemvc\CliDev\Tests\Support\CommandTestCase;
use Gemvc\CliDev\Tests\Support\Commands\TestableDbMigrate;
use Gemvc\CliDev\Tests\Support\PdoMock;
use Gemvc\CliDev\Tests\Support\SuppressesCliExit;

/**
 * Phase 1b SetAdmin nested orchestration (F-20).
 *
 * Nested DbInit uses the real production class (no success() override).
 */
final class SetAdminPhase1bTest extends CommandTestCase
{
    public function testN05SetAdminWithExistingDatabaseSkipsInit(): void
    {
        $pdo = $this->pdoReady(userCount: 0, usersTableExists: true);
        DbConnect::configure($pdo, $pdo);
        UserModel::$response = (object) ['response_code' => 201, 'message' => 'ok', 'service_message' => 'ok'];

        $initCalls = 0;
        $reachedAdmin = false;
        $command = $this->makeSetAdmin(
            initCalls: $initCalls,
            reachedAdmin: $reachedAdmin,
            answers: ['Admin', 'admin@example.com'],
            initAnswer: 'n',
            migrateAnswer: 'n',
        );

        ob_start();
        $ok = $command->execute();
        ob_end_clean();
        $this->assertTrue($ok);
        $this->assertSame(0, $initCalls);
        $this->assertTrue($reachedAdmin);
    }

    public function testN06SetAdminRequiresDatabaseCreationNestedDbInitReturns(): void
    {
        $rootPdo = PdoMock::create($this, ['SCHEMA_NAME' => []]);
        $appPdo = $this->pdoReady(userCount: 0, usersTableExists: true);
        DbConnect::configure($appPdo, $rootPdo);
        UserModel::$response = (object) ['response_code' => 201, 'message' => 'ok', 'service_message' => 'ok'];

        $reachedAdmin = false;
        $initCalls = 0;
        $command = $this->makeSetAdmin(
            initCalls: $initCalls,
            reachedAdmin: $reachedAdmin,
            answers: ['Admin', 'admin@example.com'],
            initAnswer: 'y',
            migrateAnswer: 'n',
            useRealDbInit: true,
        );

        ob_start();
        $ok = $command->execute();
        $out = (string) ob_get_clean();

        $this->assertTrue($ok, $out);
        $this->assertSame(1, $initCalls);
        $this->assertTrue($reachedAdmin, 'Admin creation must run after nested DbInit returns');
        $this->assertStringContainsString('initialized successfully', $out);
    }

    public function testN07SetAdminRequiresUserTableMigration(): void
    {
        $pdo = PdoMock::create($this, [
            'SCHEMA_NAME' => [['SCHEMA_NAME' => 'test_db']],
            'table_schema = ? AND table_name' => [],
            'FROM users' => [['count' => 0]],
        ]);
        DbConnect::configure($pdo, $pdo);
        DbMigrate::$executeResult = true;
        UserModel::$response = (object) ['response_code' => 201, 'message' => 'ok', 'service_message' => 'ok'];

        $reachedAdmin = false;
        $initCalls = 0;
        $command = $this->makeSetAdmin(
            initCalls: $initCalls,
            reachedAdmin: $reachedAdmin,
            answers: ['Admin', 'admin@example.com'],
            initAnswer: 'n',
            migrateAnswer: 'y',
            useTestableMigrate: true,
        );

        ob_start();
        $ok = $command->execute();
        ob_end_clean();
        $this->assertTrue($ok);
        $this->assertTrue($reachedAdmin);
    }

    public function testN08SetAdminRequiresBothInitAndMigrate(): void
    {
        $rootPdo = PdoMock::create($this, ['SCHEMA_NAME' => []]);
        $appPdo = PdoMock::create($this, [
            'SCHEMA_NAME' => [['SCHEMA_NAME' => 'test_db']],
            'table_schema = ? AND table_name' => [],
            'FROM users' => [['count' => 0]],
        ]);
        DbConnect::configure($appPdo, $rootPdo);
        DbMigrate::$executeResult = true;
        UserModel::$response = (object) ['response_code' => 201, 'message' => 'ok', 'service_message' => 'ok'];

        $reachedAdmin = false;
        $initCalls = 0;
        $command = $this->makeSetAdmin(
            initCalls: $initCalls,
            reachedAdmin: $reachedAdmin,
            answers: ['Admin', 'admin@example.com'],
            initAnswer: 'y',
            migrateAnswer: 'y',
            useRealDbInit: true,
            useTestableMigrate: true,
        );

        ob_start();
        $ok = $command->execute();
        $out = (string) ob_get_clean();
        $this->assertTrue($ok, $out);
        $this->assertTrue($reachedAdmin);
        $this->assertStringContainsString('initialized successfully', $out);
    }

    public function testN09NestedDbInitFailureDoesNotCreateAdmin(): void
    {
        DbConnect::configure(null, null);
        $reachedAdmin = false;
        $initCalls = 0;
        $command = $this->makeSetAdmin(
            initCalls: $initCalls,
            reachedAdmin: $reachedAdmin,
            answers: ['Admin', 'admin@example.com'],
        );

        ob_start();
        $ok = $command->execute();
        ob_end_clean();
        $this->assertFalse($ok);
        $this->assertFalse($reachedAdmin);
    }

    public function testN10NestedMigrateFailureDoesNotCreateAdmin(): void
    {
        $pdo = PdoMock::create($this, [
            'SCHEMA_NAME' => [['SCHEMA_NAME' => 'test_db']],
            'table_schema = ? AND table_name' => [],
            'FROM users' => [['count' => 0]],
        ]);
        DbConnect::configure($pdo, $pdo);
        DbMigrate::$executeResult = false;

        $reachedAdmin = false;
        $initCalls = 0;
        $command = $this->makeSetAdmin(
            initCalls: $initCalls,
            reachedAdmin: $reachedAdmin,
            answers: ['Admin', 'admin@example.com'],
            migrateAnswer: 'y',
            useTestableMigrate: true,
        );

        ob_start();
        $ok = $command->execute();
        ob_end_clean();
        $this->assertFalse($ok);
        $this->assertFalse($reachedAdmin);
    }

    public function testN11SuccessfulAdminCreationAfterNestedCommands(): void
    {
        $rootPdo = PdoMock::create($this, ['SCHEMA_NAME' => []]);
        $appPdo = PdoMock::create($this, [
            'SCHEMA_NAME' => [['SCHEMA_NAME' => 'test_db']],
            'table_schema = ? AND table_name' => [],
            'FROM users' => [['count' => 0]],
        ]);
        DbConnect::configure($appPdo, $rootPdo);
        DbMigrate::$executeResult = true;
        UserModel::$response = (object) ['response_code' => 201, 'message' => 'ok', 'service_message' => 'ok'];

        $reachedAdmin = false;
        $initCalls = 0;
        $command = $this->makeSetAdmin(
            initCalls: $initCalls,
            reachedAdmin: $reachedAdmin,
            answers: ['Admin', 'admin@example.com'],
            initAnswer: 'y',
            migrateAnswer: 'y',
            useRealDbInit: true,
            useTestableMigrate: true,
        );

        ob_start();
        $ok = $command->execute();
        $out = (string) ob_get_clean();
        $this->assertTrue($ok, $out);
        $this->assertTrue($reachedAdmin);
        $this->assertStringContainsString('Admin user created successfully', $out);
    }

    /**
     * N12: nested migrate soft-failure must not print admin success or run privileged create.
     */
    public function testN12NestedFailureDoesNotEmitAdminSuccessOrCreateUser(): void
    {
        $pdo = PdoMock::create($this, [
            'SCHEMA_NAME' => [['SCHEMA_NAME' => 'test_db']],
            'table_schema = ? AND table_name' => [],
            'FROM users' => [['count' => 0]],
        ]);
        DbConnect::configure($pdo, $pdo);
        DbMigrate::$executeResult = false;
        UserModel::$response = (object) ['response_code' => 201, 'message' => 'should-not-run', 'service_message' => 'x'];

        $reachedAdmin = false;
        $initCalls = 0;
        $command = $this->makeSetAdmin(
            initCalls: $initCalls,
            reachedAdmin: $reachedAdmin,
            answers: ['Admin', 'admin@example.com'],
            migrateAnswer: 'y',
            useTestableMigrate: true,
        );

        ob_start();
        $ok = $command->execute();
        $out = (string) ob_get_clean();
        $this->assertFalse($ok);
        $this->assertFalse($reachedAdmin);
        $this->assertStringNotContainsString('Admin user created successfully', $out);
        $this->assertStringNotContainsString('should-not-run', $out);
    }

    /**
     * @param list<string> $answers
     */
    private function makeSetAdmin(
        int &$initCalls,
        bool &$reachedAdmin,
        array $answers,
        string $initAnswer = 'n',
        string $migrateAnswer = 'n',
        bool $useRealDbInit = false,
        bool $useTestableMigrate = false,
    ): SetAdmin {
        return new class(
            $initCalls,
            $reachedAdmin,
            $answers,
            $initAnswer,
            $migrateAnswer,
            $useRealDbInit,
            $useTestableMigrate,
        ) extends SetAdmin {
            use SuppressesCliExit;

            private int $step = 0;

            /**
             * @param list<string> $answers
             */
            public function __construct(
                private int &$initCalls,
                private bool &$reachedAdmin,
                private array $answers,
                private string $initAnswer,
                private string $migrateAnswer,
                private bool $useRealDbInit,
                private bool $useTestableMigrate,
            ) {
                parent::__construct();
            }

            protected function newDbInit(): DbInit
            {
                $this->initCalls++;
                return new DbInit();
            }

            protected function newDbMigrate(array $args): DbMigrate
            {
                if ($this->useTestableMigrate) {
                    return new TestableDbMigrate($args);
                }
                return parent::newDbMigrate($args);
            }

            protected function createAdminUser(string $name, string $email, string $password): bool
            {
                $this->reachedAdmin = true;
                return parent::createAdminUser($name, $email, $password);
            }

            protected function readInput(string $prompt): string
            {
                if (str_contains($prompt, 'initialize')) {
                    return $this->initAnswer;
                }
                if (str_contains($prompt, 'migrate')) {
                    return $this->migrateAnswer;
                }
                return $this->answers[$this->step++] ?? 'Admin';
            }

            protected function readPassword(string $prompt): string
            {
                return 'password123';
            }
        };
    }

    private function pdoReady(int $userCount, bool $usersTableExists): \PDO
    {
        return PdoMock::create($this, [
            'SCHEMA_NAME' => [['SCHEMA_NAME' => 'test_db']],
            'table_schema = ? AND table_name' => $usersTableExists ? [['count' => 1]] : [],
            'FROM users' => [['count' => $userCount]],
        ]);
    }
}
