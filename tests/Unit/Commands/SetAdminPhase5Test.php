<?php

declare(strict_types=1);

namespace Gemvc\CliDev\Tests\Unit\Commands;

use App\Model\UserModel;
use Gemvc\CLI\Commands\DbConnect;
use Gemvc\CLI\Commands\SetAdmin;
use Gemvc\CliDev\Tests\Support\CommandTestCase;
use Gemvc\CliDev\Tests\Support\PdoMock;
use Gemvc\CliDev\Tests\Support\SuppressesCliExit;
use PHPUnit\Framework\MockObject\MockObject;

/**
 * Phase 5 F-17b fail-closed existing-user verification and second-check behavior.
 */
final class SetAdminPhase5Test extends CommandTestCase
{
    public function testVerifiedZeroAllowsCreation(): void
    {
        DbConnect::configure($this->pdoUsersCount(0), $this->pdoUsersCount(0));
        UserModel::$response = (object) ['response_code' => 201, 'message' => 'ok', 'service_message' => 'ok'];
        UserModel::$createCalls = 0;
        $this->assertTrue($this->adminCommand()->execute());
        $this->assertSame(1, UserModel::$createCalls);
    }

    public function testExistingUsersPreventCreation(): void
    {
        DbConnect::configure($this->pdoUsersCount(2), $this->pdoUsersCount(2));
        UserModel::$createCalls = 0;
        $this->assertFalse($this->adminCommand()->execute());
        $this->assertSame(0, UserModel::$createCalls);
    }

    public function testPrepareFailurePreventsCreation(): void
    {
        DbConnect::configure($this->pdoPrepareFalse(), $this->pdoPrepareFalse());
        UserModel::$createCalls = 0;
        $this->assertFalse($this->adminCommand()->execute());
        $this->assertSame(0, UserModel::$createCalls);
    }

    public function testExecuteFailurePreventsCreation(): void
    {
        DbConnect::configure($this->pdoExecuteFalse(), $this->pdoExecuteFalse());
        UserModel::$createCalls = 0;
        $this->assertFalse($this->adminCommand()->execute());
        $this->assertSame(0, UserModel::$createCalls);
    }

    public function testQueryExceptionPreventsCreation(): void
    {
        DbConnect::configure($this->pdoExecuteThrows(), $this->pdoExecuteThrows());
        UserModel::$createCalls = 0;
        $this->assertFalse($this->adminCommand()->execute());
        $this->assertSame(0, UserModel::$createCalls);
    }

    /**
     * @return list<array{0: mixed}>
     */
    public static function invalidCountProvider(): array
    {
        return [
            [null],
            [true],
            [false],
            [1.5],
            [-1],
            ['01'],
            ['1e2'],
            [' 0'],
            [[]],
            [['count' => null]],
            [['count' => true]],
            [['count' => 1.2]],
            [['count' => -3]],
            [['total' => 0]],
        ];
    }

    /**
     * @dataProvider invalidCountProvider
     */
    public function testInvalidCountPayloadPreventsCreation(mixed $fetchResult): void
    {
        DbConnect::configure($this->pdoFetch($fetchResult), $this->pdoFetch($fetchResult));
        UserModel::$createCalls = 0;
        $this->assertFalse($this->adminCommand()->execute());
        $this->assertSame(0, UserModel::$createCalls);
    }

    public function testAcceptsCanonicalStringZero(): void
    {
        DbConnect::configure($this->pdoFetch(['count' => '0']), $this->pdoFetch(['count' => '0']));
        UserModel::$response = (object) ['response_code' => 201, 'message' => 'ok', 'service_message' => 'ok'];
        UserModel::$createCalls = 0;
        $this->assertTrue($this->adminCommand()->execute());
        $this->assertSame(1, UserModel::$createCalls);
    }

    public function testFirstCheckSucceedsSecondFailsNoCreate(): void
    {
        $command = new class extends SetAdmin {
            use SuppressesCliExit;

            private int $checks = 0;

            protected function ensureDatabaseInitialized(): bool
            {
                return true;
            }

            protected function ensureUserTableMigrated(): bool
            {
                return true;
            }

            protected function configureCliDatabaseHost(bool $verbose = true): void
            {
            }

            protected function ensureNoExistingUsers(): bool
            {
                $this->checks++;

                return $this->checks === 1;
            }

            protected function promptAdminDetails(): ?array
            {
                return ['name' => 'Admin', 'email' => 'admin@example.com', 'password' => 'password123'];
            }

            protected function createAdminUser(string $name, string $email, string $password): bool
            {
                UserModel::$createCalls++;

                return true;
            }
        };

        UserModel::$createCalls = 0;
        ob_start();
        $ok = $command->execute();
        ob_end_clean();
        $this->assertFalse($ok);
        $this->assertSame(0, UserModel::$createCalls);
    }

