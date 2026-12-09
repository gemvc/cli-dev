<?php

declare(strict_types=1);

namespace Gemvc\CliDev\Tests\Unit\Commands;

use Gemvc\CLI\Commands\DbConnect;
use Gemvc\CLI\Commands\DbInit;
use Gemvc\CliDev\Tests\Support\CommandTestCase;
use Gemvc\CliDev\Tests\Support\PdoMock;

/**
 * Phase 1b F-20: real DbInit::success(..., false) — no SuppressesCliExit.
 * If terminating success() returned, PHPUnit would be killed mid-test.
 */
final class DbInitPhase1bTest extends CommandTestCase
{
    public function testN01StandaloneDbInitSuccessReturnsTrueWithoutExiting(): void
    {
        $pdo = PdoMock::create($this);
        DbConnect::configure(null, $pdo);

        ob_start();
        $ok = (new DbInit())->execute();
        $out = (string) ob_get_clean();

        $this->assertTrue($ok);
        $this->assertStringContainsString('initialized successfully', $out);
    }

    public function testN02StandaloneDbInitFailureWhenRootMissing(): void
    {
        DbConnect::configure(null, null);

        ob_start();
        $ok = (new DbInit())->execute();
        ob_end_clean();

        // Stub DbConnect returns null without exit; DbInit must return false and not terminate.
        $this->assertFalse($ok);
    }
}
