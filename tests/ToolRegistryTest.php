<?php

namespace Hudhaifas\MCP\Tests;

use Hudhaifas\MCP\Grant;
use Hudhaifas\MCP\Models\Connection;
use Hudhaifas\MCP\Tests\MCPControllerTest\AdminTool;
use Hudhaifas\MCP\Tests\MCPControllerTest\BrokenTool;
use Hudhaifas\MCP\Tests\MCPControllerTest\EchoTool;
use Hudhaifas\MCP\Tests\MCPControllerTest\MisdescribedTool;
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
            'Broken' => BrokenTool::class,
            'Misdescribed' => MisdescribedTool::class,
        ]);
        Config::modify()->set(ToolRegistry::class, 'admin_only', ['Kept']);
        // The site is told of those that can't be tools, and the others go on
        $log = $this->createMock(LoggerInterface::class);
        $log->expects($this->exactly(8))->method('error')->with(
            '[MCP] Not a working Tool',
            $this->callback(fn($context) => in_array($context['tool'], ['NotATool', 'Missing', 'Broken', 'Misdescribed'], true) && !str_contains(json_encode($context), 'secret'))
        );
        Injector::inst()->registerService($log, LoggerInterface::class);
        $names = fn(string $permission, string $access) => array_map(
            fn($tool) => $tool->definition->name,
            ToolRegistry::toolsFor(new Grant(
                $this->createMemberWithPermission($permission),
                Connection::create(['Access' => $access])
            ))
        );

        $this->assertSame(['Read'], $names('VIEW_SITE', 'Read'));
        $this->assertSame(['Read', 'Kept', 'Admin'], $names('ADMIN', 'Read'));
    }
}
