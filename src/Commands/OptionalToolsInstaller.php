<?php

declare(strict_types=1);

namespace Gemvc\CLI\Commands;

use Gemvc\CLI\CliColor;
use Gemvc\CLI\Command;

/**
 * Optional Tools Installer
 *
 * Handles installation of optional development tools like PHPStan, PHPUnit, and Pest.
 * Follows Single Responsibility Principle - only handles tool installation.
 *
 * Phase 7c (F-38 / F-39 / F-40 / F-72–F-75):
 * - Composer / Pest via argv {@see proc_open} (no shell strings, no parent chdir).
 * - Config writes preserve existing files/symlinks; exclusive create for new files.
 * - Optional failures warn and return; never {@see Command::error()} / process exit.
 * - Accurate partial-success messaging; Pest init refuses non-empty / unsafe tests dirs.
 *
 * Phase 7d (F-96): additive per-tool session outcomes via {@see getOptionalToolsSessionOutcomes()}.
 * Existing void public/protected signatures are preserved; unset outcomes are never success.
 */
class OptionalToolsInstaller extends Command
{
    private const TOOL_PHPSTAN = 'phpstan';
    private const TOOL_PHPUNIT = 'phpunit';
    private const TOOL_PEST = 'pest';

    /** @var list<string> */
    private const SESSION_TOOLS = [self::TOOL_PHPSTAN, self::TOOL_PHPUNIT, self::TOOL_PEST];

    private string $basePath;
    private string $packagePath;
    private bool $nonInteractive = false;

    /** @var list<string>|null Cached Composer argv prefix for this installer instance */
    private ?array $composerInvocation = null;

    /** Sanitized exit code for {@see handleComposerFailure()} (F-73). */
    private int $lastComposerExitCode = 1;

    /**
     * Recorded by {@see initializePest()} (or subclass overrides). Unset never counts as success (F-78).
     *
     * @var 'initialized'|'skipped'|null
     */
    protected ?string $lastPestInitOutcome = null;

    /**
     * Recorded by {@see copyPhpstanConfig()} / {@see createPhpunitConfig()} (or subclass overrides).
     * Unset never counts as success (F-78).
     *
     * @var 'created'|'preserved'|'failed'|'skipped_missing_template'|null
     */
    protected ?string $lastConfigOutcome = null;

    /**
     * F-96 session outcomes keyed by tool name (phpstan|phpunit|pest).
     *
     * @var array<string, array{status: string, reason: string|null}>
     */
    private array $sessionOutcomes = [];

    public function __construct(string $basePath, string $packagePath, bool $nonInteractive = false)
    {
        $this->basePath = $basePath;
        $this->packagePath = $packagePath;
        $this->nonInteractive = $nonInteractive;
        $this->resetOptionalToolsSessionOutcomes();
    }

    /**
     * Required by Command abstract class — not a dispatcher entry point.
     */
    public function execute(): bool
    {
        $this->warning(
            'OptionalToolsInstaller should not be executed directly. Use offerOptionalTools() instead.'
        );

        return false;
    }

    /**
     * Offer optional tools installation.
     */
    public function offerOptionalTools(): void
    {
        $this->resetOptionalToolsSessionOutcomes();

        if ($this->nonInteractive) {
            $this->info('Skipped optional tools installation (non-interactive mode)');
            $this->recordToolOutcome(self::TOOL_PHPSTAN, 'skipped', 'non_interactive');
            $this->recordToolOutcome(self::TOOL_PHPUNIT, 'skipped', 'non_interactive');
            $this->recordToolOutcome(self::TOOL_PEST, 'skipped', 'non_interactive');

            return;
        }

        $this->offerPhpstanInstallation();
        $this->offerTestingFrameworkInstallation();
    }

    /**
     * F-96: per-tool session outcomes for the latest {@see offerOptionalTools()} session
     * (or subsequent direct install* updates). Unset/not_attempted is never success.
     *
     * @return array{
     *   phpstan: array{status: string, reason: string|null},
     *   phpunit: array{status: string, reason: string|null},
     *   pest: array{status: string, reason: string|null}
     * }
     */
    public function getOptionalToolsSessionOutcomes(): array
    {
        $out = [];
        foreach (self::SESSION_TOOLS as $tool) {
            $entry = $this->sessionOutcomes[$tool] ?? ['status' => 'not_attempted', 'reason' => null];
            $status = $entry['status'];
            $reason = $entry['reason'];
            $out[$tool] = [
                'status' => $status !== '' ? $status : 'not_attempted',
                'reason' => is_string($reason) && $reason !== '' ? $reason : null,
            ];
        }

        /** @var array{phpstan: array{status: string, reason: string|null}, phpunit: array{status: string, reason: string|null}, pest: array{status: string, reason: string|null}} $out */
        return $out;
    }

