<?php

declare(strict_types=1);

namespace Gemvc\CliDev\Tests\Unit\Commands;

use Gemvc\CLI\Commands\DbConnect;
use Gemvc\CLI\Commands\DbInit;
use Gemvc\CliDev\Tests\Support\CommandTestCase;
use Gemvc\CliDev\Tests\Support\PdoMock;
use Gemvc\Helper\ProjectHelper;
use PDO;

final class DbInitSqliteTest extends CommandTestCase
{
    /** @var list<string> */
    private array $extraCleanup = [];

    protected function setUp(): void
    {
        parent::setUp();
        mkdir($this->projectRoot . '/database', 0777, true);
        ProjectHelper::configure($this->projectRoot, [
            'DB_DRIVER' => 'sqlite',
            'DB_NAME' => 'database/gemvc.sqlite',
        ]);
        putenv('DB_DRIVER=sqlite');
        $_ENV['DB_DRIVER'] = 'sqlite';
        DbConnect::configure(null, null);
    }

    protected function tearDown(): void
    {
        foreach ($this->extraCleanup as $path) {
            if (is_link($path) || is_file($path)) {
                @unlink($path);
            } elseif (is_dir($path)) {
                $this->removeDirectory($path);
            }
        }
        $this->extraCleanup = [];
        parent::tearDown();
    }

    public function testFreshOnDiskCreateAndSchemaVerification(): void
    {
        $path = $this->projectRoot . '/database/gemvc.sqlite';
        $this->assertFileDoesNotExist($path);

        $rootCalls = 0;
        $cmd = new class($rootCalls) extends DbInit {
            private int $rootCalls;

            public function __construct(int &$rootCalls)
            {
                parent::__construct();
                $this->rootCalls = &$rootCalls;
            }

            protected function openServerRootConnection(): ?PDO
            {
                $this->rootCalls++;

                return null;
            }
        };

        ob_start();
        $ok = $cmd->execute();
        ob_end_clean();

        $this->assertTrue($ok);
        $this->assertSame(0, $rootCalls, 'connectAsRoot must not be used for sqlite');
        $this->assertFileExists($path);
        $pdo = new PDO('sqlite:' . $path);
        $this->assertIsNumeric($pdo->query('PRAGMA schema_version')->fetchColumn());
    }

    public function testExistingPopulatedDatabasePreserved(): void
    {
        $path = $this->projectRoot . '/database/gemvc.sqlite';
        $pdo = new PDO('sqlite:' . $path);
        $pdo->exec('CREATE TABLE demo (id INTEGER PRIMARY KEY, name TEXT)');
        $pdo->exec("INSERT INTO demo (name) VALUES ('keep-me')");
        unset($pdo);
        $before = (string) file_get_contents($path);

        ob_start();
        $ok = (new DbInit())->execute();
        ob_end_clean();

        $this->assertTrue($ok);
        $this->assertSame($before, (string) file_get_contents($path));
        $pdo = new PDO('sqlite:' . $path);
        $name = $pdo->query('SELECT name FROM demo')->fetchColumn();
        $this->assertSame('keep-me', $name);
    }

    public function testExistingDatabaseDataRowsPreservedAcrossRepeatedInit(): void
    {
        $path = $this->projectRoot . '/database/gemvc.sqlite';
        $pdo = new PDO('sqlite:' . $path);
        $pdo->exec('CREATE TABLE keep (id INTEGER PRIMARY KEY, token TEXT)');
        $token = 'preserve-' . bin2hex(random_bytes(8));
        $pdo->exec("INSERT INTO keep (token) VALUES ('{$token}')");
        unset($pdo);

        ob_start();
        $this->assertTrue((new DbInit())->execute());
        $this->assertTrue((new DbInit())->execute());
        ob_end_clean();

        $pdo = new PDO('sqlite:' . $path);
        $this->assertSame($token, $pdo->query('SELECT token FROM keep')->fetchColumn());
        $this->assertSame(1, (int) $pdo->query('SELECT COUNT(*) FROM keep')->fetchColumn());
    }