    public function testBothChecksSucceedSingleCreateInvocation(): void
    {
        $command = new class extends SetAdmin {
            use SuppressesCliExit;

            public int $userChecks = 0;

            protected function ensureDatabaseInitialized(): bool
            {
                return true;
            }

            protected function ensureUserTableMigrated(): bool
            {
                return true;
            }

            protected function configureCliDatabaseHost(bool $verbose = true): void
            {
            }

            protected function ensureNoExistingUsers(): bool
            {
                $this->userChecks++;

                return true;
            }

            protected function promptAdminDetails(): ?array
            {
                return ['name' => 'Admin', 'email' => 'admin@example.com', 'password' => 'password123'];
            }

            protected function createAdminUser(string $name, string $email, string $password): bool
            {
                UserModel::$createCalls++;

                return true;
            }
        };

        UserModel::$createCalls = 0;
        ob_start();
        $ok = $command->execute();
        ob_end_clean();
        $this->assertTrue($ok);
        $this->assertSame(2, $command->userChecks);
        $this->assertSame(1, UserModel::$createCalls);
    }

    public function testParseVerifiedUserCountMatrix(): void
    {
        $command = $this->makeCommand(SetAdmin::class);
        $this->assertSame(0, $this->invokeMethod($command, 'parseVerifiedUserCount', [['count' => 0]]));
        $this->assertSame(0, $this->invokeMethod($command, 'parseVerifiedUserCount', [['count' => '0']]));
        $this->assertSame(3, $this->invokeMethod($command, 'parseVerifiedUserCount', [['count' => 3]]));
        $this->assertSame(3, $this->invokeMethod($command, 'parseVerifiedUserCount', [['count' => '3']]));
        $this->assertNull($this->invokeMethod($command, 'parseVerifiedUserCount', [['count' => 1.5]]));
        $this->assertNull($this->invokeMethod($command, 'parseVerifiedUserCount', [['count' => true]]));
        $this->assertNull($this->invokeMethod($command, 'parseVerifiedUserCount', [null]));
        $this->assertNull($this->invokeMethod($command, 'parseVerifiedUserCount', [['count' => '01']]));
    }

    private function adminCommand(): SetAdmin
    {
        return new class extends SetAdmin {
            use SuppressesCliExit;

            private int $step = 0;

            protected function ensureDatabaseInitialized(): bool
            {
                return true;
            }

            protected function ensureUserTableMigrated(): bool
            {
                return true;
            }

            protected function configureCliDatabaseHost(bool $verbose = true): void
            {
            }

            protected function readInput(string $prompt): string
            {
                return match ($this->step++) {
                    0 => 'Admin',
                    1 => 'admin@example.com',
                    default => 'Admin',
                };
            }

            protected function readPassword(string $prompt): ?string
            {
                return 'password123';
            }
        };
    }

    private function pdoUsersCount(int $count): \PDO&MockObject
    {
        return PdoMock::create($this, [
            'FROM users' => [['count' => $count]],
        ]);
    }

    private function pdoPrepareFalse(): \PDO&MockObject
    {
        /** @var \PDO&MockObject $pdo */
        $pdo = $this->getMockBuilder(\PDO::class)->disableOriginalConstructor()->getMock();
        $pdo->method('prepare')->willReturn(false);

        return $pdo;
    }

    private function pdoExecuteFalse(): \PDO&MockObject
    {
        $stmt = $this->getMockBuilder(\PDOStatement::class)->disableOriginalConstructor()->getMock();
        $stmt->method('execute')->willReturn(false);

        /** @var \PDO&MockObject $pdo */
        $pdo = $this->getMockBuilder(\PDO::class)->disableOriginalConstructor()->getMock();
        $pdo->method('prepare')->willReturn($stmt);

        return $pdo;
    }

    private function pdoExecuteThrows(): \PDO&MockObject
    {
        $stmt = $this->getMockBuilder(\PDOStatement::class)->disableOriginalConstructor()->getMock();
        $stmt->method('execute')->willThrowException(new \RuntimeException('db down'));

        /** @var \PDO&MockObject $pdo */
        $pdo = $this->getMockBuilder(\PDO::class)->disableOriginalConstructor()->getMock();
        $pdo->method('prepare')->willReturn($stmt);

        return $pdo;
    }

    private function pdoFetch(mixed $fetchResult): \PDO&MockObject
    {
        $stmt = $this->getMockBuilder(\PDOStatement::class)->disableOriginalConstructor()->getMock();
        $stmt->method('execute')->willReturn(true);
        $stmt->method('fetch')->willReturn($fetchResult);

        /** @var \PDO&MockObject $pdo */
        $pdo = $this->getMockBuilder(\PDO::class)->disableOriginalConstructor()->getMock();
        $pdo->method('prepare')->willReturn($stmt);

        return $pdo;
    }
}