    /**
     * Offer PHPStan installation.
     */
    public function offerPhpstanInstallation(): void
    {
        $this->displayToolInstallationPrompt(
            'PHPStan Installation',
            'Would you like to install PHPStan for static analysis?',
            'PHPStan will help catch bugs and improve code quality',
            'This will install phpstan/phpstan as a dev dependency'
        );

        $this->write("\nInstall PHPStan? (y/N): ", CliColor::Blue);
        $choice = $this->readStdinLine();
        if ($choice === false) {
            $this->info('PHPStan installation skipped (no input)');
            $this->recordToolOutcome(self::TOOL_PHPSTAN, 'skipped', 'eof');

            return;
        }

        if (strtolower($choice) === 'y') {
            $this->installPhpstan();
        } else {
            $this->info('PHPStan installation skipped');
            $this->recordToolOutcome(self::TOOL_PHPSTAN, 'skipped', 'user_decline');
        }
    }

    /**
     * Offer testing framework installation.
     */
    public function offerTestingFrameworkInstallation(): void
    {
        $this->displayToolInstallationPrompt(
            'Testing Framework Installation',
            'Would you like to install a testing framework?',
            'Choose between PHPUnit (traditional) or Pest (modern & expressive)'
        );

        $this->write("\nChoose testing framework:\n", CliColor::Blue);
        $this->write("  [1] PHPUnit - Traditional PHP testing framework\n", CliColor::White);
        $this->write("  [2] Pest - Modern, expressive testing framework\n", CliColor::White);
        $this->write("  [3] Skip - No testing framework\n", CliColor::White);
        $this->write("\nEnter choice (1-3): ", CliColor::Blue);
        $choice = $this->readStdinLine();
        if ($choice === false) {
            $this->info('Testing framework installation skipped (no input)');
            $this->recordToolOutcome(self::TOOL_PHPUNIT, 'skipped', 'eof');
            $this->recordToolOutcome(self::TOOL_PEST, 'skipped', 'eof');

            return;
        }

        switch ($choice) {
            case '1':
                $this->installPhpunit();
                break;
            case '2':
                $this->installPest();
                break;
            case '3':
                $this->info('Testing framework installation skipped');
                $this->recordToolOutcome(self::TOOL_PHPUNIT, 'skipped', 'user_decline');
                $this->recordToolOutcome(self::TOOL_PEST, 'skipped', 'user_decline');
                break;
            default:
                $this->warning('Invalid choice. Testing framework installation skipped.');
                $this->recordToolOutcome(self::TOOL_PHPUNIT, 'skipped', 'invalid_choice');
                $this->recordToolOutcome(self::TOOL_PEST, 'skipped', 'invalid_choice');
                break;
        }
    }

    /**
     * Read one stdin line. Returns false on open failure or EOF (F-40 — never terminates).
     */
    protected function readStdinLine(): string|false
    {
        $handle = fopen('php://stdin', 'r');
        if ($handle === false) {
            $this->warning('Failed to open stdin; skipping optional prompt');

            return false;
        }
        $line = fgets($handle);
        fclose($handle);

        if ($line === false) {
            return false;
        }

        return trim($line);
    }

    /**
     * Display tool installation prompt.
     */
    protected function displayToolInstallationPrompt(
        string $title,
        string $question,
        string $description,
        string $additionalInfo = ''
    ): void {
        $boxShow = new CliBoxShow();
        $boxShow->displayToolInstallationPrompt($title, $question, $description, $additionalInfo);
    }

