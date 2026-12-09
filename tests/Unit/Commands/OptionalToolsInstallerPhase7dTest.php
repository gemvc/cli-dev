<?php

declare(strict_types=1);

namespace Gemvc\CliDev\Tests\Unit\Commands;

use Gemvc\CLI\Commands\OptionalToolsInstaller;
use Gemvc\CliDev\Tests\Support\CommandTestCase;
use Gemvc\CliDev\Tests\Support\SuppressesCliExit;

/**
 * Phase 7d (F-96): additive optional-tool session outcomes.
 */
final class OptionalToolsInstallerPhase7dTest extends CommandTestCase
{
    private string $packagePath;

    private mixed $savedComposerBinary = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->packagePath = dirname(__DIR__, 3);
        $this->savedComposerBinary = getenv('COMPOSER_BINARY');
    }

    protected function tearDown(): void
    {
        $this->restoreEnv('COMPOSER_BINARY', $this->savedComposerBinary);
        parent::tearDown();
    }

    public function testConstructorDefaultsAreNotAttempted(): void
    {
        $installer = parent::makeInstaller();
        $outcomes = $installer->getOptionalToolsSessionOutcomes();
        foreach (['phpstan', 'phpunit', 'pest'] as $tool) {
            $this->assertSame('not_attempted', $outcomes[$tool]['status']);
            $this->assertNull($outcomes[$tool]['reason']);
        }
    }

    public function testNonInteractiveMarksAllSkipped(): void
    {
        $installer = new class($this->projectRoot, $this->packagePath, true) extends OptionalToolsInstaller {
            use SuppressesCliExit;
        };
        $this->captureOutput(static fn () => $installer->offerOptionalTools());
        $outcomes = $installer->getOptionalToolsSessionOutcomes();
        foreach (['phpstan', 'phpunit', 'pest'] as $tool) {
            $this->assertSame('skipped', $outcomes[$tool]['status']);
            $this->assertSame('non_interactive', $outcomes[$tool]['reason']);
        }
    }

    public function testUserDeclinePhpstanAndTestingFramework(): void
    {
        $installer = $this->makeStdinInstaller(["n\n", "3\n"]);
        $this->captureOutput(static fn () => $installer->offerOptionalTools());
        $outcomes = $installer->getOptionalToolsSessionOutcomes();
        $this->assertSame('skipped', $outcomes['phpstan']['status']);
        $this->assertSame('user_decline', $outcomes['phpstan']['reason']);
        $this->assertSame('skipped', $outcomes['phpunit']['status']);
        $this->assertSame('user_decline', $outcomes['phpunit']['reason']);
        $this->assertSame('skipped', $outcomes['pest']['status']);
        $this->assertSame('user_decline', $outcomes['pest']['reason']);
    }

    public function testEofSkipsWithoutSuccessClaim(): void
    {
        $installer = $this->makeStdinInstaller([false, false]);
        $this->captureOutput(static fn () => $installer->offerOptionalTools());
        $outcomes = $installer->getOptionalToolsSessionOutcomes();
        $this->assertSame('skipped', $outcomes['phpstan']['status']);
        $this->assertSame('eof', $outcomes['phpstan']['reason']);
        $this->assertSame('skipped', $outcomes['phpunit']['status']);
        $this->assertSame('eof', $outcomes['phpunit']['reason']);
        $this->assertSame('skipped', $outcomes['pest']['status']);
        $this->assertSame('eof', $outcomes['pest']['reason']);
    }

    public function testPhpstanCompletedAndPhpunitCompleted(): void
    {
        file_put_contents($this->projectRoot . '/composer.json', '{}');
        $this->setComposerBinary($this->writeFakeComposer(0, 'ok'));

        $installer = $this->makeStdinInstaller(["y\n", "1\n"], bypassResolver: true);
        $this->captureOutput(static fn () => $installer->offerOptionalTools());
        $outcomes = $installer->getOptionalToolsSessionOutcomes();
        $this->assertSame('completed', $outcomes['phpstan']['status']);
        $this->assertSame('configuration_created', $outcomes['phpstan']['reason']);
        $this->assertSame('completed', $outcomes['phpunit']['status']);
        $this->assertSame('configuration_created', $outcomes['phpunit']['reason']);
        $this->assertSame('not_attempted', $outcomes['pest']['status']);
    }

    public function testPackageFailureIsFailed(): void
    {
        file_put_contents($this->projectRoot . '/composer.json', '{}');
        $this->setComposerBinary($this->writeFakeComposer(1, 'fail'));

        $installer = $this->makeTrackedComposerInstaller();
        $this->captureOutput(static fn () => $installer->installPhpstan());
        $outcomes = $installer->getOptionalToolsSessionOutcomes();
        $this->assertSame('failed', $outcomes['phpstan']['status']);
        $this->assertSame('package_install_failed', $outcomes['phpstan']['reason']);
    }

    public function testPartialWhenConfigTemplateMissing(): void
    {
        file_put_contents($this->projectRoot . '/composer.json', '{}');
        $this->setComposerBinary($this->writeFakeComposer(0, 'ok'));

        $installer = $this->makeTrackedComposerInstaller();
        // Point packagePath at a directory without the template.
        $ref = new \ReflectionProperty(OptionalToolsInstaller::class, 'packagePath');
        $ref->setValue($installer, $this->projectRoot);

        $this->captureOutput(static fn () => $installer->installPhpstan());
        $outcomes = $installer->getOptionalToolsSessionOutcomes();
        $this->assertSame('partial', $outcomes['phpstan']['status']);
        $this->assertSame('configuration_template_missing', $outcomes['phpstan']['reason']);
    }

    public function testPartialWhenConfigWriteThrows(): void
    {
        file_put_contents($this->projectRoot . '/composer.json', '{}');
        $this->setComposerBinary($this->writeFakeComposer(0, 'ok'));

        $installer = new class($this->projectRoot, $this->packagePath) extends OptionalToolsInstaller {
            use SuppressesCliExit;

            protected function resolveComposerInvocation(): ?array
            {
                $env = getenv('COMPOSER_BINARY');

                return is_string($env) && $env !== '' ? [$env] : parent::resolveComposerInvocation();
            }

            protected function isUsableComposerInvocation(array $invocation): bool
            {
                return true;
            }

            protected function copyPhpstanConfig(): void
            {
                throw new \RuntimeException('forced config failure');
            }
        };

        $this->captureOutput(static fn () => $installer->installPhpstan());
        $outcomes = $installer->getOptionalToolsSessionOutcomes();
        $this->assertSame('partial', $outcomes['phpstan']['status']);
        $this->assertSame('configuration_failed', $outcomes['phpstan']['reason']);
    }

    public function testUnsetConfigOutcomeIsUnconfirmedNeverSuccess(): void
    {
        file_put_contents($this->projectRoot . '/composer.json', '{}');
        $this->setComposerBinary($this->writeFakeComposer(0, 'ok'));

        $installer = new class($this->projectRoot, $this->packagePath) extends OptionalToolsInstaller {
            use SuppressesCliExit;

            protected function resolveComposerInvocation(): ?array
            {
                $env = getenv('COMPOSER_BINARY');

                return is_string($env) && $env !== '' ? [$env] : parent::resolveComposerInvocation();
            }

            protected function isUsableComposerInvocation(array $invocation): bool
            {
                return true;
            }

            protected function copyPhpstanConfig(): void
            {
                // Empty override leaves lastConfigOutcome unset (F-78 / F-96).
            }
        };

        $output = $this->captureOutput(static fn () => $installer->installPhpstan());
        $this->assertStringContainsString('could not be confirmed', $output);
        $outcomes = $installer->getOptionalToolsSessionOutcomes();
        $this->assertSame('unconfirmed', $outcomes['phpstan']['status']);
        $this->assertSame('configuration_unconfirmed', $outcomes['phpstan']['reason']);
    }

    public function testPestPartialWhenInitSkippedForSafety(): void
    {
        file_put_contents($this->projectRoot . '/composer.json', '{}');
        file_put_contents($this->projectRoot . '/phpunit.xml', '<phpunit/>');
        $this->setComposerBinary($this->writeFakeComposer(0, 'ok'));

        $installer = $this->makeTrackedComposerInstaller();
        $this->captureOutput(static fn () => $installer->installPest());
        $outcomes = $installer->getOptionalToolsSessionOutcomes();
        $this->assertSame('partial', $outcomes['pest']['status']);
        $this->assertSame('initialization_skipped', $outcomes['pest']['reason']);
    }

    public function testPestUnconfirmedWhenSubclassLeavesInitUnset(): void
    {
        file_put_contents($this->projectRoot . '/composer.json', '{}');
        $this->setComposerBinary($this->writeFakeComposer(0, 'ok'));

        $installer = new class($this->projectRoot, $this->packagePath) extends OptionalToolsInstaller {
            use SuppressesCliExit;

            protected function resolveComposerInvocation(): ?array
            {
                $env = getenv('COMPOSER_BINARY');

                return is_string($env) && $env !== '' ? [$env] : parent::resolveComposerInvocation();
            }

            protected function isUsableComposerInvocation(array $invocation): bool
            {
                return true;
            }

            protected function initializePest(): void
            {
            }
        };

        $this->captureOutput(static fn () => $installer->installPest());
        $outcomes = $installer->getOptionalToolsSessionOutcomes();
        $this->assertSame('unconfirmed', $outcomes['pest']['status']);
        $this->assertSame('initialization_unconfirmed', $outcomes['pest']['reason']);
    }

    public function testRepeatedOfferResetsPriorSessionOutcomes(): void
    {
        file_put_contents($this->projectRoot . '/composer.json', '{}');
        $this->setComposerBinary($this->writeFakeComposer(0, 'ok'));

        $installer = $this->makeStdinInstaller(["y\n", "3\n", "n\n", "3\n"], bypassResolver: true);
        $this->captureOutput(static fn () => $installer->offerOptionalTools());
        $first = $installer->getOptionalToolsSessionOutcomes();
        $this->assertSame('completed', $first['phpstan']['status']);

        $this->captureOutput(static fn () => $installer->offerOptionalTools());
        $second = $installer->getOptionalToolsSessionOutcomes();
        $this->assertSame('skipped', $second['phpstan']['status']);
        $this->assertSame('user_decline', $second['phpstan']['reason']);
        $this->assertSame('skipped', $second['phpunit']['status']);
        $this->assertSame('skipped', $first['pest']['status'], 'first session skipped testing framework');
        $this->assertSame('skipped', $second['pest']['status']);
        $this->assertNotSame('completed', $second['phpstan']['status']);
    }

    public function testVoidSignaturesPreserved(): void
    {
        foreach (['offerOptionalTools', 'offerPhpstanInstallation', 'installPhpstan', 'installPhpunit', 'installPest', 'copyPhpstanConfig', 'createPhpunitConfig'] as $method) {
            $ref = new \ReflectionMethod(OptionalToolsInstaller::class, $method);
            $this->assertSame('void', (string) $ref->getReturnType(), $method);
        }
        $getter = new \ReflectionMethod(OptionalToolsInstaller::class, 'getOptionalToolsSessionOutcomes');
        $this->assertSame('array', (string) $getter->getReturnType());
        $this->assertTrue($getter->isPublic());
    }

    public function testOutcomesDoNotContainSecrets(): void
    {
        file_put_contents($this->projectRoot . '/composer.json', '{}');
        $bin = $this->writeExecutable(
            $this->projectRoot . '/noisy-composer',
            "#!/bin/sh\necho 'PASSWORD=super-secret-token' >&2\nexit 1\n"
        );
        $this->setComposerBinary($bin);

        $installer = $this->makeTrackedComposerInstaller();
        $output = $this->captureOutput(static fn () => $installer->installPhpunit());
        $outcomes = $installer->getOptionalToolsSessionOutcomes();
        $serialized = json_encode($outcomes);
        $this->assertIsString($serialized);
        $this->assertStringNotContainsString('super-secret-token', $serialized);
        $this->assertStringNotContainsString('PASSWORD=', $output);
        $this->assertSame('failed', $outcomes['phpunit']['status']);
    }

    /**
     * @param list<string|false> $lines
     */
    private function makeStdinInstaller(array $lines, bool $bypassResolver = false): OptionalToolsInstaller
    {
        return new class($this->projectRoot, $this->packagePath, $lines, $bypassResolver) extends OptionalToolsInstaller {
            use SuppressesCliExit;

            /** @var list<string|false> */
            private array $lines;
            private int $index = 0;
            private bool $bypassResolver;

            /**
             * @param list<string|false> $lines
             */
            public function __construct(
                string $basePath,
                string $packagePath,
                array $lines,
                bool $bypassResolver
            ) {
                parent::__construct($basePath, $packagePath, false);
                $this->lines = $lines;
                $this->bypassResolver = $bypassResolver;
            }

            protected function readStdinLine(): string|false
            {
                if (!array_key_exists($this->index, $this->lines)) {
                    return false;
                }
                $line = $this->lines[$this->index];
                $this->index++;
                if ($line === false) {
                    return false;
                }

                return trim($line);
            }

            protected function resolveComposerInvocation(): ?array
            {
                if (!$this->bypassResolver) {
                    return parent::resolveComposerInvocation();
                }
                $env = getenv('COMPOSER_BINARY');

                return is_string($env) && $env !== '' ? [$env] : parent::resolveComposerInvocation();
            }

            protected function isUsableComposerInvocation(array $invocation): bool
            {
                return $this->bypassResolver ? true : parent::isUsableComposerInvocation($invocation);
            }
        };
    }

    private function makeTrackedComposerInstaller(): OptionalToolsInstaller
    {
        return new class($this->projectRoot, $this->packagePath) extends OptionalToolsInstaller {
            use SuppressesCliExit;

            protected function resolveComposerInvocation(): ?array
            {
                $env = getenv('COMPOSER_BINARY');

                return is_string($env) && $env !== '' ? [$env] : parent::resolveComposerInvocation();
            }

            protected function isUsableComposerInvocation(array $invocation): bool
            {
                return true;
            }
        };
    }

    private function setComposerBinary(string $path): void
    {
        putenv('COMPOSER_BINARY=' . $path);
        $_ENV['COMPOSER_BINARY'] = $path;
    }

    private function writeFakeComposer(int $exitCode, string $label): string
    {
        $path = $this->projectRoot . '/fake-composer-' . $label;
        $this->writeExecutable($path, "#!/bin/sh\nexit {$exitCode}\n");

        return $path;
    }

    private function writeExecutable(string $path, string $contents): string
    {
        file_put_contents($path, $contents);
        chmod($path, 0755);

        return $path;
    }

    private function restoreEnv(string $key, mixed $previous): void
    {
        if ($previous === false || $previous === null) {
            putenv($key);
            unset($_ENV[$key]);
        } else {
            putenv($key . '=' . $previous);
            $_ENV[$key] = $previous;
        }
    }
}
