<?php

declare(strict_types=1);

namespace Gemvc\CliDev\Tests\Unit;

use Gemvc\CLI\DevCommandCategories;
use PHPUnit\Framework\TestCase;

/**
 * Phase 8b.1 / F-13: cli-dev no longer ships Gemvc\CLI\CommandCategories.
 */
final class Phase8b1DevCommandCategoriesOwnershipTest extends TestCase
{
    public function testDuplicateCommandCategoriesFileRemoved(): void
    {
        $root = dirname(__DIR__, 2);
        $this->assertFileDoesNotExist($root . '/src/CommandCategories.php');
        $this->assertFileExists($root . '/src/DevCommandCategories.php');
    }

    public function testDevCommandCategoriesOriginAndMappings(): void
    {
        $origin = (new \ReflectionClass(DevCommandCategories::class))->getFileName();
        $this->assertIsString($origin);
        $this->assertStringEndsWith('/src/DevCommandCategories.php', str_replace('\\', '/', $origin));
        $this->assertSame('CreateService', DevCommandCategories::getCommandClass('create:service'));
        $this->assertFalse(method_exists(DevCommandCategories::class, 'getDevCommandHints'));
    }
}