    /**
     * Install PHPStan (F-74 — accurate package vs configuration status).
     */
    public function installPhpstan(): void
    {
        try {
            $this->info('Installing PHPStan...');
            $this->runComposerCommand('require --dev phpstan/phpstan');
        } catch (\Throwable $e) {
            $this->warning('PHPStan package installation failed: ' . $e->getMessage());
            $this->recordToolOutcome(self::TOOL_PHPSTAN, 'failed', 'package_install_failed');

            return;
        }

        try {
            $this->lastConfigOutcome = null;
            $this->copyPhpstanConfig();
        } catch (\Throwable $e) {
            $this->warning('PHPStan package installed, but configuration failed: ' . $e->getMessage());
            $this->recordToolOutcome(self::TOOL_PHPSTAN, 'partial', 'configuration_failed');

            return;
        }

        match ($this->lastConfigOutcome) {
            'created' => $this->info('PHPStan installed successfully (configuration created).'),
            'preserved' => $this->info('PHPStan installed successfully (existing configuration preserved).'),
            'skipped_missing_template' => $this->warning(
                'PHPStan package installed, but configuration was not created (template missing). Add phpstan.neon manually.'
            ),
            'failed' => $this->warning('PHPStan package installed, but configuration failed.'),
            default => $this->warning(
                'PHPStan package installed, but configuration status could not be confirmed.'
            ),
        };

        $this->recordSessionFromConfigOutcome(self::TOOL_PHPSTAN, $this->lastConfigOutcome);
    }

    /**
     * Install PHPUnit (F-74 — accurate package vs configuration status).
     */
    public function installPhpunit(): void
    {
        try {
            $this->info('Installing PHPUnit...');
            $this->runComposerCommand('require --dev phpunit/phpunit');
        } catch (\Throwable $e) {
            $this->warning('PHPUnit package installation failed: ' . $e->getMessage());
            $this->recordToolOutcome(self::TOOL_PHPUNIT, 'failed', 'package_install_failed');

            return;
        }

        try {
            $this->lastConfigOutcome = null;
            $this->createPhpunitConfig();
        } catch (\Throwable $e) {
            $this->warning('PHPUnit package installed, but configuration failed: ' . $e->getMessage());
            $this->recordToolOutcome(self::TOOL_PHPUNIT, 'partial', 'configuration_failed');

            return;
        }

        match ($this->lastConfigOutcome) {
            'created' => $this->info('PHPUnit installed successfully (configuration created).'),
            'preserved' => $this->info('PHPUnit installed successfully (existing configuration preserved).'),
            'failed' => $this->warning('PHPUnit package installed, but configuration failed.'),
            default => $this->warning(
                'PHPUnit package installed, but configuration status could not be confirmed.'
            ),
        };

        $this->recordSessionFromConfigOutcome(self::TOOL_PHPUNIT, $this->lastConfigOutcome);
    }

    /**
     * Install Pest (F-72 / F-74 — package may succeed while init is safely skipped).
     */
    public function installPest(): void
    {
        try {
            $this->info('Installing Pest...');
            $this->runComposerCommand('require --dev pestphp/pest');
        } catch (\Throwable $e) {
            $this->warning('Pest package installation failed: ' . $e->getMessage());
            $this->recordToolOutcome(self::TOOL_PEST, 'failed', 'package_install_failed');

            return;
        }

        try {
            $this->lastPestInitOutcome = null;
            $this->initializePest();
        } catch (\Throwable $e) {
            $this->warning('Pest package installed, but initialization failed: ' . $e->getMessage());
            $this->recordToolOutcome(self::TOOL_PEST, 'partial', 'initialization_failed');

            return;
        }

        if ($this->lastPestInitOutcome === 'initialized') {
            $this->info('Pest installed successfully (initialized).');
            $this->recordToolOutcome(self::TOOL_PEST, 'completed', 'initialized');

            return;
        }

        if ($this->lastPestInitOutcome === 'skipped') {
            $this->info('Pest package installed; automatic initialization was skipped for safety.');
            $this->emitPestManualGuidance();
            $this->recordToolOutcome(self::TOOL_PEST, 'partial', 'initialization_skipped');

            return;
        }

        // Unset outcome (e.g. empty subclass override) is never treated as success (F-78).
        $this->warning('Pest package installed, but initialization status could not be confirmed.');
        $this->emitPestManualGuidance();
        $this->recordToolOutcome(self::TOOL_PEST, 'unconfirmed', 'initialization_unconfirmed');
    }

    /**
     * Reset F-96 session outcomes to not_attempted (called at each offerOptionalTools session).
     */
    private function resetOptionalToolsSessionOutcomes(): void
    {
        $this->sessionOutcomes = [];
        foreach (self::SESSION_TOOLS as $tool) {
            $this->sessionOutcomes[$tool] = ['status' => 'not_attempted', 'reason' => null];
        }
    }

