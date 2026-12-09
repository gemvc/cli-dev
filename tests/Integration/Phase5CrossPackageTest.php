<?php

declare(strict_types=1);

namespace Gemvc\CliDev\Tests\Integration;

use PHPUnit\Framework\TestCase;

/**
 * Opt-in cross-package checks (GEMVC_CROSS_PACKAGE=1).
 *
 * Standalone cli-dev unit/feature suites do not require a sibling library checkout.
 * Full library PHPUnit is a separate validation command (see tests/Fixtures/run_library_phpunit_with_clidev.sh).
 *
 * Phase 1b note: source assertions below only prove non-terminating success() markers remain
 * in checkout sources. Actual nested DbInit/DbMigrate execution is covered by
 * tests/Unit/Commands/SetAdminPhase1bTest.php inside the independent cli-dev suite.
 */
final class Phase5CrossPackageTest extends TestCase
{
    private const SUBPROCESS_TIMEOUT_SEC = 20;

    private string $cliDevRoot;

    private string $libraryRoot;

    private string $prependFile;

    private string $workDir;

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

        $this->workDir = sys_get_temp_dir() . '/gemvc-p5-xpkg-' . bin2hex(random_bytes(4));
        mkdir($this->workDir . '/app', 0700, true);
        file_put_contents($this->workDir . '/composer.lock', "{}\n");
        file_put_contents($this->workDir . '/composer.json', "{\"name\":\"tmp/phase5\"}\n");
    }

    protected function tearDown(): void
    {
        if (isset($this->workDir) && is_dir($this->workDir)) {
            $this->removeTree($this->workDir);
        }
    }

    public function testAdminSetpasswordRoundTripWithRealProjectHelperAndLibraryDotenv(): void
    {
        $password = 'xpkg$HOME"q"\\z it\'s a\\"b';
        $envPath = $this->workDir . '/.env';
        file_put_contents($envPath, "APP_ENV=dev\nOTHER=keep\nNOTE=\"line1\nADMIN_PASSWORD=fake\nline2\"\n");

        $script = $this->workDir . '/run_setpassword.php';
        $cliSrc = $this->cliDevRoot . '/src/Commands';
        $libVendor = $this->libraryRoot . '/vendor/autoload.php';
        self::assertFileExists($libVendor);
        $cliDevRoot = $this->cliDevRoot;

        file_put_contents($script, <<<PHP
<?php
declare(strict_types=1);
putenv('GEMVC_CLI_DEV_SRC={$cliSrc}');
\$_ENV['GEMVC_CLI_DEV_SRC'] = '{$cliSrc}';
require '{$libVendor}';
require '{$this->prependFile}';

use Gemvc\\CLI\\Commands\\AdminSetpassword;
use Gemvc\\Helper\\ProjectHelper;
use Symfony\\Component\\Dotenv\\Dotenv;

\$adminFile = (new ReflectionClass(AdminSetpassword::class))->getFileName();
\$helperFile = (new ReflectionClass(ProjectHelper::class))->getFileName();
\$dotenvFile = (new ReflectionClass(Dotenv::class))->getFileName();
fwrite(STDOUT, "ADMIN_FILE=\$adminFile\\n");
fwrite(STDOUT, "HELPER_FILE=\$helperFile\\n");
fwrite(STDOUT, "DOTENV_FILE=\$dotenvFile\\n");

if (!is_string(\$adminFile) || !str_starts_with(\$adminFile, '{$cliDevRoot}/src/Commands/')) {
    fwrite(STDERR, "AdminSetpassword not loaded from cli-dev working tree\\n");
    exit(3);
}
if (!is_string(\$helperFile) || !str_contains(\$helperFile, 'vendor/gemvc/helper/')) {
    fwrite(STDERR, "ProjectHelper not from library helper package\\n");
    exit(3);
}
if (!is_string(\$dotenvFile) || !str_contains(\$dotenvFile, 'symfony/dotenv')) {
    fwrite(STDERR, "Dotenv not from library Symfony package\\n");
    exit(3);
}

\$cmd = new class([], []) extends AdminSetpassword {
    public function runUpdate(string \$path, string \$password): bool
    {
        return \$this->updateEnvFile(\$path, \$password);
    }
};
if (!\$cmd->runUpdate('{$envPath}', {$this->export($password)})) {
    fwrite(STDERR, "updateEnvFile failed\\n");
    exit(4);
}

\$ref = new ReflectionProperty(ProjectHelper::class, 'rootDir');
\$ref->setValue(null, '{$this->workDir}');
unset(\$_ENV['ADMIN_PASSWORD'], \$_ENV['OTHER'], \$_ENV['NOTE']);
putenv('ADMIN_PASSWORD');
putenv('OTHER');
putenv('NOTE');
ProjectHelper::loadEnv();

if ((\$_ENV['ADMIN_PASSWORD'] ?? null) !== {$this->export($password)}) {
    fwrite(STDERR, 'ADMIN_PASSWORD mismatch\\n');
    exit(5);
}
if ((\$_ENV['OTHER'] ?? null) !== 'keep' || (\$_ENV['NOTE'] ?? null) !== "line1\\nADMIN_PASSWORD=fake\\nline2") {
    fwrite(STDERR, "unrelated values corrupted\\n");
    exit(5);
}
fwrite(STDOUT, "ROUNDTRIP_OK\\n");
exit(0);
PHP);

        $result = $this->runBounded($script);
        $this->assertSame(0, $result['exitCode'], $result['stdout'] . "\n" . $result['stderr']);
        $this->assertStringContainsString('ROUNDTRIP_OK', $result['stdout']);
        $this->assertStringContainsString($cliDevRoot . '/src/Commands/AdminSetpassword.php', $result['stdout']);
    }

    public function testLibraryDispatcherSetAdminSafetyAbortWithExistingUser(): void
    {
        $binGemvc = $this->libraryRoot . '/bin/gemvc';
        self::assertFileExists($binGemvc);

        $sqlite = $this->workDir . '/app.sqlite';
        $pdo = new \PDO('sqlite:' . $sqlite);
        $pdo->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, email TEXT)');
        $pdo->exec("INSERT INTO users (email) VALUES ('dummy-admin@example.test')");
        unset($pdo);

        file_put_contents($this->workDir . '/.env', implode("\n", [
            'APP_ENV=dev',
            'DB_DRIVER=sqlite',
            'DB_NAME=' . $sqlite,
            'DB_HOST=localhost',
            'DB_PORT=0',
            'DB_USER=dummy',
            'DB_PASSWORD=dummy',
            '',
        ]));

        $cliSrc = $this->cliDevRoot . '/src/Commands';
        $originMarker = $this->workDir . '/setadmin.origin';
        $reachedMarker = $this->workDir . '/safety.reached';
        $wrapper = $this->workDir . '/run_gemvc.php';
        $prepend = $this->prependFile;
        $libVendor = $this->libraryRoot . '/vendor/autoload.php';
        $workDir = $this->workDir;
        $cliDevRoot = $this->cliDevRoot;
        $userCountBefore = (int) (new \PDO('sqlite:' . $sqlite))->query('SELECT COUNT(*) FROM users')->fetchColumn();

        // Real library bin/gemvc after Composer + cli-dev prepend; pin ProjectHelper root to fixture.
        file_put_contents($wrapper, <<<PHP
<?php
declare(strict_types=1);
putenv('GEMVC_CLI_DEV_SRC={$cliSrc}');
\$_ENV['GEMVC_CLI_DEV_SRC'] = '{$cliSrc}';
require '{$libVendor}';
require '{$prepend}';

\$origin = (new ReflectionClass(Gemvc\\CLI\\Commands\\SetAdmin::class))->getFileName();
file_put_contents('{$originMarker}', (string) \$origin);

\$rootProp = new ReflectionProperty(Gemvc\\Helper\\ProjectHelper::class, 'rootDir');
\$rootProp->setValue(null, '{$workDir}');

// Narrow subclass registered under the same FQCN is impossible; instead wrap via eval alias:
// bin/gemvc instantiates SetAdmin — prove safety path by asserting abort text + unchanged DB.
// Mark that the intended working-tree class is the one bin will load:
if (!is_string(\$origin) || !str_starts_with(\$origin, '{$cliDevRoot}/src/Commands/')) {
    fwrite(STDERR, "SetAdmin origin mismatch\\n");
    exit(3);
}
file_put_contents('{$reachedMarker}', 'origin-ok');

require '{$binGemvc}';
PHP);

        $result = $this->runBounded($wrapper, ['admin:setadmin'], '');
        $combined = $result['stdout'] . $result['stderr'];

        $this->assertFileExists($originMarker);
        $this->assertFileExists($reachedMarker);
        $origin = trim((string) file_get_contents($originMarker));
        $this->assertStringStartsWith($this->cliDevRoot . '/src/Commands/', $origin);
        $this->assertStringEndsWith('/SetAdmin.php', $origin);

        $this->assertNotSame(0, $result['exitCode'], $combined);
        $this->assertStringContainsString('users already exist', $combined);
        $this->assertStringContainsString('only be used when the users table is empty', $combined);
        $this->assertStringNotContainsString('SUCCESS: Admin user created', $combined);
        $this->assertStringNotContainsString('Enter admin name', $combined);

        $userCountAfter = (int) (new \PDO('sqlite:' . $sqlite))->query('SELECT COUNT(*) FROM users')->fetchColumn();
        $this->assertSame($userCountBefore, $userCountAfter, 'Administrator creation must not insert rows');
    }

    public function testPhase1bSourceMarkersRemainNonTerminating(): void
    {
        $dbInit = (string) file_get_contents($this->cliDevRoot . '/src/Commands/DbInit.php');
        $this->assertMatchesRegularExpression(
            '/\$this->success\(\s*"Database[^"]*"\s*,\s*false\s*\)/',
            $dbInit
        );
        // Distinct from SetAdminPhase1bTest, which executes nested commands in-process.
        $this->assertStringContainsString('newDbInit()', (string) file_get_contents($this->cliDevRoot . '/src/Commands/SetAdmin.php'));
    }

    /**
     * @param list<string> $args
     * @return array{exitCode: int, stdout: string, stderr: string, timedOut: bool}
     */
    private function runBounded(string $script, array $args = [], string $stdin = ''): array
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
        $env = $this->subprocessEnv([
            'GEMVC_CLI_DEV_SRC' => $this->cliDevRoot . '/src/Commands',
            'GEMVC_CLI_DEV_PATH' => $this->cliDevRoot,
            'GEMVC_LIBRARY_ROOT' => $this->libraryRoot,
        ]);

        $proc = proc_open($cmd, $descriptors, $pipes, $this->workDir, $env, ['bypass_shell' => true]);
        $this->assertIsResource($proc);
        if ($stdin !== '') {
            fwrite($pipes[0], $stdin);
        }
        fclose($pipes[0]);

        $deadline = microtime(true) + self::SUBPROCESS_TIMEOUT_SEC;
        $timedOut = false;
        do {
            $status = proc_get_status($proc);
            if (!$status['running']) {
                break;
            }
            if (microtime(true) >= $deadline) {
                $timedOut = true;
                proc_terminate($proc, 9);
                usleep(100000);
                $status = proc_get_status($proc);
                if ($status['running']) {
                    proc_terminate($proc, 9);
                }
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

        $this->assertFalse($timedOut, "Subprocess timed out after " . self::SUBPROCESS_TIMEOUT_SEC . "s\n" . $stdout . $stderr);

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

    private function export(mixed $value): string
    {
        return var_export($value, true);
    }

    /**
     * @param array<string, string> $extra
     * @return array<string, string>
     */
    private function subprocessEnv(array $extra = []): array
    {
        $env = [];
        foreach (array_merge($_SERVER, $_ENV) as $key => $value) {
            if (is_string($key) && is_string($value) && preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $key) === 1) {
                $env[$key] = $value;
            }
        }
        foreach ($extra as $key => $value) {
            $env[$key] = $value;
        }
        if (!isset($env['PATH']) && isset($_SERVER['PATH']) && is_string($_SERVER['PATH'])) {
            $env['PATH'] = $_SERVER['PATH'];
        }

        return $env;
    }

    private function removeTree(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = scandir($dir);
        if ($items === false) {
            return;
        }
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . '/' . $item;
            if (is_dir($path)) {
                $this->removeTree($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }
}
