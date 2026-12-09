<?php

declare(strict_types=1);

namespace Gemvc\CliDev\Tests\Unit\Commands;

use Gemvc\CLI\Commands\AdminSetpassword;
use Gemvc\CliDev\Tests\Support\CommandTestCase;
use Gemvc\CliDev\Tests\Support\SuppressesCliExit;
use Symfony\Component\Dotenv\Dotenv;

final class AdminSetpasswordTest extends CommandTestCase
{
    public function testFailsWhenEnvFileMissing(): void
    {
        $this->assertFalse($this->makeCommand(AdminSetpassword::class, [], [])->execute());
    }

    public function testSetsAdminPasswordInEnvFile(): void
    {
        file_put_contents($this->projectRoot . '/.env', "APP_ENV=dev\n");

        $command = new class([], []) extends AdminSetpassword {
            use SuppressesCliExit;

            private int $calls = 0;

            protected function readPassword(string $prompt): ?string
            {
                return 'secret123';
            }
        };

        $this->assertTrue($command->execute());
        $env = (string) file_get_contents($this->projectRoot . '/.env');
        $this->assertStringContainsString("ADMIN_PASSWORD='secret123'", $env);
        $this->assertSame('secret123', $this->dotenvParse($env)['ADMIN_PASSWORD']);
    }

    public function testRejectsMismatchedPasswords(): void
    {
        file_put_contents($this->projectRoot . '/.env', "APP_ENV=dev\n");

        $command = new class([], []) extends AdminSetpassword {
            use SuppressesCliExit;

            private int $calls = 0;

            protected function readPassword(string $prompt): ?string
            {
                return (++$this->calls === 1) ? 'one' : 'two';
            }
        };

        $this->assertFalse($command->execute());
    }

    public function testPreservesLeadingAndTrailingSpaces(): void
    {
        file_put_contents($this->projectRoot . '/.env', "APP_ENV=dev\n");
        $password = '  spaced  ';
        $command = $this->makeCommand(AdminSetpassword::class, [], []);
        $this->assertTrue($this->invokeMethod($command, 'updateEnvFile', [$this->projectRoot . '/.env', $password]));
        $this->assertSame($password, $this->dotenvParseFile($this->projectRoot . '/.env')['ADMIN_PASSWORD']);
    }

    /**
     * @return list<array{0: string}>
     */
    public static function specialPasswordProvider(): array
    {
        return [
            ['hello'],
            ['a#b'],
            ["it's"],
            ['say "hi"'],
            ['ab$12cd'],
            ['pre$HOME'],
            ['a\\b'],
            ['a\\\\b'],
            ['a\\"b'],
            ['päss✓'],
            ['$12$HOME\\x'],
            ['mix $a "q" \\z #hash'],
            ["it's a \\ test"],
            ["it's \"quoted\""],
            ["it's a\\\"b"],
            ["a'b\"c"],
            ["'"],
            ['"'],
            ['$(whoami)'],
            ['  lead trail  '],
            ["foo''bar"],
            ["\"'\\\$"],
        ];
    }

    /**
     * @dataProvider specialPasswordProvider
     */
    public function testSymfonyDotenvRoundTripForSpecialCharacters(string $password): void
    {
        $path = $this->projectRoot . '/.env';
        file_put_contents($path, "APP_ENV=dev\nOTHER=keep\n# comment\n");
        $command = $this->makeCommand(AdminSetpassword::class, [], []);
        $this->assertTrue($this->invokeMethod($command, 'updateEnvFile', [$path, $password]));

        $content = (string) file_get_contents($path);
        $this->assertStringContainsString('OTHER=keep', $content);
        $this->assertStringContainsString('# comment', $content);

        $parsed = $this->dotenvParse($content);
        $this->assertSame($password, $parsed['ADMIN_PASSWORD']);
        $this->assertSame('keep', $parsed['OTHER']);
        $this->assertSame('dev', $parsed['APP_ENV']);
    }

