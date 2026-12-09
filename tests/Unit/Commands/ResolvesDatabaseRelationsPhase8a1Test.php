<?php

declare(strict_types=1);

namespace Gemvc\CliDev\Tests\Unit\Commands;

use Gemvc\CLI\Commands\DbDescribe;
use Gemvc\CLI\Commands\DbDrop;
use Gemvc\CLI\Commands\DbList;
use Gemvc\CLI\Commands\ResolvesDatabaseEnvironment;
use Gemvc\CLI\Commands\ResolvesDatabaseRelations;
use Gemvc\CliDev\Tests\Support\CommandTestCase;
use PDO;
use PHPUnit\Framework\MockObject\MockObject;
use ReflectionClass;

/**
 * Phase 8a.1: adjacent MySQL schema identifier quoting in ResolvesDatabaseRelations.
 */
final class ResolvesDatabaseRelationsPhase8a1Test extends CommandTestCase
{
    public function testShowFullTablesQuotesEmbeddedBackticks(): void
    {
        $sqlSeen = null;
        /** @var PDO&MockObject $pdo */
        $pdo = $this->createMock(PDO::class);
        $pdo->expects($this->once())->method('query')->willReturnCallback(
            function (string $sql) use (&$sqlSeen) {
                $sqlSeen = $sql;
                $stmt = $this->createMock(\PDOStatement::class);
                $stmt->method('fetchAll')->willReturn([]);

                return $stmt;
            }
        );

        $harness = $this->makeRelationsHarness('mysql');
        $result = $this->invokeMethod($harness, 'fetchRelations', [$pdo, 'foo`bar']);

        $this->assertSame([], $result);
        $this->assertSame('SHOW FULL TABLES FROM `foo``bar`', $sqlSeen);
    }

    public function testShowFullTablesOrdinaryNameUnchangedSemantics(): void
    {
        $sqlSeen = null;
        /** @var PDO&MockObject $pdo */
        $pdo = $this->createMock(PDO::class);
        $pdo->expects($this->once())->method('query')->willReturnCallback(
            function (string $sql) use (&$sqlSeen) {
                $sqlSeen = $sql;
                $stmt = $this->createMock(\PDOStatement::class);
                $stmt->method('fetchAll')->willReturn([
                    ['users', 'BASE TABLE'],
                ]);

                return $stmt;
            }
        );

        $harness = $this->makeRelationsHarness('mysql');
        $result = $this->invokeMethod($harness, 'fetchRelations', [$pdo, 'test_db']);

        $this->assertSame('SHOW FULL TABLES FROM `test_db`', $sqlSeen);
        $this->assertSame([['name' => 'users', 'kind' => 'table']], $result);
    }

    public function testShowFullTablesRejectsNulDatabaseName(): void
    {
        /** @var PDO&MockObject $pdo */
        $pdo = $this->createMock(PDO::class);
        $pdo->expects($this->never())->method('query');

        $harness = $this->makeRelationsHarness('mysql');
        $result = $this->invokeMethod($harness, 'fetchRelations', [$pdo, "bad\0"]);

        $this->assertFalse($result);
    }

    public function testDropRelationSqlUsesSharedQuoting(): void
    {
        $harness = $this->makeRelationsHarness('mysql');
        $this->assertSame(
            'DROP TABLE `foo``bar`',
            $this->invokeMethod($harness, 'dropRelationSql', ['foo`bar', 'table'])
        );

        $pg = $this->makeRelationsHarness('pgsql');
        $this->assertSame(
            'DROP VIEW "foo""bar"',
            $this->invokeMethod($pg, 'dropRelationSql', ['foo"bar', 'view'])
        );
    }

    public function testRelationsConsumersExposeSharedQuotingAndValidation(): void
    {
        foreach ([DbList::class, DbDescribe::class, DbDrop::class] as $class) {
            $ref = new ReflectionClass($class);
            $this->assertTrue($ref->hasMethod('quoteSqlIdentifier'), $class);
            $this->assertTrue($ref->hasMethod('validateServerDatabaseName'), $class);
            $this->assertTrue($ref->getMethod('quoteSqlIdentifier')->isProtected(), $class);
            $this->assertTrue($ref->getMethod('validateServerDatabaseName')->isProtected(), $class);

            $traits = $ref->getTraitNames();
            $this->assertContains(ResolvesDatabaseEnvironment::class, $traits, $class);
            $this->assertContains(ResolvesDatabaseRelations::class, $traits, $class);
        }
    }

    private function makeRelationsHarness(string $driver): object
    {
        return new class($driver) {
            use ResolvesDatabaseEnvironment;
            use ResolvesDatabaseRelations;

            public function __construct(private string $forcedDriver)
            {
            }

            protected function resolveDriver(): string
            {
                return $this->forcedDriver;
            }
        };
    }
}
