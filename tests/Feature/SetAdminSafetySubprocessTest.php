<?php

declare(strict_types=1);

namespace Gemvc\CliDev\Tests\Feature;

use Gemvc\CliDev\Tests\Support\FeatureTestCase;

/**
 * Real CLI subprocess: failed existing-user safety check must exit non-zero.
 */
final class SetAdminSafetySubprocessTest extends FeatureTestCase
{
    public function testFailedSafetyCheckExitsNonZero(): void
    {
        $script = $this->projectRoot . '/fail_setadmin.php';
        $autoload = dirname(__DIR__, 2) . '/vendor/autoload.php';
        file_put_contents($script, <<<PHP
<?php
require {$this->export($autoload)};

use Gemvc\\CLI\\Commands\\SetAdmin;

final class FailClosedSetAdmin extends SetAdmin
{
    protected function ensureDatabaseInitialized(): bool { return true; }
    protected function ensureUserTableMigrated(): bool { return true; }
    protected function configureCliDatabaseHost(bool \$verbose = true): void {}
    protected function ensureNoExistingUsers(): bool
    {
        \$this->warning('simulated safety failure');
        return false;
    }
    protected function promptAdminDetails(): ?array
    {
        fwrite(STDERR, "prompt-should-not-run\\n");
        return ['name' => 'x', 'email' => 'x@example.com', 'password' => 'y'];
    }
    protected function createAdminUser(string \$name, string \$email, string \$password): bool
    {
        fwrite(STDERR, "create-should-not-run\\n");
        return true;
    }
}

\$cmd = new FailClosedSetAdmin();
\$ok = \$cmd->execute();
exit(\$ok ? 0 : 2);
PHP);

        $cmd = [PHP_BINARY, $script];
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $proc = proc_open($cmd, $descriptors, $pipes, $this->projectRoot, null, ['bypass_shell' => true]);
        $this->assertIsResource($proc);
        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($proc);

        $this->assertNotSame(0, $code, 'stdout=' . $stdout . ' stderr=' . $stderr);
        $this->assertStringNotContainsString('prompt-should-not-run', (string) $stderr);
        $this->assertStringNotContainsString('create-should-not-run', (string) $stderr);
    }

    private function export(mixed $value): string
    {
        return var_export($value, true);
    }
}