    public function testRepeatedInitializationIdempotent(): void
    {
        ob_start();
        $this->assertTrue((new DbInit())->execute());
        $this->assertTrue((new DbInit())->execute());
        ob_end_clean();
        $this->assertFileExists($this->projectRoot . '/database/gemvc.sqlite');
    }

    public function testAbsolutePathAccepted(): void
    {
        $abs = $this->projectRoot . '/database/abs.sqlite';
        ProjectHelper::configure($this->projectRoot, [
            'DB_DRIVER' => 'sqlite',
            'DB_NAME' => $abs,
        ]);

        ob_start();
        $ok = (new DbInit())->execute();
        ob_end_clean();

        $this->assertTrue($ok);
        $this->assertFileExists($abs);
    }

    public function testRelativePathRequiresProjectRootCwd(): void
    {
        $outside = dirname($this->projectRoot) . '/outside-cwd-' . bin2hex(random_bytes(2));
        mkdir($outside, 0777, true);
        $this->extraCleanup[] = $outside;
        chdir($outside);

        try {
            ob_start();
            $ok = (new DbInit())->execute();
            $out = (string) ob_get_clean();

            $this->assertFalse($ok);
            $this->assertStringContainsString('working directory', $out);
            $this->assertFileDoesNotExist($this->projectRoot . '/database/gemvc.sqlite');
            $this->assertFileDoesNotExist($outside . '/database/gemvc.sqlite');
        } finally {
            chdir($this->projectRoot);
        }
    }

    public function testRelativePathEscapingProjectRootRejected(): void
    {
        ProjectHelper::configure($this->projectRoot, [
            'DB_DRIVER' => 'sqlite',
            'DB_NAME' => '../escape.sqlite',
        ]);

        ob_start();
        $ok = (new DbInit())->execute();
        ob_end_clean();

        $this->assertFalse($ok);
        $this->assertFileDoesNotExist(dirname($this->projectRoot) . '/escape.sqlite');
        $this->assertFileDoesNotExist($this->projectRoot . '/escape.sqlite');
    }

    public function testDotDotSegmentsResolvingOutsideRootRejected(): void
    {
        ProjectHelper::configure($this->projectRoot, [
            'DB_DRIVER' => 'sqlite',
            'DB_NAME' => 'database/../../outside-dotdot.sqlite',
        ]);

        ob_start();
        $ok = (new DbInit())->execute();
        ob_end_clean();

        $this->assertFalse($ok);
        $this->assertFileDoesNotExist(dirname($this->projectRoot) . '/outside-dotdot.sqlite');
    }