    public function testRejectsEmptyAndControlCharacters(): void
    {
        $command = $this->makeCommand(AdminSetpassword::class, [], []);
        $this->assertSame('Password cannot be empty', $this->invokeMethod($command, 'validatePassword', ['']));
        $this->assertNotNull($this->invokeMethod($command, 'validatePassword', ["a\nb"]));
        $this->assertNotNull($this->invokeMethod($command, 'validatePassword', ["a\rb"]));
        $this->assertNotNull($this->invokeMethod($command, 'validatePassword', ["a\0b"]));
        $this->assertNull($this->invokeMethod($command, 'validatePassword', ["it's a\\\"b"]));
    }

    public function testDuplicateAssignmentsAllRewritten(): void
    {
        $path = $this->projectRoot . '/.env';
        file_put_contents($path, "ADMIN_PASSWORD='old'\nX=1\nADMIN_PASSWORD=\"older\"\n");
        $command = $this->makeCommand(AdminSetpassword::class, [], []);
        $this->assertTrue($this->invokeMethod($command, 'updateEnvFile', [$path, 'ab$12cd']));
        $content = (string) file_get_contents($path);
        $this->assertSame(2, substr_count($content, 'ADMIN_PASSWORD='));
        $this->assertSame('ab$12cd', $this->dotenvParse($content)['ADMIN_PASSWORD']);
        $this->assertDoesNotMatchRegularExpression('/ADMIN_PASSWORD=.*old/', $content);
    }

    public function testFailsClosedOnUnclosedMultilineAssignment(): void
    {
        $path = $this->projectRoot . '/.env';
        $original = "APP_ENV=dev\nADMIN_PASSWORD=\"unclosed\nOTHER=1\n";
        file_put_contents($path, $original);
        $command = $this->makeCommand(AdminSetpassword::class, [], []);
        $this->assertFalse($this->invokeMethod($command, 'updateEnvFile', [$path, 'new']));
        $this->assertSame($original, (string) file_get_contents($path));
    }

    public function testIgnoresAssignmentLikeTextInsideUnrelatedMultilineValue(): void
    {
        $path = $this->projectRoot . '/.env';
        $original = "NOTE=\"line1\nADMIN_PASSWORD=fake\nline2\"\nOTHER=keep\n# ADMIN_PASSWORD=commented\n";
        file_put_contents($path, $original);
        $command = $this->makeCommand(AdminSetpassword::class, [], []);
        $this->assertTrue($this->invokeMethod($command, 'updateEnvFile', [$path, 'real$pass']));

        $content = (string) file_get_contents($path);
        $parsed = $this->dotenvParse($content);
        $this->assertSame('real$pass', $parsed['ADMIN_PASSWORD']);
        $this->assertSame("line1\nADMIN_PASSWORD=fake\nline2", $parsed['NOTE']);
        $this->assertSame('keep', $parsed['OTHER']);
        $this->assertStringContainsString('# ADMIN_PASSWORD=commented', $content);
        $this->assertStringContainsString('ADMIN_PASSWORD=fake', $content); // still inside NOTE value
        $this->assertMatchesRegularExpression('/^ADMIN_PASSWORD=/m', $content);
    }

    public function testPreservesEscapedAssignmentsAndExportForm(): void
    {
        $path = $this->projectRoot . '/.env';
        file_put_contents($path, "export ADMIN_PASSWORD=\"old\\\"value\"\nSAFE='ok'\n");
        $command = $this->makeCommand(AdminSetpassword::class, [], []);
        $this->assertTrue($this->invokeMethod($command, 'updateEnvFile', [$path, 'n$w']));
        $parsed = $this->dotenvParseFile($path);
        $this->assertSame('n$w', $parsed['ADMIN_PASSWORD']);
        $this->assertSame('ok', $parsed['SAFE']);
    }

    public function testRejectsWhitespaceAfterVariableNameWithoutMutating(): void
    {
        $path = $this->projectRoot . '/.env';
        $original = "ADMIN_PASSWORD = \"x\"\nOTHER=1\n";
        file_put_contents($path, $original);
        $command = $this->makeCommand(AdminSetpassword::class, [], []);
        $this->assertFalse($this->invokeMethod($command, 'updateEnvFile', [$path, 'new']));
        $this->assertSame($original, (string) file_get_contents($path));
    }

