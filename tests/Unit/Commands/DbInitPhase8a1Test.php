<?php

declare(strict_types=1);

namespace Gemvc\CliDev\Tests\Unit\Commands;

use Gemvc\CLI\Commands\DbConnect;
use Gemvc\CLI\Commands\DbInit;
use Gemvc\CliDev\Tests\Support\CommandTestCase;
use Gemvc\CliDev\Tests\Support\PdoMock;
use Gemvc\Helper\ProjectHelper;
use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;

/**
 * Phase 8a.1 / F-60: database identifier quoting, validation, PDO::exec false vs 0.
 */
final class DbInitPhase8a1Test extends CommandTestCase
{
    public function testMysqlOrdinaryNameUnchanged(): void
    {
        $command = $this->makeCommand(DbInit::class);
        $this->assertSame(
            'CREATE DATABASE IF NOT EXISTS `my_app`',
            $this->invokeMethod($command, 'buildCreateDatabaseSql', ['my_app'])
        );
    }

    #[DataProvider('mysqlSupportedNamesProvider')]
    public function testMysqlSupportedNamesAreQuoted(string $name, string $expectedSql): void
    {
        $command = $this->makeCommand(DbInit::class);
        $this->assertSame($expectedSql, $this->invokeMethod($command, 'buildCreateDatabaseSql', [$name]));
        $this->assertNull($this->invokeMethod($command, 'validateServerDatabaseName', [$name]));
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function mysqlSupportedNamesProvider(): array
    {
        return [
            'hyphen' => ['my-app', 'CREATE DATABASE IF NOT EXISTS `my-app`'],
            'leading_digit' => ['9lives', 'CREATE DATABASE IF NOT EXISTS `9lives`'],
            'space' => ['my app', 'CREATE DATABASE IF NOT EXISTS `my app`'],
            'non_ascii' => ['données', 'CREATE DATABASE IF NOT EXISTS `données`'],
            'internal_spaces_unicode' => ['my données', 'CREATE DATABASE IF NOT EXISTS `my données`'],
            'leading_space' => [' foo', 'CREATE DATABASE IF NOT EXISTS ` foo`'],
            'embedded_backtick' => ['foo`bar', 'CREATE DATABASE IF NOT EXISTS `foo``bar`'],
        ];
    }

    public function testMysqlCraftedBoundaryCannotSplitStatements(): void
    {
        $command = $this->makeCommand(DbInit::class);
        $evil = 'x`; DROP TABLE users; --';
        $sql = $this->invokeMethod($command, 'buildCreateDatabaseSql', [$evil]);

        $this->assertSame('CREATE DATABASE IF NOT EXISTS `x``; DROP TABLE users; --`', $sql);
        $this->assertSame(1, substr_count($sql, 'CREATE DATABASE'));
        // Opening delimiter is not closed before the payload; only doubled backticks appear inside.
        $this->assertMatchesRegularExpression(
            '/^CREATE DATABASE IF NOT EXISTS `([^`]|``)*`$/',
            $sql
        );
        $this->assertNull($this->invokeMethod($command, 'validateServerDatabaseName', [$evil]));
    }

    public function testMysqlEmptyAndNulRejected(): void
    {
        $command = $this->makeCommand(DbInit::class);
        $this->assertSame(
            'Database name cannot be empty',
            $this->invokeMethod($command, 'validateServerDatabaseName', [''])
        );
        $this->assertSame(
            'Database name contains unsupported NUL bytes',
            $this->invokeMethod($command, 'validateServerDatabaseName', ["ok\0evil"])
        );
    }

    public function testMysqlOverlongNameRejected(): void
    {
        $command = $this->makeCommand(DbInit::class);
        $name = str_repeat('a', 65);
        $this->assertNotNull($this->invokeMethod($command, 'validateServerDatabaseName', [$name]));
    }

    public function testMysqlTrailingSpaceRejected(): void
    {
        $command = $this->makeCommand(DbInit::class);
        $this->assertSame(
            'MySQL database name cannot end with a space character',
            $this->invokeMethod($command, 'validateServerDatabaseName', ['foo '])
        );
        $this->assertSame(
            'MySQL database name cannot end with a space character',
            $this->invokeMethod($command, 'validateServerDatabaseName', ["bar\t"])
        );
    }

    public function testMysqlInvalidUtf8AndSupplementaryRejected(): void
    {
        $command = $this->makeCommand(DbInit::class);
        $invalidUtf8 = "bad\x80name";
        $this->assertSame(
            'Database name contains invalid UTF-8',
            $this->invokeMethod($command, 'validateServerDatabaseName', [$invalidUtf8])
        );
        // U+1F600 😀 is outside the BMP — forbidden in MySQL identifiers.
        $this->assertSame(
            'MySQL database name cannot contain Unicode supplementary characters',
            $this->invokeMethod($command, 'validateServerDatabaseName', ['db😀'])
        );
    }

    public function testMysqlMultibyteLengthBoundaries(): void
    {
        $command = $this->makeCommand(DbInit::class);
        $exact64 = str_repeat('字', 64);
        $over65 = str_repeat('字', 65);
        $this->assertSame(64, mb_strlen($exact64, 'UTF-8'));
        $this->assertNull($this->invokeMethod($command, 'validateServerDatabaseName', [$exact64]));
        $this->assertNotNull($this->invokeMethod($command, 'validateServerDatabaseName', [$over65]));
        $this->assertSame(
            'CREATE DATABASE IF NOT EXISTS `' . $exact64 . '`',
            $this->invokeMethod($command, 'buildCreateDatabaseSql', [$exact64])
        );
    }

    public function testPostgresOrdinaryAndEmbeddedQuotes(): void
    {
        ProjectHelper::configure($this->projectRoot, [
            'DB_NAME' => 'test_db',
            'DB_HOST' => 'localhost',
            'DB_DRIVER' => 'pgsql',
        ]);
        ProjectHelper::loadEnv();

        $command = $this->makeCommand(DbInit::class);
        $this->assertSame(
            'CREATE DATABASE "my_app"',
            $this->invokeMethod($command, 'buildCreateDatabaseSql', ['my_app'])
        );
        $this->assertSame(
            'CREATE DATABASE "foo""bar"',
            $this->invokeMethod($command, 'buildCreateDatabaseSql', ['foo"bar'])
        );
        $this->assertNull($this->invokeMethod($command, 'validateServerDatabaseName', ['my-app']));
        $this->assertNull($this->invokeMethod($command, 'validateServerDatabaseName', ['9lives']));
        $this->assertNull($this->invokeMethod($command, 'validateServerDatabaseName', ['données']));
    }

    public function testPostgresEmptyNulAndOverlongRejected(): void
    {
        ProjectHelper::configure($this->projectRoot, [
            'DB_NAME' => 'test_db',
            'DB_DRIVER' => 'pgsql',
        ]);
        ProjectHelper::loadEnv();

        $command = $this->makeCommand(DbInit::class);
        $this->assertNotNull($this->invokeMethod($command, 'validateServerDatabaseName', ['']));
        $this->assertNotNull($this->invokeMethod($command, 'validateServerDatabaseName', ["a\0b"]));
        $this->assertStringContainsString(
            'NAMEDATALEN',
            (string) $this->invokeMethod($command, 'validateServerDatabaseName', [str_repeat('b', 64)])
        );
        $this->assertSame(
            'Database name contains invalid UTF-8',
            $this->invokeMethod($command, 'validateServerDatabaseName', ["bad\x80name"])
        );
    }

    public function testPostgresMultibyteByteLengthBoundaries(): void
    {
        ProjectHelper::configure($this->projectRoot, [
            'DB_NAME' => 'test_db',
            'DB_DRIVER' => 'pgsql',
        ]);
        ProjectHelper::loadEnv();

        $command = $this->makeCommand(DbInit::class);
        // U+5B57 字 is 3 UTF-8 bytes → 21 × 3 = 63 bytes (exact standard limit).
        $exact63 = str_repeat('字', 21);
        $over66 = str_repeat('字', 22);
        $this->assertSame(63, strlen($exact63));
        $this->assertSame(66, strlen($over66));
        $this->assertNull($this->invokeMethod($command, 'validateServerDatabaseName', [$exact63]));
        $this->assertNotNull($this->invokeMethod($command, 'validateServerDatabaseName', [$over66]));
        $this->assertSame(
            'CREATE DATABASE "' . $exact63 . '"',
            $this->invokeMethod($command, 'buildCreateDatabaseSql', [$exact63])
        );
        // PostgreSQL quoted identifiers may include trailing spaces / emoji (unlike MySQL).
        $this->assertNull($this->invokeMethod($command, 'validateServerDatabaseName', ['foo ']));
        $this->assertNull($this->invokeMethod($command, 'validateServerDatabaseName', ['db😀']));
    }

    public function testExecZeroIsSuccess(): void
    {
        $pdo = $this->createMock(PDO::class);
        $pdo->expects($this->once())->method('exec')
            ->with('CREATE DATABASE IF NOT EXISTS `test_db`')
            ->willReturn(0);

        $command = $this->makeCommand(DbInit::class);
        $this->invokeMethod($command, 'initializeDatabase', [$pdo, 'test_db']);
    }

    public function testExecFalseIsFailure(): void
    {
        $pdo = $this->createMock(PDO::class);
        $pdo->method('exec')->willReturn(false);

        $command = $this->makeCommand(DbInit::class);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('PDO::exec returned false');
        $this->invokeMethod($command, 'initializeDatabase', [$pdo, 'test_db']);
    }

    public function testExecExceptionPropagatesToExecuteFailureWithoutSuccess(): void
    {
        $pdo = $this->createMock(PDO::class);
        $pdo->method('exec')->willThrowException(new PDOException('simulated'));

        DbConnect::configure(null, $pdo);
        $command = $this->makeCommand(DbInit::class);

        ob_start();
        $ok = $command->execute();
        $out = (string) ob_get_clean();

        $this->assertFalse($ok);
        $this->assertStringContainsString('Failed to initialize database', $out);
        $this->assertStringNotContainsString('initialized successfully', $out);
    }

    public function testExecuteFailsWhenPdoExecReturnsFalseWithoutSuccess(): void
    {
        $pdo = $this->createMock(PDO::class);
        $pdo->method('exec')->willReturn(false);

        DbConnect::configure(null, $pdo);
        $command = $this->makeCommand(DbInit::class);

        ob_start();
        $ok = $command->execute();
        $out = (string) ob_get_clean();

        $this->assertFalse($ok);
        $this->assertStringContainsString('Failed to initialize database', $out);
        $this->assertStringContainsString('PDO::exec returned false', $out);
        $this->assertStringNotContainsString('initialized successfully', $out);
    }

    public function testInvalidNameExecuteFailsWithoutSuccess(): void
    {
        ProjectHelper::configure($this->projectRoot, [
            'DB_NAME' => 'placeholder',
            'DB_DRIVER' => 'mysql',
            'DB_HOST' => 'localhost',
        ]);
        ProjectHelper::loadEnv();
        DbConnect::configure(null, PdoMock::create($this));

        // Env files cannot embed NUL; override resolve after loadProjectEnv inside execute.
        $command = new class extends DbInit {
            protected function resolveDatabaseName(): ?string
            {
                return "bad\0name";
            }
        };

        ob_start();
        $ok = $command->execute();
        $out = (string) ob_get_clean();

        $this->assertFalse($ok);
        $this->assertStringContainsString('NUL', $out);
        $this->assertStringNotContainsString('initialized successfully', $out);
    }

    public function testProtectedSignaturesUnchanged(): void
    {
        $build = new ReflectionMethod(DbInit::class, 'buildCreateDatabaseSql');
        $this->assertTrue($build->isProtected());
        $this->assertSame(1, $build->getNumberOfParameters());
        $this->assertSame('string', (string) $build->getReturnType());

        $init = new ReflectionMethod(DbInit::class, 'initializeDatabase');
        $this->assertTrue($init->isProtected());
        $this->assertSame(2, $init->getNumberOfParameters());
        $this->assertSame('void', (string) $init->getReturnType());
    }

    public function testSubclassOverridesRemainReachable(): void
    {
        $pdo = $this->createMock(PDO::class);
        $pdo->method('exec')->willReturn(1);

        $sqlCalls = 0;
        $initCalls = 0;
        $cmd = new class($sqlCalls, $initCalls) extends DbInit {
            private int $sqlCalls;
            private int $initCalls;

            public function __construct(int &$sqlCalls, int &$initCalls)
            {
                parent::__construct();
                $this->sqlCalls = &$sqlCalls;
                $this->initCalls = &$initCalls;
            }

            protected function buildCreateDatabaseSql(string $dbName): string
            {
                $this->sqlCalls++;

                return parent::buildCreateDatabaseSql($dbName);
            }

            protected function initializeDatabase(PDO $pdo, string $dbName): void
            {
                $this->initCalls++;
                parent::initializeDatabase($pdo, $dbName);
            }
        };

        $this->invokeMethod($cmd, 'initializeDatabase', [$pdo, 'my_app']);
        $this->assertSame(1, $sqlCalls);
        $this->assertSame(1, $initCalls);
    }
}
