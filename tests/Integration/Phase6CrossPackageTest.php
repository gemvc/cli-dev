<?php

declare(strict_types=1);

namespace Gemvc\CliDev\Tests\Integration;

use PHPUnit\Framework\TestCase;

/**
 * Opt-in (GEMVC_CROSS_PACKAGE=1): library bin/gemvc + working-tree DbInit for SQLite.
 *
 * Proves dispatcher → working-tree DbInit → real ProjectHelper env load → library
 * DbConnect::connect() opens the same on-disk database with a shared marker.
 */
final class Phase6CrossPackageTest extends TestCase
{
    private const SUBPROCESS_TIMEOUT_SEC = 20;

    private string $cliDevRoot;

    private string $libraryRoot;

    private string $prependFile;

    private string $workDir;

    private ?string $previousCwd = null;

    /** @var array<string, string|false|null> */
    private array $envRestore = [];

    protected function setUp(): void
    {
        if (getenv('GEMVC_CROSS_PACKAGE') !== '1') {
            $this->markTestSkipped('Set GEMVC_CROSS_PACKAGE=1 to run cross-package integration.');
        }

        $this->cliDevRoot = dirname(__DIR__, 2);
        $this->prependFile = $this->cliDevRoot . '/tests/Fixtures/phase5_crosspkg_prepend.php';
        self::assertFileExists($this->prependFile);

        $library = $this->resolveLibraryRoot();
        if ($library === null) {
            $this->markTestSkipped('Approved gemvc/library checkout not found (set GEMVC_LIBRARY_ROOT).');
        }
        $this->libraryRoot = $library;

        $this->previousCwd = getcwd() ?: null;
        $this->workDir = sys_get_temp_dir() . '/gemvc-p6-xpkg-' . bin2hex(random_bytes(4));
        mkdir($this->workDir . '/app', 0700, true);
        mkdir($this->workDir . '/database', 0700, true);
        file_put_contents($this->workDir . '/composer.lock', "{}\n");
        file_put_contents($this->workDir . '/composer.json', "{\"name\":\"tmp/phase6\"}\n");
    }

    protected function tearDown(): void
    {
        foreach ($this->envRestore as $key => $value) {
            if ($value === false || $value === null) {
                putenv($key);
                unset($_ENV[$key]);
            } else {
                putenv($key . '=' . $value);
                $_ENV[$key] = $value;
            }
        }
        $this->envRestore = [];

        if ($this->previousCwd !== null) {
            chdir($this->previousCwd);
        }

        if (isset($this->workDir) && is_dir($this->workDir)) {
            $this->removeTree($this->workDir);
        }
    }

    public function testLibraryDispatcherSqliteDbInitAndRuntimeDbConnectShareMarker(): void
    {
        $sqliteRel = 'database/gemvc.sqlite';
        $sqliteAbs = $this->workDir . '/' . $sqliteRel;
        $marker = 'phase6-' . bin2hex(random_bytes(8));

        file_put_contents($this->workDir . '/.env', implode("\n", [
            'APP_ENV=dev',
            'DB_DRIVER=sqlite',
            'DB_NAME=' . $sqliteRel,
            'DB_HOST=',
            'DB_PORT=',
            'DB_USER=',
            'DB_PASSWORD=',
            '',
        ]));

        $result = $this->runGemvcDbInit();
        $this->assertSame(0, $result['exitCode'], $result['stdout'] . "\n" . $result['stderr']);
        $this->assertFileExists($result['originMarker']);
        $origin = trim((string) file_get_contents($result['originMarker']));
        $this->assertStringStartsWith($this->cliDevRoot . '/src/Commands/', $origin);
        $this->assertStringEndsWith('/DbInit.php', $origin);
        $this->assertFileExists($sqliteAbs);

        $runtime = $this->runRuntimeDbConnectProbe($sqliteRel, $marker);
        $this->assertSame(0, $runtime['exitCode'], $runtime['stdout'] . "\n" . $runtime['stderr']);
        $this->assertStringContainsString('HELPER_OK', $runtime['stdout']);
        $this->assertStringContainsString('DBCONNECT_OK', $runtime['stdout']);
        $this->assertStringContainsString('MARKER=' . $marker, $runtime['stdout']);

        // Marker must be visible through a fresh PDO open of the same file.
        $pdo = new \PDO('sqlite:' . $sqliteAbs);
        $value = $pdo->query('SELECT token FROM phase6_marker LIMIT 1')->fetchColumn();
        $this->assertSame($marker, $value);
    }

