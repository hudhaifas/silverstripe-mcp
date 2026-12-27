<?php

namespace Hudhaifas\MCP\Tests;

use Hudhaifas\MCP\Grant;
use Hudhaifas\MCP\Models\Connection;
use Hudhaifas\MCP\Tests\MCPControllerTest\AdminTool;
use Hudhaifas\MCP\Tests\MCPControllerTest\EchoTool;
use Hudhaifas\MCP\Tests\MCPControllerTest\WriteTool;
use Hudhaifas\MCP\ToolRegistry;
use Psr\Log\LoggerInterface;
use SilverStripe\Core\Config\Config;
use SilverStripe\Core\Injector\Injector;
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
            'NotATool' => self::class,
            'Missing' => 'NoSuchClass',
        ]);
        Config::modify()->set(ToolRegistry::class, 'admin_only', ['Kept']);
        // The site is told of the two that can't be tools, and the others go on
        $log = $this->createMock(LoggerInterface::class);
        $log->expects($this->exactly(4))->method('error')->with($this->matchesRegularExpression('/ (NotATool|Missing) is not a Tool$/'));
        Injector::inst()->registerService($log, LoggerInterface::class);
        $names = fn(string $permission, string $access) => array_map(
            fn($tool) => $tool->definition()->name,
            ToolRegistry::toolsFor(new Grant(
                $this->createMemberWithPermission($permission),
                Connection::create(['Access' => $access])
            ))
        );

        $this->assertSame(['Read'], $names('VIEW_SITE', 'Read'));
        $this->assertSame(['Read', 'Kept', 'Admin'], $names('ADMIN', 'Read'));
    }
}
