<?php

namespace Hudhaifas\MCP\Tests;

use Hudhaifas\MCP\Dev\AssistantTrait;
use Hudhaifas\MCP\Grant;
use Hudhaifas\MCP\Models\Connection;
use Hudhaifas\MCP\Tests\AssistantTraitTest\NestedTool;
use Hudhaifas\MCP\ToolRegistry;
use SilverStripe\Control\HTTPRequest;
use SilverStripe\Core\Config\Config;
use SilverStripe\Dev\SapphireTest;

/** What a site's own tests call its tools with, on a tool that takes objects inside its arguments */
class AssistantTraitTest extends SapphireTest
{
    use AssistantTrait;

    protected $usesDatabase = true;

    protected function setUp(): void
    {
        parent::setUp();
        Config::modify()->set(ToolRegistry::class, 'tools', ['Nested' => NestedTool::class]);
    }

    public function testAnObjectTakesOnlyThePropertiesItNames(): void
    {
        $token = $this->connect($this->createMemberWithPermission('VIEW_SITE'), 'Read');
        $properties = $this->tools($token)['Nested']['inputSchema']['properties'];
        $this->assertFalse($properties['Items']['items']['additionalProperties']);
        $this->assertTrue($properties['Named']['additionalProperties']);
        $this->assertArrayNotHasKey('additionalProperties', $properties['Any']);

        $call = fn(array $arguments) => $this->refusalOf($this->callTool($token, 'Nested', $arguments));
        $this->assertNull($call(['Items' => [['ID' => 1]], 'Named' => ['ID' => 1, 'x' => 2], 'Any' => ['x' => 1]]));
        $this->assertStringContainsString('Extra', $call(['Items' => [['ID' => 1, 'Extra' => 2]]]));
        $this->assertStringContainsString('ID', $call(['Items' => [(object) []]]));
    }

    public function testTheConnectionOfARefusedRequestIsKnown(): void
    {
        $token = $this->connect($this->createMemberWithPermission('VIEW_SITE'));
        $request = new HTTPRequest('POST', 'mcp');
        $this->assertNull(Connection::from($request));
        $request->addHeader('Authorization', "Bearer $token");
        $this->assertNotNull(Grant::from($request));

        $connection = Connection::from($request);
        $connection->AccessExpires = '2001-01-01 00:00:00';
        $connection->write();
        $this->assertNull(Grant::from($request));
        $this->assertSame($connection->ID, Connection::from($request)->ID);
    }
}
