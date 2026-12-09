<?php

declare(strict_types=1);

/**
 * Test-only bootstrap for running full gemvc/library PHPUnit with sibling
 * cli-dev Commands preferred over vendor/gemvc/cli-dev.
 *
 * Preserves library tests/bootstrap.php, then re-prepends cli-dev Commands.
 */

$libraryRoot = getenv('GEMVC_LIBRARY_ROOT');
$cliDevSrc = getenv('GEMVC_CLI_DEV_SRC');
$cliDevRoot = getenv('GEMVC_CLI_DEV_PATH');

if (!is_string($libraryRoot) || $libraryRoot === '' || !is_dir($libraryRoot)) {
    fwrite(STDERR, "phase5_library_phpunit_bootstrap: GEMVC_LIBRARY_ROOT invalid\n");
    exit(2);
}
if (!is_string($cliDevSrc) || $cliDevSrc === '' || !is_dir($cliDevSrc)) {
    fwrite(STDERR, "phase5_library_phpunit_bootstrap: GEMVC_CLI_DEV_SRC invalid\n");
    exit(2);
}

$libraryBootstrap = $libraryRoot . '/tests/bootstrap.php';
if (!is_file($libraryBootstrap)) {
    fwrite(STDERR, "phase5_library_phpunit_bootstrap: library tests/bootstrap.php missing\n");
    exit(2);
}

require $libraryBootstrap;

$prepend = (is_string($cliDevRoot) && $cliDevRoot !== '' ? $cliDevRoot : dirname($cliDevSrc, 2))
    . '/tests/Fixtures/phase5_crosspkg_prepend.php';
if (!is_file($prepend)) {
    fwrite(STDERR, "phase5_library_phpunit_bootstrap: prepend fixture missing\n");
    exit(2);
}

putenv('GEMVC_CLI_DEV_SRC=' . $cliDevSrc);
$_ENV['GEMVC_CLI_DEV_SRC'] = $cliDevSrc;
require $prepend;
