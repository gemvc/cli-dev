<?php

declare(strict_types=1);

namespace Gemvc\CliDev\Tests\Unit;

use Gemvc\CLI\DevCommandCategories;
use PHPUnit\Framework\TestCase;

final class DevCommandCategoriesTest extends TestCase
{
    public function testDevCommandsAreRegistered(): void
    {
        $this->assertSame('CreateService', DevCommandCategories::getCommandClass('create:service'));
        $this->assertSame('DbInit', DevCommandCategories::getCommandClass('db:init'));
        $this->assertSame('AdminSetpassword', DevCommandCategories::getCommandClass('admin:setpassword'));
        $this->assertSame('', DevCommandCategories::getCommandClass('init'));
        $this->assertSame('', DevCommandCategories::getCommandClass('db:migrate'));
    }

    public function testCategoriesExcludeCoreInit(): void
    {
        $flat = [];
        foreach (DevCommandCategories::CATEGORIES as $commands) {
            foreach (array_keys($commands) as $name) {
                $flat[] = $name;
            }
        }

        $this->assertContains('create:crud', $flat);
        $this->assertNotContains('init', $flat);
        $this->assertNotContains('db:migrate', $flat);
    }

    public function testMetadataHelpers(): void
    {
        $this->assertSame('Code Generation', DevCommandCategories::getCategory('create:model'));
        $this->assertSame('Database (development)', DevCommandCategories::getCategory('db:list'));
        $this->assertSame('Admin', DevCommandCategories::getCategory('admin:setadmin'));
        $this->assertSame('Other', DevCommandCategories::getCategory('unknown'));

        $this->assertStringContainsString('CRUD', DevCommandCategories::getDescription('create:crud'));
        $this->assertSame('', DevCommandCategories::getDescription('missing'));

        $examples = DevCommandCategories::getExamples();
        $this->assertIsArray($examples['create:service']);
        $this->assertIsArray($examples['db:describe']);
        $this->assertIsArray($examples['db:drop']);
        $this->assertContains('vendor/bin/gemvc db:drop users', $examples['db:drop']);
        $this->assertStringContainsString('views', DevCommandCategories::getDescription('db:list'));
        $this->assertStringContainsString('view', strtolower(DevCommandCategories::getDescription('db:describe')));
    }
}