    public function testInlineCommentDoesNotHangAndIsPreserved(): void
    {
        $path = $this->projectRoot . '/.env';
        $original = "FOO=bar # comment with ' and \" quotes\nOTHER=keep\n";
        file_put_contents($path, $original);
        $command = $this->makeCommand(AdminSetpassword::class, [], []);

        $timedOut = false;
        if (function_exists('pcntl_alarm') && function_exists('pcntl_signal')) {
            pcntl_async_signals(true);
            pcntl_signal(SIGALRM, static function () use (&$timedOut): void {
                $timedOut = true;
            });
            pcntl_alarm(2);
        }

        $ok = $this->invokeMethod($command, 'updateEnvFile', [$path, 'secret']);
        if (function_exists('pcntl_alarm')) {
            pcntl_alarm(0);
        }
        $this->assertFalse($timedOut, 'consumeDotenvValue must not hang on inline comments');
        $this->assertTrue($ok);

        $content = (string) file_get_contents($path);
        $this->assertStringContainsString("FOO=bar # comment with ' and \" quotes", $content);
        $this->assertSame('secret', $this->dotenvParse($content)['ADMIN_PASSWORD']);
        $this->assertSame('keep', $this->dotenvParse($content)['OTHER']);
        $this->assertSame('bar', $this->dotenvParse($content)['FOO']);
    }

    public function testQuotedValueWithTrailingCommentPreserved(): void
    {
        $path = $this->projectRoot . '/.env';
        file_put_contents($path, "NOTE='has # inside' # trailing ' and \"\nAPP_ENV=dev\n");
        $command = $this->makeCommand(AdminSetpassword::class, [], []);
        $this->assertTrue($this->invokeMethod($command, 'updateEnvFile', [$path, 'x']));
        $content = (string) file_get_contents($path);
        $this->assertStringContainsString("NOTE='has # inside' # trailing ' and \"", $content);
        $parsed = $this->dotenvParse($content);
        $this->assertSame('has # inside', $parsed['NOTE']);
        $this->assertSame('x', $parsed['ADMIN_PASSWORD']);
    }

    public function testCaseSensitiveKeysLeaveAdminPasswordLowercaseAlone(): void
    {
        $path = $this->projectRoot . '/.env';
        file_put_contents($path, "admin_password='leave-me'\nAPP_ENV=dev\nother_key=1\n");
        $command = $this->makeCommand(AdminSetpassword::class, [], []);
        $this->assertTrue($this->invokeMethod($command, 'updateEnvFile', [$path, 'NEW']));
        $content = (string) file_get_contents($path);
        $this->assertStringContainsString("admin_password='leave-me'", $content);
        $this->assertStringContainsString("ADMIN_PASSWORD='NEW'", $content);
        $parsed = $this->dotenvParse($content);
        $this->assertSame('NEW', $parsed['ADMIN_PASSWORD']);
        $this->assertSame('leave-me', $parsed['admin_password']);
    }