    public function testNestedAncestorSymlinkRedirectingOutsideRootRejected(): void
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            $this->markTestSkipped('Symlink containment regressions are POSIX-focused on this runner');
        }

        $outside = sys_get_temp_dir() . '/gemvc-sqlite-out-' . bin2hex(random_bytes(4));
        mkdir($outside, 0777, true);
        $this->extraCleanup[] = $outside;

        mkdir($this->projectRoot . '/nested', 0777, true);
        $link = $this->projectRoot . '/nested/data';
        symlink($outside, $link);

        ProjectHelper::configure($this->projectRoot, [
            'DB_DRIVER' => 'sqlite',
            'DB_NAME' => 'nested/data/db.sqlite',
        ]);

        ob_start();
        $ok = (new DbInit())->execute();
        ob_end_clean();

        $this->assertFalse($ok);
        $this->assertFileDoesNotExist($outside . '/db.sqlite');
        $this->assertFileDoesNotExist($this->projectRoot . '/nested/data/db.sqlite');
    }

    public function testParentSymlinkInsideProjectRootAccepted(): void
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            $this->markTestSkipped('Symlink checks are POSIX-focused on this runner');
        }

        $realDir = $this->projectRoot . '/database-real';
        mkdir($realDir);
        rmdir($this->projectRoot . '/database');
        symlink($realDir, $this->projectRoot . '/database');

        ProjectHelper::configure($this->projectRoot, [
            'DB_DRIVER' => 'sqlite',
            'DB_NAME' => 'database/gemvc.sqlite',
        ]);

        ob_start();
        $ok = (new DbInit())->execute();
        ob_end_clean();

        $this->assertTrue($ok);
        $this->assertFileExists($realDir . '/gemvc.sqlite');
    }

    public function testMissingParentDirectoryFails(): void
    {
        ProjectHelper::configure($this->projectRoot, [
            'DB_DRIVER' => 'sqlite',
            'DB_NAME' => 'missing-dir/db.sqlite',
        ]);

        ob_start();
        $ok = (new DbInit())->execute();
        ob_end_clean();

        $this->assertFalse($ok);
    }

    public function testInaccessibleParentDirectoryFails(): void
    {
        if (DIRECTORY_SEPARATOR === '\\' || !function_exists('posix_geteuid') || posix_geteuid() === 0) {
            $this->markTestSkipped('chmod inaccessibility check requires non-root POSIX');
        }

        $dir = $this->projectRoot . '/locked';
        mkdir($dir, 0700, true);
        chmod($dir, 0000);

        try {
            ProjectHelper::configure($this->projectRoot, [
                'DB_DRIVER' => 'sqlite',
                'DB_NAME' => 'locked/db.sqlite',
            ]);

            ob_start();
            $ok = (new DbInit())->execute();
            $out = (string) ob_get_clean();

            $this->assertFalse($ok);
            $this->assertTrue(
                str_contains($out, 'not writable') || str_contains($out, 'inaccessible'),
                $out
            );
            $this->assertFileDoesNotExist($dir . '/db.sqlite');
        } finally {
            chmod($dir, 0700);
        }
    }

    public function testDirectoryDestinationRejected(): void
    {
        $dir = $this->projectRoot . '/database/notafile';
        mkdir($dir);
        ProjectHelper::configure($this->projectRoot, [
            'DB_DRIVER' => 'sqlite',
            'DB_NAME' => 'database/notafile',
        ]);

        ob_start();
        $ok = (new DbInit())->execute();
        ob_end_clean();

        $this->assertFalse($ok);
        $this->assertDirectoryExists($dir);
    }

    public function testSymlinkDestinationRejected(): void
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            $this->markTestSkipped('Symlink checks are POSIX-focused');
        }
        $real = $this->projectRoot . '/database/real.sqlite';
        touch($real);
        $link = $this->projectRoot . '/database/link.sqlite';
        symlink($real, $link);
        ProjectHelper::configure($this->projectRoot, [
            'DB_DRIVER' => 'sqlite',
            'DB_NAME' => 'database/link.sqlite',
        ]);

        ob_start();
        $ok = (new DbInit())->execute();
        ob_end_clean();

        $this->assertFalse($ok);
    }

    public function testDanglingSymlinkRejected(): void
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            $this->markTestSkipped('Symlink checks are POSIX-focused');
        }
        $link = $this->projectRoot . '/database/dangling.sqlite';
        symlink($this->projectRoot . '/database/missing.sqlite', $link);
        ProjectHelper::configure($this->projectRoot, [
            'DB_DRIVER' => 'sqlite',
            'DB_NAME' => 'database/dangling.sqlite',
        ]);

        ob_start();
        $ok = (new DbInit())->execute();
        ob_end_clean();

        $this->assertFalse($ok);
    }

    public function testExistingNonSqliteFileRejectedWithoutMutation(): void
    {
        $path = $this->projectRoot . '/database/gemvc.sqlite';
        file_put_contents($path, 'NOT A SQLITE DATABASE');
        $before = (string) file_get_contents($path);

        ob_start();
        $ok = (new DbInit())->execute();
        ob_end_clean();

        $this->assertFalse($ok);
        $this->assertSame($before, (string) file_get_contents($path));
    }

    public function testSchemaVerificationFailureDoesNotClaimSuccess(): void
    {
        $cmd = new class() extends DbInit {
            protected function verifySqliteSchemaAccessible(PDO $pdo): bool
            {
                return false;
            }
        };

        ob_start();
        $ok = $cmd->execute();
        ob_end_clean();

        $this->assertFalse($ok);
    }

    public function testUnownedEmptyFileNotDeletedOnCreateFailure(): void
    {
        $path = $this->projectRoot . '/database/gemvc.sqlite';
        $this->assertFileDoesNotExist($path);

        $cmd = new class() extends DbInit {
            protected function openSqlitePdo(string $dbName): ?PDO
            {
                $cwd = getcwd();
                if ($cwd !== false) {
                    // Independent / concurrent empty file — not owned by a proven create path.
                    file_put_contents($cwd . DIRECTORY_SEPARATOR . 'database/gemvc.sqlite', '');
                }

                return null;
            }
        };

        ob_start();
        $ok = $cmd->execute();
        ob_end_clean();

        $this->assertFalse($ok);
        $this->assertFileExists($path);
        $this->assertSame(0, filesize($path));
    }

    public function testMemoryRejected(): void
    {
        ProjectHelper::configure($this->projectRoot, [
            'DB_DRIVER' => 'sqlite',
            'DB_NAME' => ':memory:',
        ]);

        ob_start();
        $ok = (new DbInit())->execute();
        ob_end_clean();

        $this->assertFalse($ok);
    }

    public function testUriStyleRejected(): void
    {
        ProjectHelper::configure($this->projectRoot, [
            'DB_DRIVER' => 'sqlite',
            'DB_NAME' => 'file:database/gemvc.sqlite?mode=rwc',
        ]);

        ob_start();
        $ok = (new DbInit())->execute();
        ob_end_clean();

        $this->assertFalse($ok);
    }

    public function testControlCharactersRejected(): void
    {
        ProjectHelper::configure($this->projectRoot, [
            'DB_DRIVER' => 'sqlite',
            'DB_NAME' => "database/bad\0name.sqlite",
        ]);

        ob_start();
        $ok = (new DbInit())->execute();
        ob_end_clean();

        $this->assertFalse($ok);
    }

    public function testPosixBackslashIsNotTreatedAsDirectorySeparator(): void
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            $this->markTestSkipped('POSIX filename backslash semantics do not apply on Windows');
        }

        // On POSIX, "\\" is a legal filename character — must not be rewritten into a path segment.
        ProjectHelper::configure($this->projectRoot, [
            'DB_DRIVER' => 'sqlite',
            'DB_NAME' => 'database/weird\\name.sqlite',
        ]);

        ob_start();
        $ok = (new DbInit())->execute();
        ob_end_clean();

        $this->assertTrue($ok);
        $this->assertFileExists($this->projectRoot . '/database/weird\\name.sqlite');
        $this->assertDirectoryDoesNotExist($this->projectRoot . '/database/weird');
    }

    public function testWindowsDriveRelativePathRejectedWhenOnWindows(): void
    {
        if (DIRECTORY_SEPARATOR !== '\\') {
            $cmd = new DbInit();
            $err = $this->invokeMethod($cmd, 'validateSqliteDatabaseName', ['C:relative.sqlite']);
            // On POSIX, "C:relative.sqlite" is a relative filename, not Windows drive-relative.
            $this->assertNull($err);
            $this->markTestSkipped('Windows drive-relative rejection is OS-specific; POSIX treats C:name as a relative filename');
        }

        ProjectHelper::configure($this->projectRoot, [
            'DB_DRIVER' => 'sqlite',
            'DB_NAME' => 'C:relative.sqlite',
        ]);

        ob_start();
        $ok = (new DbInit())->execute();
        ob_end_clean();

        $this->assertFalse($ok);
    }

    public function testIsAbsoluteFilesystemPathOsSemantics(): void
    {
        $cmd = new DbInit();
        if (DIRECTORY_SEPARATOR === '\\') {
            $this->assertTrue((bool) $this->invokeMethod($cmd, 'isAbsoluteFilesystemPath', ['C:\\db.sqlite']));
            $this->assertTrue((bool) $this->invokeMethod($cmd, 'isAbsoluteFilesystemPath', ['C:/db.sqlite']));
            $this->assertFalse((bool) $this->invokeMethod($cmd, 'isAbsoluteFilesystemPath', ['C:db.sqlite']));
            $this->assertFalse((bool) $this->invokeMethod($cmd, 'isAbsoluteFilesystemPath', ['database/db.sqlite']));
        } else {
            $this->assertTrue((bool) $this->invokeMethod($cmd, 'isAbsoluteFilesystemPath', ['/tmp/db.sqlite']));
            $this->assertFalse((bool) $this->invokeMethod($cmd, 'isAbsoluteFilesystemPath', ['C:\\db.sqlite']));
            $this->assertFalse((bool) $this->invokeMethod($cmd, 'isAbsoluteFilesystemPath', ['database/db.sqlite']));
        }
    }

    public function testEmptyDbNameSubprocessRequiresDiagnosticAndNonZeroExit(): void
    {
        $script = $this->projectRoot . '/empty_name.php';
        $cliDevRoot = dirname(__DIR__, 3);
        $autoload = $cliDevRoot . '/vendor/autoload.php';
        $marker = $this->projectRoot . '/empty_name.origin';
        $expectedOrigin = $cliDevRoot . '/src/Commands/DbInit.php';
        file_put_contents($script, <<<PHP
<?php
require {$this->export($autoload)};
use Gemvc\\Helper\\ProjectHelper;
use Gemvc\\CLI\\Commands\\DbInit;
\$origin = (new ReflectionClass(DbInit::class))->getFileName();
file_put_contents({$this->export($marker)}, (string) \$origin);
if (\$origin !== {$this->export($expectedOrigin)}) {
    fwrite(STDERR, "unexpected DbInit origin: {\$origin}\\n");
    exit(3);
}
ProjectHelper::configure({$this->export($this->projectRoot)}, ['DB_DRIVER'=>'sqlite','DB_NAME'=>'']);
chdir({$this->export($this->projectRoot)});
try {
    \$ok = (new DbInit())->execute();
    exit(\$ok ? 0 : 2);
} catch (Throwable \$e) {
    fwrite(STDERR, \$e->getMessage());
    exit(1);
}
PHP);

        $stdoutFile = $this->projectRoot . '/empty_out.txt';
        $stderrFile = $this->projectRoot . '/empty_err.txt';
        $cmd = [PHP_BINARY, $script];
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['file', $stdoutFile, 'w'],
            2 => ['file', $stderrFile, 'w'],
        ];
        $proc = proc_open($cmd, $descriptors, $pipes, $this->projectRoot, null, ['bypass_shell' => true]);
        $this->assertIsResource($proc);
        fclose($pipes[0]);

        $deadline = microtime(true) + 15;
        $timedOut = false;
        $status = ['running' => true, 'exitcode' => -1];
        do {
            $status = proc_get_status($proc);
            if (!$status['running']) {
                break;
            }
            if (microtime(true) >= $deadline) {
                $timedOut = true;
                proc_terminate($proc, 9);
                break;
            }
            usleep(50000);
        } while (true);

        $code = proc_close($proc);
        if ($status['running'] === false && isset($status['exitcode']) && $status['exitcode'] !== -1) {
            $code = $status['exitcode'];
        }

        $this->assertFalse($timedOut, 'empty DB_NAME subprocess timed out');
        $this->assertNotSame(0, $code);
        $this->assertFileExists($marker);
        $origin = trim((string) file_get_contents($marker));
        $this->assertStringEndsWith('/DbInit.php', $origin);
        $combined = (string) @file_get_contents($stdoutFile) . (string) @file_get_contents($stderrFile);
        $this->assertStringContainsString('Database name not found in environment variables', $combined);
        $this->assertFileDoesNotExist($this->projectRoot . '/database/gemvc.sqlite');
    }

    public function testCreateOpenFailureDoesNotClaimSuccess(): void
    {
        $cmd = new class() extends DbInit {
            protected function openSqlitePdo(string $dbName): ?PDO
            {
                return null;
            }
        };

        ob_start();
        $ok = $cmd->execute();
        ob_end_clean();

        $this->assertFalse($ok);
        $this->assertFileDoesNotExist($this->projectRoot . '/database/gemvc.sqlite');
    }

    public function testMysqlPathStillUsesRootConnection(): void
    {
        ProjectHelper::configure($this->projectRoot, [
            'DB_DRIVER' => 'mysql',
            'DB_NAME' => 'test_db',
        ]);
        putenv('DB_DRIVER=mysql');
        $_ENV['DB_DRIVER'] = 'mysql';
        DbConnect::configure(null, PdoMock::create($this));

        $rootCalls = 0;
        $cmd = new class($rootCalls) extends DbInit {
            private int $rootCalls;

            public function __construct(int &$rootCalls)
            {
                parent::__construct();
                $this->rootCalls = &$rootCalls;
            }

            protected function openServerRootConnection(): ?PDO
            {
                $this->rootCalls++;

                return DbConnect::connectAsRoot();
            }
        };

        ob_start();
        $ok = $cmd->execute();
        ob_end_clean();

        $this->assertTrue($ok);
        $this->assertSame(1, $rootCalls);
    }

    public function testSubclassInitializeDatabaseOverrideInvokedForMysql(): void
    {
        ProjectHelper::configure($this->projectRoot, [
            'DB_DRIVER' => 'mysql',
            'DB_NAME' => 'test_db',
        ]);
        putenv('DB_DRIVER=mysql');
        $_ENV['DB_DRIVER'] = 'mysql';
        DbConnect::configure(null, PdoMock::create($this));

        $initCalls = 0;
        $sqlCalls = 0;
        $cmd = new class($initCalls, $sqlCalls) extends DbInit {
            private int $initCalls;
            private int $sqlCalls;

            public function __construct(int &$initCalls, int &$sqlCalls)
            {
                parent::__construct();
                $this->initCalls = &$initCalls;
                $this->sqlCalls = &$sqlCalls;
            }

            protected function initializeDatabase(PDO $pdo, string $dbName): void
            {
                $this->initCalls++;
                parent::initializeDatabase($pdo, $dbName);
            }

            protected function buildCreateDatabaseSql(string $dbName): string
            {
                $this->sqlCalls++;

                return parent::buildCreateDatabaseSql($dbName);
            }
        };

        ob_start();
        $ok = $cmd->execute();
        ob_end_clean();

        $this->assertTrue($ok);
        $this->assertSame(1, $initCalls);
        $this->assertSame(1, $sqlCalls);
    }

    public function testSubclassBuildCreateDatabaseSqlOverrideInvokedForPgsql(): void
    {
        ProjectHelper::configure($this->projectRoot, [
            'DB_DRIVER' => 'pgsql',
            'DB_NAME' => 'test_db',
        ]);
        putenv('DB_DRIVER=pgsql');
        $_ENV['DB_DRIVER'] = 'pgsql';

        $pdo = PdoMock::create($this, [
            'SELECT 1 FROM pg_database WHERE datname = :dbName' => [],
        ]);
        DbConnect::configure(null, $pdo);

        $sqlCalls = 0;
        $cmd = new class($sqlCalls) extends DbInit {
            private int $sqlCalls;

            public function __construct(int &$sqlCalls)
            {
                parent::__construct();
                $this->sqlCalls = &$sqlCalls;
            }

            protected function buildCreateDatabaseSql(string $dbName): string
            {
                $this->sqlCalls++;

                return parent::buildCreateDatabaseSql($dbName);
            }
        };

        ob_start();
        $ok = $cmd->execute();
        ob_end_clean();

        $this->assertTrue($ok);
        $this->assertSame(1, $sqlCalls);
    }

    private function export(mixed $value): string
    {
        return var_export($value, true);
    }
}
