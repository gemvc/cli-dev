<?php

declare(strict_types=1);

/**
 * Test-only autoload prepend for Phase 5 cross-package checks.
 *
 * Loads modified gemvc/cli-dev Commands from the independent checkout before
 * Composer can resolve vendor/gemvc/cli-dev. Does not mutate composer.json,
 * lockfiles, or installed vendor trees.
 *
 * Expected environment:
 * - GEMVC_CLI_DEV_SRC: absolute path to cli-dev/src/Commands
 * - Optional GEMVC_LIBRARY_ROOT: absolute path to gemvc/library checkout
 */

$cliDevCommands = getenv('GEMVC_CLI_DEV_SRC');
if (!is_string($cliDevCommands) || $cliDevCommands === '' || !is_dir($cliDevCommands)) {
    fwrite(STDERR, "phase5_crosspkg_prepend: GEMVC_CLI_DEV_SRC missing or invalid\n");
    exit(2);
}

// Must be registered AFTER vendor/autoload.php so this prepend beats Composer's prepend.
spl_autoload_register(static function (string $class) use ($cliDevCommands): bool {
    $prefix = 'Gemvc\\CLI\\Commands\\';
    if (!str_starts_with($class, $prefix)) {
        return false;
    }
    $relative = str_replace('\\', '/', substr($class, strlen($prefix)));
    $file = $cliDevCommands . '/' . $relative . '.php';
    if (!is_file($file)) {
        return false;
    }
    require_once $file;

    return true;
}, true, true);