    public function testRefusesReadOnlyDestination(): void
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            $this->markTestSkipped('Owner-writable check is POSIX-focused');
        }
        $path = $this->projectRoot . '/.env';
        file_put_contents($path, "APP_ENV=dev\n");
        chmod($path, 0444);
        $command = $this->makeCommand(AdminSetpassword::class, [], []);
        $this->assertFalse($this->invokeMethod($command, 'updateEnvFile', [$path, 'secret']));
        $this->assertSame("APP_ENV=dev\n", (string) file_get_contents($path));
        chmod($path, 0600);
    }

    public function testRefusesSymlinkDestination(): void
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            $this->markTestSkipped('Symlink refusal coverage is POSIX-focused');
        }
        $real = $this->projectRoot . '/real.env';
        $link = $this->projectRoot . '/.env';
        file_put_contents($real, "APP_ENV=dev\n");
        symlink($real, $link);
        $command = $this->makeCommand(AdminSetpassword::class, [], []);
        $this->assertFalse($this->invokeMethod($command, 'updateEnvFile', [$link, 'secret']));
        $this->assertSame("APP_ENV=dev\n", (string) file_get_contents($real));
    }

    public function testRefusesDanglingSymlinkDestination(): void
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            $this->markTestSkipped('Symlink refusal coverage is POSIX-focused');
        }
        $link = $this->projectRoot . '/.env';
        symlink($this->projectRoot . '/missing.env', $link);
        $command = $this->makeCommand(AdminSetpassword::class, [], []);
        $this->assertFalse($this->invokeMethod($command, 'updateEnvFile', [$link, 'secret']));
        $this->assertTrue(is_link($link));
    }

    public function testRefusesDirectoryDestination(): void
    {
        $dir = $this->projectRoot . '/.env';
        mkdir($dir);
        $command = $this->makeCommand(AdminSetpassword::class, [], []);
        $this->assertFalse($this->invokeMethod($command, 'updateEnvFile', [$dir, 'secret']));
        $this->assertDirectoryExists($dir);
    }

    public function testPermissionObservedBeforeSensitiveWrite(): void
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            $this->markTestSkipped('POSIX mode bits not asserted on Windows');
        }
        $path = $this->projectRoot . '/.env';
        file_put_contents($path, "APP_ENV=dev\n");
        chmod($path, 0644);

        /** @var list<array{mode: int, size: int, path: string}> $beforeWrite */
        $beforeWrite = [];
        $command = new class($beforeWrite) extends AdminSetpassword {
            use SuppressesCliExit;

            /** @var list<array{mode: int, size: int, path: string}> */
            private array $beforeWrite;

            /** @param list<array{mode: int, size: int, path: string}> $beforeWrite */
            public function __construct(array &$beforeWrite)
            {
                parent::__construct([], []);
                $this->beforeWrite = &$beforeWrite;
            }

            protected function inspectTempFileBeforeSensitiveWrite(string $tempPath): void
            {
                clearstatcache(true, $tempPath);
                $perms = fileperms($tempPath);
                $this->beforeWrite[] = [
                    'mode' => $perms !== false ? ($perms & 0777) : -1,
                    'size' => (int) filesize($tempPath),
                    'path' => $tempPath,
                ];
            }
        };

        $this->assertTrue($this->invokeMethod($command, 'updateEnvFile', [$path, 'top-secret']));
        $this->assertNotEmpty($beforeWrite);
        foreach ($beforeWrite as $obs) {
            $this->assertSame(0600, $obs['mode']);
            $this->assertSame(0, $obs['mode'] & 0077);
            $this->assertSame(0, $obs['size'], 'Temp must still be empty before secrets');
            $this->assertFileDoesNotExist($obs['path'], 'Owned temp must be renamed away');
        }
        clearstatcache(true, $path);
        $final = fileperms($path);
        $this->assertNotFalse($final);
        $this->assertSame(0, $final & 0077);
        $this->assertSame([], glob(dirname($path) . '/.gemvc.tmp.*') ?: []);
    }

    public function testExclusiveCreationFailurePreservesOriginal(): void
    {
        $path = $this->projectRoot . '/.env';
        $original = "APP_ENV=dev\nSECRET=keep\n";
        file_put_contents($path, $original);

        $command = new class() extends AdminSetpassword {
            use SuppressesCliExit;

            protected function openExclusiveTemp(string $tempPath)
            {
                return false;
            }
        };

        $this->assertFalse($this->invokeMethod($command, 'updateEnvFile', [$path, 'x']));
        $this->assertSame($original, (string) file_get_contents($path));
        $this->assertSame([], glob(dirname($path) . '/.gemvc.tmp.*') ?: []);
    }

    public function testIncompleteWritePreservesOriginalAndCleansTemp(): void
    {
        $path = $this->projectRoot . '/.env';
        $original = "APP_ENV=dev\n";
        file_put_contents($path, $original);

        $command = new class() extends AdminSetpassword {
            use SuppressesCliExit;

            protected function writeStagingBytes($fh, string $payload): int|false
            {
                if ($payload === '') {
                    return 0;
                }

                return fwrite($fh, substr($payload, 0, 1));
            }
        };

        $this->assertFalse($this->invokeMethod($command, 'updateEnvFile', [$path, 'secret']));
        $this->assertSame($original, (string) file_get_contents($path));
        $this->assertSame([], glob(dirname($path) . '/.gemvc.tmp.*') ?: []);
    }

    public function testStagedVerificationFailurePreservesOriginal(): void
    {
        $path = $this->projectRoot . '/.env';
        $original = "APP_ENV=dev\n";
        file_put_contents($path, $original);

        $command = new class() extends AdminSetpassword {
            use SuppressesCliExit;

            protected function afterStagingClosed(string $tempPath): void
            {
                file_put_contents($tempPath, 'TAMPERED');
            }
        };

        $this->assertFalse($this->invokeMethod($command, 'updateEnvFile', [$path, 'secret']));
        $this->assertSame($original, (string) file_get_contents($path));
        $this->assertSame([], glob(dirname($path) . '/.gemvc.tmp.*') ?: []);
    }

    public function testRenameFailurePreservesOriginalAndCleansTemp(): void
    {
        $path = $this->projectRoot . '/.env';
        $original = "APP_ENV=dev\nKEEP=yes\n";
        file_put_contents($path, $original);

        $command = new class() extends AdminSetpassword {
            use SuppressesCliExit;

            protected function beforeReplaceDestination(string $tempPath, string $envPath): void
            {
                @unlink($tempPath);
            }
        };

        $this->assertFalse($this->invokeMethod($command, 'updateEnvFile', [$path, 'secret']));
        $this->assertSame($original, (string) file_get_contents($path));
        $this->assertSame([], glob(dirname($path) . '/.gemvc.tmp.*') ?: []);
    }

    public function testConcurrentDestinationModificationDetected(): void
    {
        $path = $this->projectRoot . '/.env';
        $original = "APP_ENV=dev\n";
        file_put_contents($path, $original);

        $command = new class() extends AdminSetpassword {
            use SuppressesCliExit;

            protected function afterStagingClosed(string $tempPath): void
            {
                file_put_contents(dirname($tempPath) . '/.env', "APP_ENV=changed\n");
            }
        };

        $this->assertFalse($this->invokeMethod($command, 'updateEnvFile', [$path, 'secret']));
        $this->assertSame("APP_ENV=changed\n", (string) file_get_contents($path));
        $this->assertStringNotContainsString('ADMIN_PASSWORD', (string) file_get_contents($path));
        $this->assertSame([], glob(dirname($path) . '/.gemvc.tmp.*') ?: []);
    }

    public function testOriginalPreservedWhenMergeFails(): void
    {
        $path = $this->projectRoot . '/.env';
        $original = "APP_ENV=dev\nADMIN_PASSWORD=\"unclosed\n";
        file_put_contents($path, $original);
        $command = $this->makeCommand(AdminSetpassword::class, [], []);
        $this->assertFalse($this->invokeMethod($command, 'updateEnvFile', [$path, 'x']));
        $this->assertSame($original, (string) file_get_contents($path));
    }

    public function testNoSecretInCommandOutput(): void
    {
        file_put_contents($this->projectRoot . '/.env', "APP_ENV=dev\n");
        $secret = 'S3cr3t$Value"never"';
        $command = new class($secret) extends AdminSetpassword {
            use SuppressesCliExit;

            public function __construct(private string $secret)
            {
                parent::__construct([], []);
            }

            protected function readPassword(string $prompt): ?string
            {
                return $this->secret;
            }
        };

        $out = $this->captureOutput(static function () use ($command): void {
            $command->execute();
        });
        $this->assertStringNotContainsString($secret, $out);
        $this->assertStringNotContainsString('S3cr3t', $out);
    }

    public function testAppendsAdminPasswordWithoutSplicingAppEnv(): void
    {
        $command = $this->makeCommand(AdminSetpassword::class, [], []);
        $merged = $this->invokeMethod($command, 'mergeAdminPassword', ["APP_ENV=dev\nOTHER=1\n", 'secret']);
        $this->assertIsString($merged);
        $this->assertSame("APP_ENV=dev\nOTHER=1\nADMIN_PASSWORD='secret'\n", $merged);

        $merged2 = $this->invokeMethod($command, 'mergeAdminPassword', ["OTHER=value\n", 'secret']);
        $this->assertIsString($merged2);
        $this->assertSame("OTHER=value\nADMIN_PASSWORD='secret'\n", $merged2);
    }

    public function testAppEnvInlineCommentAndFollowingDbSettingsPreserved(): void
    {
        $path = $this->projectRoot . '/.env';
        $original = "APP_ENV=dev # local\nDB_HOST=localhost\nDB_NAME=app\nDB_USER=root\nDB_PASSWORD=s3cret\n";
        file_put_contents($path, $original);
        $command = $this->makeCommand(AdminSetpassword::class, [], []);
        $this->assertTrue($this->invokeMethod($command, 'updateEnvFile', [$path, 'newpass']));

        $content = (string) file_get_contents($path);
        $this->assertStringStartsWith($original, $content);
        $this->assertSame($original . "ADMIN_PASSWORD='newpass'\n", $content);

        $parsed = $this->dotenvParse($content);
        $this->assertSame('dev', $parsed['APP_ENV']);
        $this->assertSame('localhost', $parsed['DB_HOST']);
        $this->assertSame('app', $parsed['DB_NAME']);
        $this->assertSame('root', $parsed['DB_USER']);
        $this->assertSame('s3cret', $parsed['DB_PASSWORD']);
        $this->assertSame('newpass', $parsed['ADMIN_PASSWORD']);
    }

    public function testCrLfFilePreservedOnReplaceWithoutDuplicatingCr(): void
    {
        $path = $this->projectRoot . '/.env';
        file_put_contents($path, "APP_ENV=dev\r\nOTHER=1\r\n");
        $command = $this->makeCommand(AdminSetpassword::class, [], []);
        $this->assertTrue($this->invokeMethod($command, 'updateEnvFile', [$path, 'x']));
        $content = (string) file_get_contents($path);
        $this->assertStringContainsString("\r\n", $content);
        $this->assertFalse(str_contains($content, "\r\r"), 'CRLF append must not duplicate CR');
        $this->assertSame("APP_ENV=dev\r\nOTHER=1\r\nADMIN_PASSWORD='x'\r\n", $content);
        $normalized = str_replace("\r\n", "\n", $content);
        $this->assertSame('x', $this->dotenvParse($normalized)['ADMIN_PASSWORD']);
        $this->assertSame('1', $this->dotenvParse($normalized)['OTHER']);
        $this->assertSame('dev', $this->dotenvParse($normalized)['APP_ENV']);
    }

    public function testProjectHelperLoadEnvRoundTripWhenAvailable(): void
    {
        $path = $this->projectRoot . '/.env';
        file_put_contents($path, "APP_ENV=dev\n");
        $password = 'pre$HOME$12"quote"';
        $command = $this->makeCommand(AdminSetpassword::class, [], []);
        $this->assertTrue($this->invokeMethod($command, 'updateEnvFile', [$path, $password]));

        \Gemvc\Helper\ProjectHelper::reset();
        \Gemvc\Helper\ProjectHelper::configure($this->projectRoot, []);
        unset($_ENV['ADMIN_PASSWORD']);
        putenv('ADMIN_PASSWORD');
        \Gemvc\Helper\ProjectHelper::loadEnv();
        $this->assertSame($password, $_ENV['ADMIN_PASSWORD'] ?? null);
    }

    /**
     * @return array<string, string>
     */
    private function dotenvParse(string $content): array
    {
        $tmp = tempnam(sys_get_temp_dir(), 'env');
        self::assertNotFalse($tmp);
        file_put_contents($tmp, $content);
        try {
            /** @var array<string, string> $vars */
            $vars = (new Dotenv())->parse((string) file_get_contents($tmp), $tmp);

            return $vars;
        } finally {
            @unlink($tmp);
        }
    }

    /**
     * @return array<string, string>
     */
    private function dotenvParseFile(string $path): array
    {
        return $this->dotenvParse((string) file_get_contents($path));
    }
}