    /**
     * @param 'not_attempted'|'skipped'|'completed'|'partial'|'failed'|'unconfirmed' $status
     */
    private function recordToolOutcome(string $tool, string $status, ?string $reason = null): void
    {
        if (!in_array($tool, self::SESSION_TOOLS, true)) {
            return;
        }

        $this->sessionOutcomes[$tool] = [
            'status' => $status,
            'reason' => $reason !== null && $reason !== '' ? $reason : null,
        ];
    }

    /**
     * Map internal config outcome to F-96 session status + sanitized reason.
     */
    private function recordSessionFromConfigOutcome(string $tool, ?string $configOutcome): void
    {
        match ($configOutcome) {
            'created' => $this->recordToolOutcome($tool, 'completed', 'configuration_created'),
            'preserved' => $this->recordToolOutcome($tool, 'completed', 'configuration_preserved'),
            'skipped_missing_template' => $this->recordToolOutcome($tool, 'partial', 'configuration_template_missing'),
            'failed' => $this->recordToolOutcome($tool, 'partial', 'configuration_failed'),
            default => $this->recordToolOutcome($tool, 'unconfirmed', 'configuration_unconfirmed'),
        };
    }

    /**
     * Run a Composer subcommand (space-separated arguments after `composer`).
     *
     * Extension contract preserved: subclasses may override this method.
     * Implementation uses argv {@see proc_open} (F-38) — no shell string, no parent chdir.
     */
    protected function runComposerCommand(string $command): void
    {
        $composerJsonPath = $this->basePath . '/composer.json';
        if (!is_file($composerJsonPath) || is_link($composerJsonPath)) {
            throw new \RuntimeException("composer.json not found. Please run 'composer init' first.");
        }

        $args = $this->tokenizeComposerArguments($command);
        $args = array_merge($args, ['--no-interaction', '--no-scripts', '--prefer-stable']);

        $invocation = $this->resolveComposerInvocation();
        if ($invocation === null) {
            throw new \RuntimeException(
                'Composer is not available. Install Composer or set COMPOSER_BINARY to an executable path.'
            );
        }

        $this->info('Running: composer ' . implode(' ', $args));
        $code = $this->runArgvProcess(array_merge($invocation, $args), $this->basePath);
        if ($code !== 0) {
            $this->reportComposerFailure($command, $code);
        }
    }

    /**
     * @param list<string> $command argv including executable
     */
    protected function runArgvProcess(array $command, string $cwd): int
    {
        if ($command === []) {
            return 127;
        }
        if ($cwd === '' || !is_dir($cwd)) {
            throw new \RuntimeException('Project directory is not available for subprocess execution');
        }

        $nullDevice = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['file', $nullDevice, 'w'],
            2 => ['file', $nullDevice, 'w'],
        ];

        $parentCwd = getcwd();
        $proc = @proc_open(
            $command,
            $descriptors,
            $pipes,
            $cwd,
            null,
            ['bypass_shell' => true]
        );
        if (!is_resource($proc)) {
            throw new \RuntimeException('Failed to start subprocess');
        }
        if (isset($pipes[0]) && is_resource($pipes[0])) {
            fclose($pipes[0]);
        }
        $code = proc_close($proc);

        // Parent CWD must remain unchanged (defense in depth; proc_open should not alter it).
        if ($parentCwd !== false) {
            $after = getcwd();
            if ($after !== false && $after !== $parentCwd) {
                @chdir($parentCwd);
                throw new \RuntimeException('Parent working directory changed unexpectedly during subprocess');
            }
        }

