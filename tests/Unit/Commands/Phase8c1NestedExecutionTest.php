<?php

declare(strict_types=1);

namespace Gemvc\CliDev\Tests\Unit\Commands;

use Gemvc\CLI\Commands\DbConnect;
use Gemvc\CLI\Commands\DbInit;
use Gemvc\CLI\Commands\SetAdmin;
use Gemvc\CliDev\Tests\Support\CommandTestCase;
use Gemvc\CliDev\Tests\Support\PdoMock;
use Gemvc\CliDev\Tests\Support\SuppressesCliExit;
use Gemvc\Helper\ProjectHelper;
use ReflectionClass;

/**
 * Phase 8c.1 / F-02: nestable DbInit failure + SetAdmin prerequisite gating.
 *
 * Child commands are production classes (no child exit suppression). Parent
 * SetAdmin may use SuppressesCliExit only so PHPUnit observes return values.
 */
final class Phase8c1NestedExecutionTest extends CommandTestCase
{
    public function testProductionDbInitClassOriginIsCliDev(): void
    {
        $file = (new ReflectionClass(DbInit::class))->getFileName();
        $this->assertIsString($file);
        $this->assertStringContainsString('/src/Commands/DbInit.php', str_replace('\\', '/', $file));
        $this->assertStringNotContainsString('/stubs/', str_replace('\\', '/', $file));
    }

    public function testDbInitMissingNameReturnsFalseAndParentContinues(): void
    {
        // replaceEnv=true avoids stub default DB_NAME=test_db merge.
        ProjectHelper::configure($this->projectRoot, ['DB_DRIVER' => 'mysql'], true);
        unset($_ENV['DB_NAME']);
        putenv('DB_NAME');
        $_ENV['DB_DRIVER'] = 'mysql';

        ob_start();
        echo "BEFORE_INIT\n";
        $ok = (new DbInit())->execute();
        echo 'AFTER_INIT=' . ($ok ? 'true' : 'false') . "\n";
        echo "PARENT_CONTINUED\n";
        $out = (string) ob_get_clean();

        $this->assertFalse($ok);
        $this->assertStringContainsString('AFTER_INIT=false', $out);
        $this->assertStringContainsString('PARENT_CONTINUED', $out);
        $this->assertStringContainsString('Database name not found', $out);
    }

    public function testDbInitRootConnectionFailureReturnsFalseWithoutExiting(): void
    {
        DbConnect::configure(null, null);
        $_ENV['DB_DRIVER'] = 'mysql';
        $_ENV['DB_NAME'] = 'phase8c1_db';

        ob_start();
        echo "BEFORE_INIT\n";
        $ok = (new DbInit())->execute();
        echo 'AFTER_INIT=' . ($ok ? 'true' : 'false') . "\n";
        echo "PARENT_CONTINUED\n";
        $out = (string) ob_get_clean();

        $this->assertFalse($ok);
        $this->assertStringContainsString('PARENT_CONTINUED', $out);
    }

    /**
     * Unit seam: production DbInit execute() with openServerRootConnection() → null.
     * Full production DbConnect::connectAsRoot() refusal path is covered by the library
     * Phase8c1CrossPackageNestedExecutionTest (sibling checkout + real PDO mysql).
     */
    public function testSetAdminDoesNotCreateAdminAfterRealDbInitFailure(): void
    {
        // Root reports DB missing → prompt init → production DbInit with null root seam → soft-fail.
        $rootPdo = PdoMock::create($this, ['SCHEMA_NAME' => []]);
        DbConnect::configure(null, $rootPdo);

        $reachedAdmin = false;
        $initCalls = 0;
        $command = $this->makeSetAdmin(
            $initCalls,
            $reachedAdmin,
            ['Admin', 'admin@example.com'],
            'y',
            'n',
            failDbInitViaNullRoot: true,
        );

        ob_start();
        echo "BEFORE_SETADMIN\n";
        $ok = $command->execute();
        echo 'AFTER_SETADMIN=' . ($ok ? 'true' : 'false') . "\n";
        echo "PARENT_HANDLED_FAILURE\n";
        $out = (string) ob_get_clean();

        $this->assertFalse($ok, $out);
        $this->assertSame(1, $initCalls);
        $this->assertFalse($reachedAdmin);
        $this->assertStringContainsString('PARENT_HANDLED_FAILURE', $out);
        $this->assertStringContainsString('Failed to initialize database', $out);
        $this->assertStringNotContainsString('Admin user created successfully', $out);
    }

    public function testDbInitSuccessStillReturnsTrueWithoutHardExit(): void
    {
        $pdo = PdoMock::create($this);
        DbConnect::configure(null, $pdo);
        $_ENV['DB_DRIVER'] = 'mysql';
        $_ENV['DB_NAME'] = 'phase8c1_ok';

        ob_start();
        $ok = (new DbInit())->execute();
        $out = (string) ob_get_clean();

        $this->assertTrue($ok, $out);
        $this->assertStringContainsString('initialized successfully', $out);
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
        bool $failDbInitViaNullRoot = false,
    ): SetAdmin {
        return new class(
            $initCalls,
            $reachedAdmin,
            $answers,
            $initAnswer,
            $migrateAnswer,
            $failDbInitViaNullRoot,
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
                private bool $failDbInitViaNullRoot,
            ) {
                parent::__construct();
            }

            protected function newDbInit(): DbInit
            {
                $this->initCalls++;
                if ($this->failDbInitViaNullRoot) {
                    // Production DbInit execute(); only the documented root-connection seam returns null.
                    return new class extends DbInit {
                        protected function openServerRootConnection(): ?\PDO
                        {
                            return null;
                        }
                    };
                }

                return new DbInit();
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
}