    public function testLibraryDispatcherSqliteDbInitFailureNonZero(): void
    {
        file_put_contents($this->workDir . '/.env', implode("\n", [
            'APP_ENV=dev',
            'DB_DRIVER=sqlite',
            'DB_NAME=:memory:',
            '',
        ]));

        $result = $this->runGemvcDbInit();
        $this->assertNotSame(0, $result['exitCode'], $result['stdout'] . "\n" . $result['stderr']);
        $combined = $result['stdout'] . $result['stderr'];
        $this->assertStringContainsString('In-memory', $combined);
    }

    public function testRelativePathDivergenceFromForeignCwdRejectedWithoutCreatingFiles(): void
    {
        $sqliteRel = 'database/gemvc.sqlite';
        file_put_contents($this->workDir . '/.env', implode("\n", [
            'APP_ENV=dev',
            'DB_DRIVER=sqlite',
            'DB_NAME=' . $sqliteRel,
            '',
        ]));

        $foreign = sys_get_temp_dir() . '/gemvc-p6-foreign-' . bin2hex(random_bytes(4));
        mkdir($foreign, 0700, true);

        try {
            $result = $this->runGemvcDbInit($foreign);
            $this->assertNotSame(0, $result['exitCode'], $result['stdout'] . "\n" . $result['stderr']);
            $combined = $result['stdout'] . $result['stderr'];
            $this->assertStringContainsString('working directory', $combined);
            $this->assertFileDoesNotExist($this->workDir . '/' . $sqliteRel);
            $this->assertFileDoesNotExist($foreign . '/' . $sqliteRel);
        } finally {
            $this->removeTree($foreign);
        }
    }

    /**
     * @return array{exitCode: int, stdout: string, stderr: string, originMarker: string}
     */
    private function runGemvcDbInit(?string $cwd = null): array
    {
        $cliSrc = $this->cliDevRoot . '/src/Commands';
        $originMarker = $this->workDir . '/dbinit.origin';
        $wrapper = $this->workDir . '/run_gemvc.php';
        $libVendor = $this->libraryRoot . '/vendor/autoload.php';
        $bin = $this->libraryRoot . '/bin/gemvc';
        $prepend = $this->prependFile;
        $workDir = $this->workDir;
        $cliDevRoot = $this->cliDevRoot;
        $cwd = $cwd ?? $this->workDir;

        file_put_contents($wrapper, <<<PHP
<?php
declare(strict_types=1);
putenv('GEMVC_CLI_DEV_SRC={$cliSrc}');
\$_ENV['GEMVC_CLI_DEV_SRC'] = '{$cliSrc}';
require '{$libVendor}';
require '{$prepend}';

\$origin = (new ReflectionClass(Gemvc\\CLI\\Commands\\DbInit::class))->getFileName();
file_put_contents('{$originMarker}', (string) \$origin);
if (!is_string(\$origin) || !str_starts_with(\$origin, '{$cliDevRoot}/src/Commands/')) {
    fwrite(STDERR, "DbInit origin mismatch\\n");
    exit(3);
}

\$rootProp = new ReflectionProperty(Gemvc\\Helper\\ProjectHelper::class, 'rootDir');
\$rootProp->setValue(null, '{$workDir}');

require '{$bin}';
PHP);

        $ran = $this->runBounded($wrapper, ['db:init'], $cwd);

        return [
            'exitCode' => $ran['exitCode'],
            'stdout' => $ran['stdout'],
            'stderr' => $ran['stderr'],
            'originMarker' => $originMarker,
        ];
    }

