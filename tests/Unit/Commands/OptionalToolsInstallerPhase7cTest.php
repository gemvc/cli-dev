<?php

declare(strict_types=1);

namespace Gemvc\CliDev\Tests\Unit\Commands;

use Gemvc\CLI\Commands\OptionalToolsInstaller;
use Gemvc\CliDev\Tests\Support\CommandTestCase;
use Gemvc\CliDev\Tests\Support\SuppressesCliExit;

/**
 * Phase 7c regressions: F-38–F-40 plus F-72–F-77 review corrections.
 */
final class OptionalToolsInstallerPhase7cTest extends CommandTestCase
{
    private string $packagePath;

    private mixed $savedComposerBinary = false;

    private mixed $savedPath = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->packagePath = dirname(__DIR__, 3);
        $this->savedComposerBinary = getenv('COMPOSER_BINARY');
        $this->savedPath = getenv('PATH');
    }

    protected function tearDown(): void
    {
        $this->restoreEnv('COMPOSER_BINARY', $this->savedComposerBinary);
        $this->restoreEnv('PATH', $this->savedPath);
        parent::tearDown();
    }

    public function testComposerSuccessViaFakeExecutable(): void
    {
        file_put_contents($this->projectRoot . '/composer.json', '{}');
        $bin = $this->writeFakeComposer(0, 'ok');
        $this->setComposerBinary($bin);

        $installer = $this->makeTrackedInstaller(bypassResolver: false);
        $this->invokeMethod($installer, 'runComposerCommand', ['--version']);
        $this->assertSame(0, $installer->lastExitCode);
        $this->assertSame($this->projectRoot, $installer->lastCwd);
        $this->assertSame($installer->parentCwdBefore, $installer->parentCwdAfter);
    }

    public function testComposerPathContainingSpacesViaProductionResolver(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('Space-in-path executable probes are POSIX-oriented in this suite.');
        }

        file_put_contents($this->projectRoot . '/composer.json', '{}');
        $dir = $this->projectRoot . '/composer tools';
        mkdir($dir, 0777, true);
        $bin = $dir . '/composer wrapper';
        $this->writeFakeComposerAt($bin, 0, 'ok');
        $this->setComposerBinary($bin);

        $installer = $this->makeProductionResolverInstaller();
        $this->invokeMethod($installer, 'runComposerCommand', ['--version']);
        $this->assertSame([$bin], $installer->resolvedInvocation);
        $this->assertSame($this->projectRoot, $installer->lastCwd);
        $this->assertContains($bin, $installer->lastCommand);
    }

    public function testComposerProjectRelativePathViaProductionResolver(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('Project-relative executable bit semantics differ on Windows.');
        }

        file_put_contents($this->projectRoot . '/composer.json', '{}');
        mkdir($this->projectRoot . '/bin', 0777, true);
        $rel = 'bin/local-composer';
        $this->writeFakeComposerAt($this->projectRoot . '/' . $rel, 0, 'ok');
        $this->setComposerBinary($rel);

        $installer = $this->makeProductionResolverInstaller();
        $this->invokeMethod($installer, 'runComposerCommand', ['require --dev phpstan/phpstan']);
        $expected = $this->projectRoot . DIRECTORY_SEPARATOR . $rel;
        $this->assertSame([$expected], $installer->resolvedInvocation);
        $this->assertSame($expected, $installer->lastCommand[0] ?? null);
        $this->assertContains('phpstan/phpstan', $installer->lastCommand);
    }

    public function testComposerPharInvocationUsesPhpBinaryViaProductionResolver(): void
    {
        file_put_contents($this->projectRoot . '/composer.json', '{}');
        $phar = $this->projectRoot . '/composer.phar';
        $this->writeFakePhpComposerPhar($phar, 0);
        $this->setComposerBinary($phar);

        $installer = $this->makeProductionResolverInstaller();
        $this->invokeMethod($installer, 'runComposerCommand', ['require --dev phpstan/phpstan']);
        $this->assertSame([PHP_BINARY, $phar], $installer->resolvedInvocation);
        $this->assertSame(PHP_BINARY, $installer->lastCommand[0] ?? null);
        $this->assertSame($phar, $installer->lastCommand[1] ?? null);
        $this->assertContains('phpstan/phpstan', $installer->lastCommand);
    }

    public function testAvailabilityProbeFailureRejectsOverrideWithoutFallback(): void
    {
        file_put_contents($this->projectRoot . '/composer.json', '{}');
        $bin = $this->projectRoot . '/failing-probe-composer';
        $this->writeExecutable($bin, "#!/bin/sh\nexit 9\n");
        $this->setComposerBinary($bin);
        // Ensure PATH has a working composer name that must NOT be used after invalid override.
        $pathDir = $this->projectRoot . '/path-bin';
        mkdir($pathDir, 0777, true);
        $this->writeFakeComposerAt($pathDir . '/composer', 0, 'ok');
        $this->setPathPrefix($pathDir);

        $installer = $this->makeProductionResolverInstaller();
        $resolved = $this->invokeMethod($installer, 'resolveComposerInvocation');
        $this->assertNull($resolved);

        $output = $this->captureOutput(static fn () => $installer->installPhpstan());
        $this->assertStringContainsString('PHPStan package installation failed', $output);
        $this->assertStringContainsString('Composer is not available', $output);
        $this->assertStringNotContainsString('configuration created', $output);
    }

    public function testMissingComposerExecutableFailsWithoutTerminate(): void
    {
        file_put_contents($this->projectRoot . '/composer.json', '{}');
        $this->setComposerBinary($this->projectRoot . '/no-such-composer');

        $installer = $this->makeInstaller();
        $output = $this->captureOutput(static fn () => $installer->installPhpstan());
        $this->assertStringContainsString('PHPStan package installation failed', $output);
        $this->assertStringNotContainsString('installed successfully', $output);
    }

    public function testProcessLaunchFailureIsAccurate(): void
    {
        file_put_contents($this->projectRoot . '/composer.json', '{}');
        $installer = new class($this->projectRoot, $this->packagePath) extends OptionalToolsInstaller {
            use SuppressesCliExit;

            protected function resolveComposerInvocation(): ?array
            {
                return ['composer'];
            }

            protected function runArgvProcess(array $command, string $cwd): int
            {
                throw new \RuntimeException('Failed to start subprocess');
            }
        };

        $output = $this->captureOutput(static fn () => $installer->installPhpunit());
        $this->assertStringContainsString('PHPUnit package installation failed', $output);
        $this->assertStringContainsString('Failed to start subprocess', $output);
        $this->assertStringNotContainsString('installed successfully', $output);
    }

    public function testNonZeroComposerExitDoesNotLeakDiagnostics(): void
    {
        file_put_contents($this->projectRoot . '/composer.json', '{}');
        $secret = 'SECRET_TOKEN_SHOULD_NOT_LEAK_' . uniqid();
        $bin = $this->writeFakeComposer(1, "permission denied\n{$secret}\n");
        $this->setComposerBinary($bin);

        $installer = $this->makeInstaller();
        $output = $this->captureOutput(static fn () => $installer->installPhpstan());
        $this->assertStringContainsString('PHPStan package installation failed', $output);
        $this->assertStringContainsString('Composer diagnostics were not echoed', $output);
        $this->assertStringNotContainsString($secret, $output);
        $this->assertStringNotContainsString('permission denied', $output);
        $this->assertStringNotContainsString('installed successfully', $output);
    }

    public function testLargeStdoutStderrDoesNotDeadlock(): void
    {
        file_put_contents($this->projectRoot . '/composer.json', '{}');
        $bin = $this->projectRoot . '/noisy-composer';
        $this->writeExecutable(
            $bin,
            "#!/bin/sh\n"
            . "dd if=/dev/zero bs=1024 count=512 2>/dev/null\n"
            . "dd if=/dev/zero bs=1024 count=512 1>&2 2>/dev/null\n"
            . "exit 0\n"
        );
        $this->setComposerBinary($bin);

        $installer = $this->makeTrackedInstaller(bypassResolver: true);
        $started = microtime(true);
        $this->invokeMethod($installer, 'runComposerCommand', ['--version']);
        $elapsed = microtime(true) - $started;
        $this->assertLessThan(15.0, $elapsed, 'large pipe output must not deadlock');
        $this->assertSame(0, $installer->lastExitCode);
    }

    public function testParentCwdUnchangedAndProjectCwdUsed(): void
    {
        file_put_contents($this->projectRoot . '/composer.json', '{}');
        $marker = $this->projectRoot . '/cwd-marker.txt';
        $bin = $this->projectRoot . '/cwd-composer';
        $this->writeExecutable(
            $bin,
            "#!/bin/sh\npwd > " . escapeshellarg($marker) . "\nexit 0\n"
        );
        $this->setComposerBinary($bin);

        $parentBefore = getcwd();
        $installer = $this->makeInstaller();
        $this->invokeMethod($installer, 'runComposerCommand', ['--version']);
        $parentAfter = getcwd();

        $this->assertSame($parentBefore, $parentAfter);
        $this->assertFileExists($marker);
        $reported = trim((string) file_get_contents($marker));
        $this->assertSame(realpath($this->projectRoot), realpath($reported));
    }

    public function testLiteralArgumentPreservation(): void
    {
        file_put_contents($this->projectRoot . '/composer.json', '{}');
        $log = $this->projectRoot . '/argv.log';
        $bin = $this->projectRoot . '/argv-composer';
        $this->writeExecutable(
            $bin,
            "#!/bin/sh\nprintf '%s\\n' \"\$@\" > " . escapeshellarg($log) . "\nexit 0\n"
        );
        $this->setComposerBinary($bin);

        $installer = $this->makeInstaller();
        $this->invokeMethod($installer, 'runComposerCommand', ['require --dev phpstan/phpstan']);
        $lines = file($log, FILE_IGNORE_NEW_LINES) ?: [];
        $this->assertContains('require', $lines);
        $this->assertContains('--dev', $lines);
        $this->assertContains('phpstan/phpstan', $lines);
        $this->assertContains('--no-interaction', $lines);
        $this->assertContains('--no-scripts', $lines);
        $this->assertContains('--prefer-stable', $lines);
    }

    public function testMalformedComposerBinaryOverrideRejected(): void
    {
        file_put_contents($this->projectRoot . '/composer.json', '{}');
        $this->setComposerBinary('composer; rm -rf /');

        $installer = $this->makeInstaller();
        $output = $this->captureOutput(static fn () => $installer->installPhpstan());
        $this->assertStringContainsString('PHPStan package installation failed', $output);
        $this->assertStringContainsString('Composer is not available', $output);
    }

    public function testUnsupportedFlagLikeComposerBinaryRejected(): void
    {
        file_put_contents($this->projectRoot . '/composer.json', '{}');
        $this->setComposerBinary('--evil');

        $installer = $this->makeInstaller();
        $this->expectException(\RuntimeException::class);
        $this->invokeMethod($installer, 'runComposerCommand', ['--version']);
    }

    public function testPestSuccessViaFakeBinaryOnEmptyTestsDir(): void
    {
        mkdir($this->projectRoot . '/tests', 0777, true);
        $vendorBin = $this->projectRoot . '/vendor/bin';
        mkdir($vendorBin, 0777, true);
        $this->writeFakePestPhp($vendorBin . '/pest', 0);

        $installer = $this->makeTrackedInstaller(bypassResolver: true);
        $output = $this->captureOutput(fn () => $this->invokeMethod($installer, 'initializePest'));
        $this->assertStringContainsString('Pest initialized successfully', $output);
        $this->assertSame(0, $installer->lastExitCode);
        $this->assertContains('--init', $installer->lastCommand);
        $this->assertSame(PHP_BINARY, $installer->lastCommand[0] ?? null);
    }

    public function testPestInitFailureReportsPackageInstalledButInitFailed(): void
    {
        file_put_contents($this->projectRoot . '/composer.json', '{}');
        $bin = $this->writeFakeComposer(0, 'ok');
        $this->setComposerBinary($bin);

        $vendorBin = $this->projectRoot . '/vendor/bin';
        mkdir($vendorBin, 0777, true);
        $this->writeFakePestPhp($vendorBin . '/pest', 3, 'PEST_SECRET_DIAG');

        $installer = $this->makeInstaller();
        $output = $this->captureOutput(static fn () => $installer->installPest());
        $this->assertStringContainsString('Pest package installed, but initialization failed', $output);
        $this->assertStringNotContainsString('Pest installed successfully', $output);
        $this->assertStringNotContainsString('PEST_SECRET_DIAG', $output);
    }

    public function testPestSkipsWhenPhpunitConfigExists(): void
    {
        file_put_contents($this->projectRoot . '/phpunit.xml', '<phpunit/>');
        $vendorBin = $this->projectRoot . '/vendor/bin';
        mkdir($vendorBin, 0777, true);
        $ran = $this->projectRoot . '/pest-ran';
        $this->writeFakePestPhp($vendorBin . '/pest', 0, null, $ran);

        $installer = $this->makeInstaller();
        $output = $this->captureOutput(fn () => $this->invokeMethod($installer, 'initializePest'));
        $this->assertStringContainsString('Skipping pest --init', $output);
        $this->assertStringContainsString('Configure Pest manually', $output);
        $this->assertFileDoesNotExist($ran);
        $this->assertSame('<phpunit/>', file_get_contents($this->projectRoot . '/phpunit.xml'));
    }

    public function testPestSkipsWhenPestMarkerExists(): void
    {
        mkdir($this->projectRoot . '/tests', 0777, true);
        file_put_contents($this->projectRoot . '/tests/Pest.php', '<?php');
        $vendorBin = $this->projectRoot . '/vendor/bin';
        mkdir($vendorBin, 0777, true);
        $ran = $this->projectRoot . '/pest-ran';
        $this->writeFakePestPhp($vendorBin . '/pest', 0, null, $ran);

        $installer = $this->makeInstaller();
        $output = $this->captureOutput(fn () => $this->invokeMethod($installer, 'initializePest'));
        $this->assertStringContainsString('already initialized', $output);
        $this->assertFileDoesNotExist($ran);
    }

    public function testPestSkipsWhenTestsDirectoryHasCustomFiles(): void
    {
        mkdir($this->projectRoot . '/tests', 0777, true);
        file_put_contents($this->projectRoot . '/tests/CustomTest.php', "<?php\nclass CustomTest {}\n");
        $vendorBin = $this->projectRoot . '/vendor/bin';
        mkdir($vendorBin, 0777, true);
        $ran = $this->projectRoot . '/pest-ran';
        $this->writeFakePestPhp($vendorBin . '/pest', 0, null, $ran);

        $installer = $this->makeInstaller();
        $output = $this->captureOutput(fn () => $this->invokeMethod($installer, 'initializePest'));
        $this->assertStringContainsString('tests directory is not empty', $output);
        $this->assertStringContainsString('Configure Pest manually', $output);
        $this->assertFileDoesNotExist($ran);
        $this->assertSame("<?php\nclass CustomTest {}\n", file_get_contents($this->projectRoot . '/tests/CustomTest.php'));
    }

    public function testPestSkipsWhenTestsDirectoryIsSymlink(): void
    {
        $real = $this->projectRoot . '/real-tests';
        mkdir($real, 0777, true);
        file_put_contents($real . '/Keep.php', "<?php\n");
        symlink($real, $this->projectRoot . '/tests');
        $vendorBin = $this->projectRoot . '/vendor/bin';
        mkdir($vendorBin, 0777, true);
        $ran = $this->projectRoot . '/pest-ran';
        $this->writeFakePestPhp($vendorBin . '/pest', 0, null, $ran);

        $installer = $this->makeInstaller();
        $output = $this->captureOutput(fn () => $this->invokeMethod($installer, 'initializePest'));
        $this->assertStringContainsString('symlink', $output);
        $this->assertFileDoesNotExist($ran);
        $this->assertSame("<?php\n", file_get_contents($real . '/Keep.php'));
    }

    public function testPestAllowsInitWhenTestsDirectoryAbsent(): void
    {
        $vendorBin = $this->projectRoot . '/vendor/bin';
        mkdir($vendorBin, 0777, true);
        $this->writeFakePestPhp($vendorBin . '/pest', 0);

        $installer = $this->makeTrackedInstaller(bypassResolver: true);
        $outcome = $this->captureOutput(fn () => $this->invokeMethod($installer, 'initializePest'));
        $this->assertStringContainsString('Pest initialized successfully', $outcome);
    }

    public function testInstallPestReportsSafeSkipWithoutFalseSuccess(): void
    {
        file_put_contents($this->projectRoot . '/composer.json', '{}');
        mkdir($this->projectRoot . '/tests', 0777, true);
        file_put_contents($this->projectRoot . '/tests/ExistingTest.php', "<?php\n");
        $bin = $this->writeFakeComposer(0, 'ok');
        $this->setComposerBinary($bin);
        $vendorBin = $this->projectRoot . '/vendor/bin';
        mkdir($vendorBin, 0777, true);
        $ran = $this->projectRoot . '/pest-ran';
        $this->writeFakePestPhp($vendorBin . '/pest', 0, null, $ran);

        $installer = $this->makeInstaller();
        $output = $this->captureOutput(static fn () => $installer->installPest());
        $this->assertStringContainsString('Pest package installed; automatic initialization was skipped for safety', $output);
        $this->assertStringContainsString('Configure Pest manually', $output);
        $this->assertStringNotContainsString('Pest installed successfully (initialized)', $output);
        $this->assertFileDoesNotExist($ran);
    }

    public function testPhpstanConfigCreatedFresh(): void
    {
        $pkg = $this->projectRoot . '/pkg';
        $dir = $pkg . '/src/startup/common';
        mkdir($dir, 0777, true);
        file_put_contents($dir . '/phpstan.neon', "parameters:\n    level: 9\n");

        $installer = new class($this->projectRoot, $pkg) extends OptionalToolsInstaller {
            use SuppressesCliExit;
        };
        $output = $this->captureOutput(fn () => $this->invokeMethod($installer, 'copyPhpstanConfig'));
        $this->assertFileExists($this->projectRoot . '/phpstan.neon');
        $this->assertStringContainsString('level: 9', (string) file_get_contents($this->projectRoot . '/phpstan.neon'));
        $this->assertStringContainsString('PHPStan configuration copied', $output);
    }

    public function testPhpstanMissingTemplateDoesNotClaimSuccess(): void
    {
        file_put_contents($this->projectRoot . '/composer.json', '{}');
        $bin = $this->writeFakeComposer(0, 'ok');
        $this->setComposerBinary($bin);
        $emptyPkg = $this->projectRoot . '/empty-pkg';
        mkdir($emptyPkg, 0777, true);

        $installer = new class($this->projectRoot, $emptyPkg) extends OptionalToolsInstaller {
            use SuppressesCliExit;
        };
        $output = $this->captureOutput(static fn () => $installer->installPhpstan());
        $this->assertStringContainsString('configuration was not created (template missing)', $output);
        $this->assertStringNotContainsString('installed successfully', $output);
    }

    public function testPhpstanPreservedConfigAccurateMessage(): void
    {
        file_put_contents($this->projectRoot . '/composer.json', '{}');
        file_put_contents($this->projectRoot . '/phpstan.neon', "custom: true\n");
        $bin = $this->writeFakeComposer(0, 'ok');
        $this->setComposerBinary($bin);

        $pkg = $this->projectRoot . '/pkg';
        $dir = $pkg . '/src/startup/common';
        mkdir($dir, 0777, true);
        file_put_contents($dir . '/phpstan.neon', "parameters:\n    level: 9\n");

        $installer = new class($this->projectRoot, $pkg) extends OptionalToolsInstaller {
            use SuppressesCliExit;
        };
        $output = $this->captureOutput(static fn () => $installer->installPhpstan());
        $this->assertStringContainsString('existing configuration preserved', $output);
        $this->assertSame("custom: true\n", file_get_contents($this->projectRoot . '/phpstan.neon'));
    }

    public function testExistingCustomizedConfigsPreserved(): void
    {
        file_put_contents($this->projectRoot . '/phpstan.neon', "custom: true\n");
        file_put_contents($this->projectRoot . '/phpunit.xml', '<phpunit custom="1"/>');

        $pkg = $this->projectRoot . '/pkg';
        $dir = $pkg . '/src/startup/common';
        mkdir($dir, 0777, true);
        file_put_contents($dir . '/phpstan.neon', "parameters:\n    level: 9\n");

        $installer = new class($this->projectRoot, $pkg) extends OptionalToolsInstaller {
            use SuppressesCliExit;
        };
        $this->invokeMethod($installer, 'copyPhpstanConfig');
        $this->invokeMethod($installer, 'createPhpunitConfig');

        $this->assertSame("custom: true\n", file_get_contents($this->projectRoot . '/phpstan.neon'));
        $this->assertSame('<phpunit custom="1"/>', file_get_contents($this->projectRoot . '/phpunit.xml'));
    }

    public function testSymlinkAndDanglingSymlinkRefused(): void
    {
        $target = $this->projectRoot . '/real-phpstan.neon';
        file_put_contents($target, "orig\n");
        symlink($target, $this->projectRoot . '/phpstan.neon');
        symlink($this->projectRoot . '/missing-phpunit.xml', $this->projectRoot . '/phpunit.xml');

        $pkg = $this->projectRoot . '/pkg';
        $dir = $pkg . '/src/startup/common';
        mkdir($dir, 0777, true);
        file_put_contents($dir . '/phpstan.neon', "new\n");

        $installer = new class($this->projectRoot, $pkg) extends OptionalToolsInstaller {
            use SuppressesCliExit;
        };
        $out1 = $this->captureOutput(fn () => $this->invokeMethod($installer, 'copyPhpstanConfig'));
        $out2 = $this->captureOutput(fn () => $this->invokeMethod($installer, 'createPhpunitConfig'));

        $this->assertStringContainsString('symlink', $out1);
        $this->assertStringContainsString('symlink', $out2);
        $this->assertSame("orig\n", file_get_contents($target));
        $this->assertTrue(is_link($this->projectRoot . '/phpstan.neon'));
        $this->assertTrue(is_link($this->projectRoot . '/phpunit.xml'));
        $this->assertFalse(file_exists($this->projectRoot . '/missing-phpunit.xml'));
    }

    public function testNonRegularDestinationRefused(): void
    {
        mkdir($this->projectRoot . '/phpunit.xml', 0777, true);
        $installer = $this->makeInstaller();
        $output = $this->captureOutput(fn () => $this->invokeMethod($installer, 'createPhpunitConfig'));
        $this->assertStringContainsString('not a regular file', $output);
        $ref = new \ReflectionProperty(OptionalToolsInstaller::class, 'lastConfigOutcome');
        $this->assertSame('failed', $ref->getValue($installer));
    }

    public function testUnsetConfigOutcomeIsNeverSuccess(): void
    {
        file_put_contents($this->projectRoot . '/composer.json', '{}');
        $bin = $this->writeFakeComposer(0, 'ok');
        $this->setComposerBinary($bin);

        $installer = new class($this->projectRoot, $this->packagePath) extends OptionalToolsInstaller {
            use SuppressesCliExit;

            protected function copyPhpstanConfig(): void
            {
                // Empty override leaves lastConfigOutcome unset.
            }
        };

        $output = $this->captureOutput(static fn () => $installer->installPhpstan());
        $this->assertStringContainsString('configuration status could not be confirmed', $output);
        $this->assertStringNotContainsString('installed successfully', $output);
    }

    public function testUnsetPestInitOutcomeIsNeverSuccess(): void
    {
        file_put_contents($this->projectRoot . '/composer.json', '{}');
        $bin = $this->writeFakeComposer(0, 'ok');
        $this->setComposerBinary($bin);

        $installer = new class($this->projectRoot, $this->packagePath) extends OptionalToolsInstaller {
            use SuppressesCliExit;

            protected function initializePest(): void
            {
                // Empty override leaves lastPestInitOutcome unset.
            }
        };

        $output = $this->captureOutput(static fn () => $installer->installPest());
        $this->assertStringContainsString('initialization status could not be confirmed', $output);
        $this->assertStringNotContainsString('Pest installed successfully (initialized)', $output);
        $this->assertStringContainsString('Configure Pest manually', $output);
    }

    public function testVoidConfigExtensionSignaturesPreserved(): void
    {
        $copy = new \ReflectionMethod(OptionalToolsInstaller::class, 'copyPhpstanConfig');
        $create = new \ReflectionMethod(OptionalToolsInstaller::class, 'createPhpunitConfig');
        $this->assertSame('void', (string) $copy->getReturnType());
        $this->assertSame('void', (string) $create->getReturnType());
    }

    public function testExclusiveWriteCleanupUsesHandleFstatOwnership(): void
    {
        $installer = new class($this->projectRoot, $this->packagePath) extends OptionalToolsInstaller {
            use SuppressesCliExit;

            /** @var array{dev: int|string, ino: int|string}|null */
            public ?array $capturedHandleIdentity = null;

            protected function afterExclusiveOpen(string $path, $handle): void
            {
                $stat = fstat($handle);
                if ($stat !== false) {
                    $this->capturedHandleIdentity = ['dev' => $stat['dev'], 'ino' => $stat['ino']];
                }
            }

            protected function exclusiveWriteChunk($handle, string $content): int|false
            {
                fwrite($handle, 'partial');

                return 7;
            }
        };

        try {
            $this->invokeMethod($installer, 'createPhpunitConfig');
            $this->fail('expected exception');
        } catch (\RuntimeException) {
            $this->assertNotNull($installer->capturedHandleIdentity);
            $this->assertFileDoesNotExist($this->projectRoot . '/phpunit.xml');
        }
    }

    public function testFailedExclusiveCreationReported(): void
    {
        $installer = new class($this->projectRoot, $this->packagePath) extends OptionalToolsInstaller {
            use SuppressesCliExit;

            protected function writeExclusiveFile(string $path, string $content): bool
            {
                return false;
            }
        };

        $this->expectException(\RuntimeException::class);
        $this->invokeMethod($installer, 'createPhpunitConfig');
    }

    public function testIncompleteWriteUsesProductionLifecycleAndCleansOwnedFile(): void
    {
        $installer = new class($this->projectRoot, $this->packagePath) extends OptionalToolsInstaller {
            use SuppressesCliExit;

            protected function exclusiveWriteChunk($handle, string $content): int|false
            {
                $partial = substr($content, 0, max(1, (int) floor(strlen($content) / 2)));
                fwrite($handle, $partial);

                return strlen($partial);
            }
        };

        try {
            $this->invokeMethod($installer, 'createPhpunitConfig');
            $this->fail('expected exception');
        } catch (\RuntimeException) {
            $this->assertFileDoesNotExist($this->projectRoot . '/phpunit.xml');
        }
    }

    public function testIncompleteWriteDoesNotDeleteReplacedUnownedFile(): void
    {
        $replacementContent = "UNOWNED_REPLACEMENT\n";
        $installer = new class($this->projectRoot, $this->packagePath, $replacementContent) extends OptionalToolsInstaller {
            use SuppressesCliExit;

            public function __construct(
                string $basePath,
                string $packagePath,
                private string $replacement
            ) {
                parent::__construct($basePath, $packagePath);
            }

            protected function exclusiveWriteChunk($handle, string $content): int|false
            {
                fwrite($handle, 'partial');

                return 7;
            }

            protected function beforeExclusiveCleanup(string $path): void
            {
                @unlink($path);
                file_put_contents($path, $this->replacement);
            }
        };

        try {
            $this->invokeMethod($installer, 'createPhpunitConfig');
            $this->fail('expected exception');
        } catch (\RuntimeException) {
            $this->assertFileExists($this->projectRoot . '/phpunit.xml');
            $this->assertSame($replacementContent, file_get_contents($this->projectRoot . '/phpunit.xml'));
        }
    }

    public function testIncompleteWriteDoesNotDeleteSameSizeExternalReplacement(): void
    {
        // Same byte length as the incomplete exclusive write ("partial" = 7) — size alone
        // must not prove ownership. Open-handle identity must preserve the replacement (F-132).
        $replacementContent = 'REPLACE'; // strlen 7
        $this->assertSame(7, strlen($replacementContent));
        $installer = new class($this->projectRoot, $this->packagePath, $replacementContent) extends OptionalToolsInstaller {
            use SuppressesCliExit;

            public function __construct(
                string $basePath,
                string $packagePath,
                private string $replacement
            ) {
                parent::__construct($basePath, $packagePath);
            }

            protected function exclusiveWriteChunk($handle, string $content): int|false
            {
                fwrite($handle, 'partial');

                return 7;
            }

            protected function beforeExclusiveCleanup(string $path): void
            {
                @unlink($path);
                file_put_contents($path, $this->replacement);
            }
        };

        try {
            $this->invokeMethod($installer, 'createPhpunitConfig');
            $this->fail('expected exception');
        } catch (\RuntimeException) {
            $this->assertFileExists($this->projectRoot . '/phpunit.xml');
            $this->assertSame($replacementContent, file_get_contents($this->projectRoot . '/phpunit.xml'));
        }
    }

    public function testFalseWriteReturnDoesNotDeleteSameSizeExternalReplacement(): void
    {
        $replacementContent = 'XXXXXXX'; // 7 bytes
        $installer = new class($this->projectRoot, $this->packagePath, $replacementContent) extends OptionalToolsInstaller {
            use SuppressesCliExit;

            public function __construct(
                string $basePath,
                string $packagePath,
                private string $replacement
            ) {
                parent::__construct($basePath, $packagePath);
            }

            protected function exclusiveWriteChunk($handle, string $content): int|false
            {
                return false;
            }

            protected function beforeExclusiveCleanup(string $path): void
            {
                @unlink($path);
                file_put_contents($path, $this->replacement);
            }
        };

        try {
            $this->invokeMethod($installer, 'createPhpunitConfig');
            $this->fail('expected exception');
        } catch (\RuntimeException) {
            $this->assertFileExists($this->projectRoot . '/phpunit.xml');
            $this->assertSame($replacementContent, file_get_contents($this->projectRoot . '/phpunit.xml'));
        }
    }

    public function testNoMutationOfUnrelatedFiles(): void
    {
        file_put_contents($this->projectRoot . '/composer.json', '{}');
        file_put_contents($this->projectRoot . '/README.md', 'keep-me');
        file_put_contents($this->projectRoot . '/.env', 'SECRET=1');

        $pkg = $this->projectRoot . '/pkg';
        $dir = $pkg . '/src/startup/common';
        mkdir($dir, 0777, true);
        file_put_contents($dir . '/phpstan.neon', "parameters: {}\n");

        $installer = new class($this->projectRoot, $pkg) extends OptionalToolsInstaller {
            use SuppressesCliExit;

            protected function runComposerCommand(string $command): void
            {
            }
        };
        $installer->installPhpstan();
        $installer->installPhpunit();

        $this->assertSame('keep-me', file_get_contents($this->projectRoot . '/README.md'));
        $this->assertSame('SECRET=1', file_get_contents($this->projectRoot . '/.env'));
        $this->assertSame('{}', file_get_contents($this->projectRoot . '/composer.json'));
    }

    public function testMissingStdinReturnsControl(): void
    {
        $installer = new class($this->projectRoot, $this->packagePath) extends OptionalToolsInstaller {
            use SuppressesCliExit;

            protected function readStdinLine(): string|false
            {
                return false;
            }
        };

        $output = $this->captureOutput(static function () use ($installer): void {
            $installer->offerPhpstanInstallation();
            $installer->offerTestingFrameworkInstallation();
        });
        $this->assertStringContainsString('skipped (no input)', $output);
        $this->assertStringNotContainsString('installed successfully', $output);
    }

    public function testRealEofReturnsControlWithoutSuccessClaim(): void
    {
        $script = $this->projectRoot . '/eof-prompt.php';
        $stdoutFile = $this->projectRoot . '/eof-stdout.txt';
        $stderrFile = $this->projectRoot . '/eof-stderr.txt';
        $autoload = dirname(__DIR__, 3) . '/vendor/autoload.php';
        file_put_contents(
            $script,
            '<?php
require ' . var_export($autoload, true) . ';
use Gemvc\CLI\Commands\OptionalToolsInstaller;
$i = new class(' . var_export($this->projectRoot, true) . ', ' . var_export($this->packagePath, true) . ') extends OptionalToolsInstaller {
    protected function error(string $message): void { fwrite(STDERR, "ERROR_CALLED\n"); exit(99); }
    protected function success(string $message, bool $shouldExit = true): void { fwrite(STDERR, "SUCCESS_EXIT\n"); exit(98); }
};
$i->offerPhpstanInstallation();
echo "RETURNED_EOF\n";
'
        );

        $result = $this->runBoundedSubprocess(
            [PHP_BINARY, $script],
            $this->projectRoot,
            $stdoutFile,
            $stderrFile,
            closeStdin: true,
            timeoutSeconds: 10
        );
        $this->assertSame(0, $result['code'], $result['stderr']);
        $this->assertStringContainsString('RETURNED_EOF', $result['stdout']);
        $this->assertStringContainsString('skipped (no input)', $result['stdout']);
        $this->assertStringNotContainsString('ERROR_CALLED', $result['stderr']);
        $this->assertStringNotContainsString('installed successfully', $result['stdout']);
    }

    public function testComposerFailureReturnsControl(): void
    {
        file_put_contents($this->projectRoot . '/composer.json', '{}');
        $bin = $this->writeFakeComposer(7, 'boom');
        $this->setComposerBinary($bin);

        $installer = $this->makeInstaller();
        $continued = false;
        $output = $this->captureOutput(static function () use ($installer, &$continued): void {
            $installer->installPhpstan();
            $continued = true;
            $installer->installPhpunit();
        });
        $this->assertTrue($continued);
        $this->assertStringContainsString('PHPStan package installation failed', $output);
        $this->assertStringContainsString('PHPUnit package installation failed', $output);
    }

    public function testConfigCreationFailureReturnsControl(): void
    {
        file_put_contents($this->projectRoot . '/composer.json', '{}');
        mkdir($this->projectRoot . '/phpunit.xml', 0777, true);

        $installer = new class($this->projectRoot, $this->packagePath) extends OptionalToolsInstaller {
            use SuppressesCliExit;

            protected function runComposerCommand(string $command): void
            {
            }
        };

        $continued = false;
        $output = $this->captureOutput(static function () use ($installer, &$continued): void {
            $installer->installPhpunit();
            $continued = true;
        });
        $this->assertTrue($continued);
        $this->assertStringContainsString('PHPUnit package installed, but configuration failed', $output);
        $this->assertStringNotContainsString('PHPUnit installed successfully', $output);
    }

    public function testNonInteractiveSkipPreserved(): void
    {
        $output = $this->captureOutput(fn () => $this->makeInstaller(true)->offerOptionalTools());
        $this->assertStringContainsString('Skipped optional tools installation (non-interactive mode)', $output);
    }

    public function testSuccessfulOptionalInstallPreservesContract(): void
    {
        file_put_contents($this->projectRoot . '/composer.json', '{}');
        $bin = $this->writeFakeComposer(0, 'ok');
        $this->setComposerBinary($bin);

        $pkg = $this->projectRoot . '/pkg';
        $dir = $pkg . '/src/startup/common';
        mkdir($dir, 0777, true);
        file_put_contents($dir . '/phpstan.neon', "parameters: {}\n");

        $installer = new class($this->projectRoot, $pkg) extends OptionalToolsInstaller {
            use SuppressesCliExit;
        };

        $output = $this->captureOutput(static fn () => $installer->installPhpstan());
        $this->assertStringContainsString('PHPStan installed successfully (configuration created)', $output);
        $this->assertFileExists($this->projectRoot . '/phpstan.neon');
    }

    public function testSubprocessNonTerminationEvidence(): void
    {
        $script = $this->projectRoot . '/nonterm.php';
        $stdoutFile = $this->projectRoot . '/nonterm-stdout.txt';
        $stderrFile = $this->projectRoot . '/nonterm-stderr.txt';
        $autoload = dirname(__DIR__, 3) . '/vendor/autoload.php';
        $broken = $this->projectRoot . '/missing-composer-bin';
        file_put_contents($this->projectRoot . '/composer.json', '{}');
        file_put_contents(
            $script,
            '<?php
require ' . var_export($autoload, true) . ';
use Gemvc\CLI\Commands\OptionalToolsInstaller;
putenv(' . var_export('COMPOSER_BINARY=' . $broken, true) . ');
$_ENV["COMPOSER_BINARY"] = ' . var_export($broken, true) . ';
$i = new class(' . var_export($this->projectRoot, true) . ', ' . var_export($this->packagePath, true) . ') extends OptionalToolsInstaller {
    protected function error(string $message): void { fwrite(STDERR, "ERROR_CALLED\n"); exit(99); }
    protected function success(string $message, bool $shouldExit = true): void { fwrite(STDERR, "SUCCESS_EXIT\n"); exit(98); }
};
$i->installPhpstan();
$i->installPhpunit();
echo "RETURNED\n";
'
        );

        $result = $this->runBoundedSubprocess(
            [PHP_BINARY, $script],
            $this->projectRoot,
            $stdoutFile,
            $stderrFile,
            closeStdin: true,
            timeoutSeconds: 15
        );

        $this->assertSame(0, $result['code'], $result['stderr']);
        $this->assertStringContainsString('RETURNED', $result['stdout']);
        $this->assertStringContainsString('PHPStan package installation failed', $result['stdout']);
        $this->assertStringContainsString('PHPUnit package installation failed', $result['stdout']);
        $this->assertStringContainsString('Composer is not available', $result['stdout']);
        $this->assertStringNotContainsString('ERROR_CALLED', $result['stderr']);
        $this->assertStringNotContainsString('SUCCESS_EXIT', $result['stderr']);
    }

    public function testHandleComposerFailureOriginalSignatureCompatibility(): void
    {
        $seenOutput = null;
        $seenCommand = null;
        $installer = new class($this->projectRoot, $this->packagePath) extends OptionalToolsInstaller {
            use SuppressesCliExit;

            /** @var array<int, string>|null */
            public ?array $receivedOutput = null;
            public ?string $receivedCommand = null;

            protected function handleComposerFailure(array $output, string $command): void
            {
                $this->receivedOutput = $output;
                $this->receivedCommand = $command;
                parent::handleComposerFailure($output, $command);
            }
        };

        $caught = null;
        $output = $this->captureOutput(function () use ($installer, &$caught): void {
            try {
                $ref = new \ReflectionProperty(OptionalToolsInstaller::class, 'lastComposerExitCode');
                $ref->setValue($installer, 42);
                $this->invokeMethod($installer, 'handleComposerFailure', [
                    ['Composer exited with status 42 (diagnostics suppressed)'],
                    'require --dev pestphp/pest',
                ]);
            } catch (\RuntimeException $e) {
                $caught = $e;
            }
        });

        $this->assertInstanceOf(\RuntimeException::class, $caught);
        $this->assertSame('Composer command failed', $caught->getMessage());
        $this->assertSame('require --dev pestphp/pest', $installer->receivedCommand);
        $this->assertIsArray($installer->receivedOutput);
        $this->assertStringContainsString('diagnostics suppressed', $installer->receivedOutput[0] ?? '');
        $this->assertStringContainsString('exit 42', $output);
        $this->assertStringContainsString('diagnostics were not echoed', $output);
        $this->assertStringNotContainsString('Permission denied', $output);
    }

    /**
     * @return object&OptionalToolsInstaller&object{
     *   lastExitCode: int,
     *   lastCwd: ?string,
     *   lastCommand: list<string>,
     *   parentCwdBefore: ?string,
     *   parentCwdAfter: ?string
     * }
     */
    private function makeTrackedInstaller(bool $bypassResolver = true): object
    {
        return new class($this->projectRoot, $this->packagePath, $bypassResolver) extends OptionalToolsInstaller {
            use SuppressesCliExit;

            public int $lastExitCode = -1;
            public ?string $lastCwd = null;
            /** @var list<string> */
            public array $lastCommand = [];
            public ?string $parentCwdBefore = null;
            public ?string $parentCwdAfter = null;

            public function __construct(
                string $basePath,
                string $packagePath,
                private bool $bypassResolver
            ) {
                parent::__construct($basePath, $packagePath);
            }

            protected function resolveComposerInvocation(): ?array
            {
                if (!$this->bypassResolver) {
                    return parent::resolveComposerInvocation();
                }
                $env = getenv('COMPOSER_BINARY');
                if (is_string($env) && $env !== '') {
                    return [$env];
                }

                return parent::resolveComposerInvocation();
            }

            protected function isUsableComposerInvocation(array $invocation): bool
            {
                if (!$this->bypassResolver) {
                    return parent::isUsableComposerInvocation($invocation);
                }

                return true;
            }

            protected function runArgvProcess(array $command, string $cwd): int
            {
                $this->parentCwdBefore = getcwd() ?: null;
                $this->lastCommand = $command;
                $this->lastCwd = $cwd;
                $code = parent::runArgvProcess($command, $cwd);
                $this->lastExitCode = $code;
                $this->parentCwdAfter = getcwd() ?: null;

                return $code;
            }
        };
    }

    /**
     * @return object&OptionalToolsInstaller&object{
     *   resolvedInvocation: list<string>|null,
     *   lastCommand: list<string>,
     *   lastCwd: ?string
     * }
     */
    private function makeProductionResolverInstaller(): object
    {
        return new class($this->projectRoot, $this->packagePath) extends OptionalToolsInstaller {
            use SuppressesCliExit;

            /** @var list<string>|null */
            public ?array $resolvedInvocation = null;
            /** @var list<string> */
            public array $lastCommand = [];
            public ?string $lastCwd = null;

            protected function resolveComposerInvocation(): ?array
            {
                $this->resolvedInvocation = parent::resolveComposerInvocation();

                return $this->resolvedInvocation;
            }

            protected function runArgvProcess(array $command, string $cwd): int
            {
                // Record only non-probe executions (availability probe ends with --version alone pair).
                if (!(count($command) >= 2 && $command[array_key_last($command)] === '--version'
                    && ($command[array_key_last($command) - 1] ?? null) === '--no-interaction'
                    && !in_array('require', $command, true))) {
                    $this->lastCommand = $command;
                    $this->lastCwd = $cwd;
                } elseif ($this->lastCommand === []) {
                    // Still capture probe cwd consistency for --version-only runs under test.
                    $this->lastCommand = $command;
                    $this->lastCwd = $cwd;
                } else {
                    $this->lastCommand = $command;
                    $this->lastCwd = $cwd;
                }

                return parent::runArgvProcess($command, $cwd);
            }
        };
    }

    /**
     * @param list<string> $command
     * @return array{code: int, stdout: string, stderr: string}
     */
    private function runBoundedSubprocess(
        array $command,
        string $cwd,
        string $stdoutFile,
        string $stderrFile,
        bool $closeStdin,
        int $timeoutSeconds
    ): array {
        @unlink($stdoutFile);
        @unlink($stderrFile);
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['file', $stdoutFile, 'w'],
            2 => ['file', $stderrFile, 'w'],
        ];
        $proc = proc_open($command, $descriptors, $pipes, $cwd, null, ['bypass_shell' => true]);
        $this->assertIsResource($proc);
        if ($closeStdin && isset($pipes[0]) && is_resource($pipes[0])) {
            fclose($pipes[0]);
        }

        $deadline = microtime(true) + $timeoutSeconds;
        $status = ['running' => true, 'exitcode' => -1];
        while (microtime(true) < $deadline) {
            $status = proc_get_status($proc);
            if (!$status['running']) {
                break;
            }
            usleep(50000);
        }
        if ($status['running']) {
            proc_terminate($proc, 9);
            $code = proc_close($proc);
            @unlink($stdoutFile);
            @unlink($stderrFile);
            $this->fail('subprocess exceeded timeout of ' . $timeoutSeconds . 's');
        }
        $code = proc_close($proc);
        if ($status['exitcode'] !== -1) {
            $code = $status['exitcode'];
        }
        $stdout = is_file($stdoutFile) ? (string) file_get_contents($stdoutFile) : '';
        $stderr = is_file($stderrFile) ? (string) file_get_contents($stderrFile) : '';
        @unlink($stdoutFile);
        @unlink($stderrFile);

        return ['code' => $code, 'stdout' => $stdout, 'stderr' => $stderr];
    }

    private function writeFakeComposer(int $exitCode, string $stderrPayload): string
    {
        $bin = $this->projectRoot . '/fake-composer-' . $exitCode . '-' . substr(uniqid(), -6);
        $this->writeFakeComposerAt($bin, $exitCode, $stderrPayload);

        return $bin;
    }

    private function writeFakeComposerAt(string $bin, int $exitCode, string $stderrPayload): void
    {
        $this->writeExecutable(
            $bin,
            "#!/bin/sh\n"
            . "for arg in \"\$@\"; do\n"
            . "  if [ \"\$arg\" = \"--version\" ]; then exit 0; fi\n"
            . "done\n"
            . "echo " . escapeshellarg($stderrPayload) . " 1>&2\n"
            . "exit {$exitCode}\n"
        );
    }

    private function writeFakePhpComposerPhar(string $path, int $nonVersionExit): void
    {
        $this->writeExecutable(
            $path,
            "<?php\ndeclare(strict_types=1);\n"
            . "\$args = \$argv;\n"
            . "array_shift(\$args);\n"
            . "if (in_array('--version', \$args, true)) { exit(0); }\n"
            . "exit({$nonVersionExit});\n"
        );
    }

    private function writeExecutable(string $path, string $contents): void
    {
        file_put_contents($path, $contents);
        chmod($path, 0755);
    }

    private function writeFakePestPhp(
        string $path,
        int $exitCode,
        ?string $stderrPayload = null,
        ?string $touchPath = null
    ): void {
        $body = "<?php\ndeclare(strict_types=1);\n";
        if ($touchPath !== null) {
            $body .= 'file_put_contents(' . var_export($touchPath, true) . ", \"ran\\n\");\n";
        }
        if ($stderrPayload !== null) {
            $body .= 'fwrite(STDERR, ' . var_export($stderrPayload . "\n", true) . ");\n";
        }
        $body .= "exit({$exitCode});\n";
        $this->writeExecutable($path, $body);
    }

    private function setComposerBinary(string $value): void
    {
        putenv('COMPOSER_BINARY=' . $value);
        $_ENV['COMPOSER_BINARY'] = $value;
    }

    private function setPathPrefix(string $dir): void
    {
        $current = getenv('PATH');
        $path = $dir . PATH_SEPARATOR . (is_string($current) ? $current : '');
        putenv('PATH=' . $path);
        $_ENV['PATH'] = $path;
    }

    private function restoreEnv(string $name, mixed $previous): void
    {
        if ($previous === false) {
            putenv($name);
            unset($_ENV[$name]);
        } else {
            putenv($name . '=' . $previous);
            $_ENV[$name] = $previous;
        }
    }
}