        return $code;
    }

    /**
     * Resolve Composer as an argv prefix. COMPOSER_BINARY is a path only (never a shell command).
     * An explicitly invalid COMPOSER_BINARY does not fall back to PATH discovery.
     *
     * @return list<string>|null
     */
    protected function resolveComposerInvocation(): ?array
    {
        if ($this->composerInvocation !== null) {
            return $this->composerInvocation;
        }

        $envBinary = getenv('COMPOSER_BINARY');
        if (is_string($envBinary) && $envBinary !== '') {
            $fromEnv = $this->normalizeComposerPath($envBinary);
            if ($fromEnv === null || !$this->isUsableComposerInvocation($fromEnv)) {
                return null;
            }
            $this->composerInvocation = $fromEnv;

            return $this->composerInvocation;
        }

        $candidates = PHP_OS_FAMILY === 'Windows'
            ? ['composer.bat', 'composer.cmd', 'composer', 'composer.phar']
            : ['composer', 'composer.phar'];

        foreach ($candidates as $candidate) {
            $invocation = $this->normalizeComposerPath($candidate);
            if ($invocation !== null && $this->isUsableComposerInvocation($invocation)) {
                $this->composerInvocation = $invocation;

                return $this->composerInvocation;
            }
        }

        $projectPhar = $this->basePath . DIRECTORY_SEPARATOR . 'composer.phar';
        $invocation = $this->normalizeComposerPath($projectPhar);
        if ($invocation !== null && $this->isUsableComposerInvocation($invocation)) {
            $this->composerInvocation = $invocation;

            return $this->composerInvocation;
        }

        return null;
    }

    /**
     * @return list<string>|null
     */
    protected function normalizeComposerPath(string $candidate): ?array
    {
        $trimmed = trim($candidate);
        if ($trimmed === '') {
            return null;
        }
        if (preg_match('/[;|&<>`$()\n\r]/', $trimmed) === 1) {
            return null;
        }
        if (preg_match('/(^|\s)--/', $trimmed) === 1) {
            return null;
        }

        $path = $trimmed;
        $knownLaunchers = ['composer', 'composer.bat', 'composer.cmd'];
        if (!$this->isAbsolutePath($path)) {
            if (in_array(strtolower($path), $knownLaunchers, true)) {
                return [$path];
            }
            $path = $this->basePath . DIRECTORY_SEPARATOR . $path;
        }

        if (str_ends_with(strtolower($path), '.phar')) {
            if (!is_file($path) || !is_readable($path)) {
                return null;
            }

            return [PHP_BINARY, $path];
        }

        if ((!is_file($path) && !is_link($path)) || !is_readable($path)) {
            if (in_array(strtolower(basename($path)), $knownLaunchers, true)
                && !str_contains($trimmed, '/')
                && !str_contains($trimmed, '\\')) {
                return [$trimmed];
            }

            return null;
        }

        return [$path];
    }

    /**
     * @param list<string> $invocation
     */
    protected function isUsableComposerInvocation(array $invocation): bool
    {
        try {
            return $this->runArgvProcess(
                array_merge($invocation, ['--no-interaction', '--version']),
                $this->basePath !== '' && is_dir($this->basePath) ? $this->basePath : (getcwd() ?: sys_get_temp_dir())
            ) === 0;
        } catch (\Throwable) {
            return false;
        }
    }

    private function isAbsolutePath(string $path): bool
    {
        if (str_starts_with($path, '/') || str_starts_with($path, '\\')) {
            return true;
        }

        return (bool) preg_match('#^[A-Za-z]:[\\\\/]#', $path);
    }

    /**
     * @return list<string>
     */
    protected function tokenizeComposerArguments(string $command): array
    {
        $trimmed = trim($command);
        if ($trimmed === '') {
            throw new \RuntimeException('Empty Composer command');
        }
        if (preg_match('/[;|&<>`$()\n\r]/', $trimmed) === 1) {
            throw new \RuntimeException('Unsupported characters in Composer arguments');
        }
        $parts = preg_split('/\s+/', $trimmed) ?: [];
        $args = [];
        foreach ($parts as $part) {
            if ($part === '') {
                continue;
            }
            $args[] = $part;
        }
        if ($args === []) {
            throw new \RuntimeException('Empty Composer command');
        }

        return $args;
    }

    /**
     * Bridge exit status into the historical protected failure hook without leaking diagnostics.
     */
    private function reportComposerFailure(string $command, int $exitCode): void
    {
        $this->lastComposerExitCode = $exitCode;
        $this->handleComposerFailure(
            ['Composer exited with status ' . $exitCode . ' (diagnostics suppressed)'],
            $command
        );
    }

    /**
     * Report Composer failure without echoing raw Composer diagnostics (F-38 / F-73).
     *
     * Protected signature preserved: subclasses may override `(array $output, string $command)`.
     * `$output` intentionally carries only sanitized placeholder lines — never raw Composer stderr.
     *
     * @param array<int, string> $output
     */
    protected function handleComposerFailure(array $output, string $command): void
    {
        $exitCode = $this->lastComposerExitCode;
        $this->warning('Failed to run Composer command (exit ' . $exitCode . ').');

        $packageName = '';
        if (preg_match('/require\s+--dev\s+([^\s]+)/', $command, $matches) === 1) {
            $packageName = $matches[1];
        }

        $this->info('Composer diagnostics were not echoed to avoid leaking sensitive configuration.');
        $this->info('Suggestions:');
        $this->info('   1. Verify Composer works in the project root');
        $this->info('   2. Resolve dependency conflicts, then retry');
        if ($packageName !== '') {
            $this->info('   3. Or install manually: composer require --dev ' . $packageName);
        }

        // Preserve parameter for override compatibility; do not print raw diagnostic payloads.
        unset($output);

        throw new \RuntimeException('Composer command failed');
    }

    /**
     * Copy PHPStan configuration (preserve existing / refuse symlink / exclusive create).
     * Records {@see $lastConfigOutcome}; protected signature remains void (F-78).
     */
    protected function copyPhpstanConfig(): void
    {
        $sourceConfig = $this->packagePath . '/src/startup/common/phpstan.neon';
        $targetConfig = $this->basePath . '/phpstan.neon';

        if (!is_file($sourceConfig) || is_link($sourceConfig)) {
            $this->warning('PHPStan configuration template not found: ' . $sourceConfig);
            $this->lastConfigOutcome = 'skipped_missing_template';

            return;
        }

        $sourceContent = file_get_contents($sourceConfig);
        if ($sourceContent === false) {
            throw new \RuntimeException('Failed to read PHPStan configuration template');
        }

        $outcome = $this->writeNewConfigFile(
            $targetConfig,
            $sourceContent,
            'PHPStan configuration'
        );
        if ($outcome === 'created') {
            $this->info('PHPStan configuration copied: ' . $targetConfig);
        }
        $this->lastConfigOutcome = $outcome;
    }

    protected function getPhpunitConfigTemplate(): string
    {
        return '<?xml version="1.0" encoding="UTF-8"?>
<phpunit xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
         xsi:noNamespaceSchemaLocation="vendor/phpunit/phpunit/phpunit.xsd"
         bootstrap="vendor/autoload.php"
         colors="true"
         processIsolation="false"
         stopOnFailure="false">
    <testsuites>
        <testsuite name="GEMVC Test Suite">
            <directory>tests</directory>
        </testsuite>
    </testsuites>
    <coverage>
        <include>
            <directory suffix=".php">app</directory>
        </include>
    </coverage>
</phpunit>';
    }

    /**
     * Create PHPUnit configuration (preserve existing / refuse symlink / exclusive create).
     * Records {@see $lastConfigOutcome}; protected signature remains void (F-78).
     */
    protected function createPhpunitConfig(): void
    {
        $targetConfig = $this->basePath . '/phpunit.xml';
        $outcome = $this->writeNewConfigFile(
            $targetConfig,
            $this->getPhpunitConfigTemplate(),
            'PHPUnit configuration'
        );
        if ($outcome === 'created') {
            $this->info('PHPUnit configuration created: ' . $targetConfig);
        }

        if ($outcome !== 'failed') {
            $testsDir = $this->basePath . '/tests';
            $this->createDirectoryIfNotExists($testsDir);
        }
        $this->lastConfigOutcome = $outcome;
    }

    /**
     * @return 'created'|'preserved'|'failed'
     */
    protected function writeNewConfigFile(string $path, string $content, string $label): string
    {
        if (is_link($path)) {
            $this->warning("Preserved existing {$label} symlink (not modified): {$path}");

            return 'preserved';
        }
        if (file_exists($path)) {
            if (!is_file($path)) {
                $this->warning("Refusing {$label}: destination exists and is not a regular file: {$path}");

                return 'failed';
            }
            $this->info("{$label} already exists: {$path}");

            return 'preserved';
        }

        if (!$this->writeExclusiveFile($path, $content)) {
            throw new \RuntimeException("Failed to create {$label} file");
        }

        return 'created';
    }

    /**
     * Exclusive create + verify (F-39 / F-75 / F-79 / F-132). Never truncates an existing path.
     *
     * Ownership-sensitive cleanup keeps the exclusive-create handle open until the unlink
     * decision completes. Path unlink is allowed only when the path still refers to the same
     * inode as the open handle (and the create-time identity). Same-size inode reuse after an
     * external unlink+recreate therefore preserves the replacement. When the handle is already
     * closed and ownership cannot be re-established, the path is left untouched (fail closed).
     */
    protected function writeExclusiveFile(string $path, string $content): bool
    {
        if (is_link($path) || file_exists($path)) {
            return false;
        }

        $handle = @fopen($path, 'x');
        if ($handle === false) {
            return false;
        }

        $identity = $this->handleIdentity($handle);
        $this->afterExclusiveOpen($path, $handle);

        $written = $this->exclusiveWriteChunk($handle, $content);
        if ($written === false || $written !== strlen($content)) {
            $this->beforeExclusiveCleanup($path);
            $this->unlinkOwnedExclusiveCreate($path, $identity, $handle);
            if (is_resource($handle)) {
                fclose($handle);
            }

            return false;
        }

        $closed = fclose($handle);
        if (!$closed) {
            $this->beforeExclusiveCleanup($path);
            // Handle no longer usable — refuse path cleanup without open-handle proof.
            $this->unlinkOwnedExclusiveCreate($path, $identity, null);

            return false;
        }

        $verify = @file_get_contents($path);
        if ($verify === false || $verify !== $content) {
            $this->beforeExclusiveCleanup($path);
            // Post-close verify failure: without an open handle, do not delete by path alone.
            $this->unlinkOwnedExclusiveCreate($path, $identity, null);

            return false;
        }

        return true;
    }

    /**
     * @param resource $handle
     *
     * @internal Minimal fault-injection seam for incomplete-write regressions (F-75).
     */
    protected function exclusiveWriteChunk($handle, string $content): int|false
    {
        return fwrite($handle, $content);
    }

    /**
     * @param resource $handle
     *
     * @internal Optional post-open hook for tests; production no-op.
     */
    protected function afterExclusiveOpen(string $path, $handle): void
    {
    }

    /**
     * @internal Called after a failed exclusive write/close/verify, before owned cleanup (F-75).
     */
    protected function beforeExclusiveCleanup(string $path): void
    {
    }

    /**
     * Identity of the file referenced by an open exclusive-create handle (F-79).
     *
     * @param resource $handle
     *
     * @return array{dev: int|string, ino: int|string}|null
     */
    private function handleIdentity($handle): ?array
    {
        $stat = @fstat($handle);
        if ($stat === false) {
            return null;
        }

        return ['dev' => $stat['dev'], 'ino' => $stat['ino']];
    }

    /**
     * Delete the exclusive-create path only when open-handle ownership still matches the path.
     *
     * Prefer an open {@see $handle}: fstat(handle) must match create-time identity, and path
     * stat must match that same inode. After an external unlink+recreate (including same-size
     * replacements that reuse the inode number), the path inode differs from the still-open
     * handle's orphaned inode — the replacement is preserved (F-132).
     *
     * Without a usable open handle, ownership cannot be proven safely → leave the path.
     * Remaining TOCTOU: a replacement that occurs after this check and before unlink is not
     * eliminated; this method does not claim to defeat arbitrary concurrent filesystem races.
     *
     * @param array{dev: int|string, ino: int|string}|null $identityAtCreate from {@see handleIdentity()}
     * @param resource|null $handle open exclusive-create handle, or null when unavailable
     */
    private function unlinkOwnedExclusiveCreate(string $path, ?array $identityAtCreate, $handle = null): void
    {
        if ($identityAtCreate === null) {
            // Ownership cannot be established — leave the path and report failure to the caller.
            return;
        }
        if (!is_resource($handle)) {
            // Fail closed: size/mtime/content alone are not ownership proof after close.
            return;
        }
        if (is_link($path)) {
            return;
        }

        $handleStat = @fstat($handle);
        if ($handleStat === false) {
            return;
        }
        if ($handleStat['dev'] !== $identityAtCreate['dev'] || $handleStat['ino'] !== $identityAtCreate['ino']) {
            return;
        }

        clearstatcache(true, $path);
        $now = @stat($path);
        if ($now === false) {
            // Path already gone (e.g. unlinked under us); nothing to remove at path.
            return;
        }
        if ($now['dev'] !== $identityAtCreate['dev'] || $now['ino'] !== $identityAtCreate['ino']) {
            // Path points at a replacement (inode reuse possible) — preserve it.
            return;
        }

        @unlink($path);
    }

    /**
     * Initialize Pest via project vendor binary (argv proc_open; no parent chdir).
     * F-72: refuse when tests/ is non-empty, a symlink, or otherwise unsafe.
     * Outcome recorded in {@see $lastPestInitOutcome} for accurate install messaging (F-74).
     */
    protected function initializePest(): void
    {
        $this->info('Initializing Pest...');

        $markers = [
            $this->basePath . '/Pest.php',
            $this->basePath . '/tests/Pest.php',
        ];
        foreach ($markers as $marker) {
            if (file_exists($marker) || is_link($marker)) {
                $this->info("Pest appears already initialized ({$marker}); skipping pest --init");
                $this->emitPestManualGuidance();
                $this->lastPestInitOutcome = 'skipped';

                return;
            }
        }

        foreach (['/phpunit.xml', '/phpunit.xml.dist'] as $rel) {
            $cfg = $this->basePath . $rel;
            if (file_exists($cfg) || is_link($cfg)) {
                $this->warning(
                    "Skipping pest --init because {$cfg} already exists (refusing to modify existing test configuration)"
                );
                $this->emitPestManualGuidance();
                $this->lastPestInitOutcome = 'skipped';

                return;
            }
        }

        $testsDir = $this->basePath . '/tests';
        if (!$this->isTestsDirectorySafeForPestInit($testsDir)) {
            $this->emitPestManualGuidance();
            $this->lastPestInitOutcome = 'skipped';

            return;
        }

        $pestBin = $this->basePath . '/vendor/bin/pest';
        if (PHP_OS_FAMILY === 'Windows') {
            $bat = $this->basePath . '/vendor/bin/pest.bat';
            if (is_file($bat)) {
                $pestBin = $bat;
            }
        }
        if (!is_file($pestBin) && !is_link($pestBin)) {
            throw new \RuntimeException('Pest binary not found at vendor/bin/pest');
        }

        $cmd = [PHP_BINARY, $pestBin, '--init'];
        if (str_ends_with(strtolower($pestBin), '.bat') || str_ends_with(strtolower($pestBin), '.cmd')) {
            $cmd = [$pestBin, '--init'];
        }

        $code = $this->runArgvProcess($cmd, $this->basePath);
        if ($code !== 0) {
            $this->warning('Failed to initialize Pest (exit ' . $code . ').');
            throw new \RuntimeException('Pest initialization failed');
        }

        $this->info('Pest initialized successfully!');
        $this->lastPestInitOutcome = 'initialized';
    }

    /**
     * Absent or empty regular directory only — never claim Pest.php/phpunit.xml alone protect tests.
     */
    private function isTestsDirectorySafeForPestInit(string $testsDir): bool
    {
        if (is_link($testsDir)) {
            $this->warning(
                "Skipping pest --init because tests path is a symlink (not modified): {$testsDir}"
            );

            return false;
        }
        if (file_exists($testsDir) && !is_dir($testsDir)) {
            $this->warning(
                "Skipping pest --init because tests path exists and is not a directory: {$testsDir}"
            );

            return false;
        }
        if (!is_dir($testsDir)) {
            return true;
        }

        $listing = @scandir($testsDir);
        if ($listing === false) {
            $this->warning("Skipping pest --init because tests directory could not be read: {$testsDir}");

            return false;
        }
        $entries = array_values(array_diff($listing, ['.', '..']));
        if ($entries !== []) {
            $this->warning(
                "Skipping pest --init because tests directory is not empty (preserving existing test files): {$testsDir}"
            );

            return false;
        }

        return true;
    }

    private function emitPestManualGuidance(): void
    {
        $this->info(
            'Configure Pest manually after reviewing existing tests: ./vendor/bin/pest --init'
            . ' (see https://pestphp.com/docs/installation)'
        );
    }

    /**
     * Create a single directory with proper error handling.
     */
    protected function createDirectoryIfNotExists(string $path): void
    {
        if (is_link($path)) {
            throw new \RuntimeException("Refusing to treat symlink as directory: {$path}");
        }
        if (is_dir($path)) {
            $this->info("Directory already exists: {$path}");

            return;
        }
        if (file_exists($path)) {
            throw new \RuntimeException("Failed to create directory; path exists and is not a directory: {$path}");
        }

        if (!@mkdir($path, 0755, true) && !is_dir($path)) {
            throw new \RuntimeException("Failed to create directory: {$path}");
        }

        $this->info("Created directory: {$path}");
    }
}