    /**
     * @return array{exitCode: int, stdout: string, stderr: string}
     */
    private function runRuntimeDbConnectProbe(string $sqliteRel, string $marker): array
    {
        $probe = $this->workDir . '/runtime_probe.php';
        $libVendor = $this->libraryRoot . '/vendor/autoload.php';
        $helperExpected = realpath($this->libraryRoot . '/vendor/gemvc/helper/src/ProjectHelper.php');
        $dbConnectExpected = realpath($this->libraryRoot . '/src/CLI/commands/DbConnect.php');
        if ($helperExpected === false || $dbConnectExpected === false) {
            $this->markTestSkipped('Library ProjectHelper or DbConnect path not found in checkout.');
        }

        $workDir = $this->workDir;
        file_put_contents($probe, <<<PHP
<?php
declare(strict_types=1);
require '{$libVendor}';

\$helperFile = (new ReflectionClass(Gemvc\\Helper\\ProjectHelper::class))->getFileName();
if (\$helperFile !== '{$helperExpected}') {
    fwrite(STDERR, "ProjectHelper not from library helper package: {\$helperFile}\\n");
    exit(4);
}

\$dbConnectFile = (new ReflectionClass(Gemvc\\CLI\\Commands\\DbConnect::class))->getFileName();
if (\$dbConnectFile !== '{$dbConnectExpected}') {
    fwrite(STDERR, "DbConnect not from library: {\$dbConnectFile}\\n");
    exit(5);
}

\$rootProp = new ReflectionProperty(Gemvc\\Helper\\ProjectHelper::class, 'rootDir');
\$rootProp->setValue(null, '{$workDir}');
chdir('{$workDir}');

Gemvc\\Helper\\ProjectHelper::loadEnv();
if ((\$_ENV['DB_DRIVER'] ?? null) !== 'sqlite' || (\$_ENV['DB_NAME'] ?? null) !== '{$sqliteRel}') {
    fwrite(STDERR, "ProjectHelper::loadEnv did not load expected DB_* values\\n");
    exit(6);
}
echo "HELPER_OK\\n";

ob_start();
\$pdo = Gemvc\\CLI\\Commands\\DbConnect::connect();
\$noise = (string) ob_get_clean();
if (!\$pdo instanceof PDO) {
    fwrite(STDERR, "DbConnect::connect failed\\n" . \$noise);
    exit(7);
}
echo "DBCONNECT_OK\\n";

\$pdo->exec('CREATE TABLE IF NOT EXISTS phase6_marker (token TEXT NOT NULL)');
\$stmt = \$pdo->prepare('INSERT INTO phase6_marker (token) VALUES (:t)');
\$stmt->execute([':t' => '{$marker}']);
\$read = \$pdo->query('SELECT token FROM phase6_marker LIMIT 1')->fetchColumn();
if (\$read !== '{$marker}') {
    fwrite(STDERR, "marker mismatch\\n");
    exit(8);
}
echo "MARKER={$marker}\\n";
exit(0);
PHP);

        return $this->runBounded($probe, [], $this->workDir);
    }

    /**
     * @param list<string> $args
     * @return array{exitCode: int, stdout: string, stderr: string, timedOut: bool}
     */
    private function runBounded(string $script, array $args = [], ?string $cwd = null): array
    {
        $stdoutFile = $this->workDir . '/subprocess.stdout';
        $stderrFile = $this->workDir . '/subprocess.stderr';
        @unlink($stdoutFile);
        @unlink($stderrFile);

        $cmd = [PHP_BINARY, $script, ...$args];
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['file', $stdoutFile, 'w'],
            2 => ['file', $stderrFile, 'w'],
        ];
        $env = [];
        foreach (array_merge($_SERVER, $_ENV) as $key => $value) {
            if (is_string($key) && is_string($value) && preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $key) === 1) {
                $env[$key] = $value;
            }
        }
        $env['GEMVC_CLI_DEV_SRC'] = $this->cliDevRoot . '/src/Commands';
        $env['GEMVC_CLI_DEV_PATH'] = $this->cliDevRoot;
        $env['GEMVC_LIBRARY_ROOT'] = $this->libraryRoot;
        if (!isset($env['PATH']) && isset($_SERVER['PATH']) && is_string($_SERVER['PATH'])) {
            $env['PATH'] = $_SERVER['PATH'];
        }

        $proc = proc_open(
            $cmd,
            $descriptors,
            $pipes,
            $cwd ?? $this->workDir,
            $env,
            ['bypass_shell' => true]
        );
        $this->assertIsResource($proc);
        fclose($pipes[0]);

        $deadline = microtime(true) + self::SUBPROCESS_TIMEOUT_SEC;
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

        $exitCode = proc_close($proc);
        if ($status['running'] === false && isset($status['exitcode']) && $status['exitcode'] !== -1) {
            $exitCode = $status['exitcode'];
        }

        $stdout = is_file($stdoutFile) ? (string) file_get_contents($stdoutFile) : '';
        $stderr = is_file($stderrFile) ? (string) file_get_contents($stderrFile) : '';
        @unlink($stdoutFile);
        @unlink($stderrFile);

        $this->assertFalse($timedOut, 'Subprocess timed out');

        return [
            'exitCode' => $exitCode,
            'stdout' => $stdout,
            'stderr' => $stderr,
            'timedOut' => $timedOut,
        ];
    }

    private function resolveLibraryRoot(): ?string
    {
        $env = getenv('GEMVC_LIBRARY_ROOT');
        if (is_string($env) && $env !== '' && is_file($env . '/bin/gemvc')) {
            $resolved = realpath($env);

            return $resolved !== false ? $resolved : null;
        }
        $sibling = dirname($this->cliDevRoot) . '/gemvc';
        if (is_file($sibling . '/bin/gemvc')) {
            $resolved = realpath($sibling);

            return $resolved !== false ? $resolved : null;
        }

        return null;
    }

    private function removeTree(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = scandir($dir) ?: [];
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . '/' . $item;
            if (is_dir($path) && !is_link($path)) {
                $this->removeTree($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }
}
