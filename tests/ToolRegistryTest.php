<?php

namespace Hudhaifas\MCP\Tests;

use Hudhaifas\MCP\Grant;
use Hudhaifas\MCP\Models\Connection;
use Hudhaifas\MCP\Tests\MCPControllerTest\AdminTool;
use Hudhaifas\MCP\Tests\MCPControllerTest\EchoTool;
use Hudhaifas\MCP\Tests\MCPControllerTest\WriteTool;
use Hudhaifas\MCP\ToolRegistry;
use SilverStripe\Core\Config\Config;
use SilverStripe\Dev\SapphireTest;

class ToolRegistryTest extends SapphireTest
{
    protected $usesDatabase = true;

    public function testToolsFor(): void
    {
        Config::modify()->set(ToolRegistry::class, 'tools', [
            'Read' => EchoTool::class,
            'Kept' => EchoTool::class,
            'Admin' => AdminTool::class,
            'Change' => WriteTool::class,
            'TakenOut' => null,
        ]);
        Config::modify()->set(ToolRegistry::class, 'admin_only', ['Kept']);
        $names = fn(string $permission, string $access) => array_map(
            fn($tool) => $tool->definition()->name,
            ToolRegistry::toolsFor(new Grant(
                $this->createMemberWithPermission($permission),
                Connection::create(['Access' => $access])
            ))
        );

        $this->assertSame(['Read'], $names('VIEW_SITE', 'Read'));
        $this->assertSame(['Read', 'Change'], $names('VIEW_SITE', 'Write'));
        $this->assertSame(['Read', 'Kept', 'Admin'], $names('ADMIN', 'Read'));
        $this->assertSame(['Read', 'Kept', 'Admin', 'Change'], $names('ADMIN', 'Write'));
    }
}
