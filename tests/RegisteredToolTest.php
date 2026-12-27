<?php

namespace Hudhaifas\MCP\Tests;

use Hudhaifas\MCP\Grant;
use Hudhaifas\MCP\Models\Connection;
use Hudhaifas\MCP\RegisteredTool;
use Hudhaifas\MCP\Tests\MCPControllerTest\EchoTool;
use Hudhaifas\MCP\Tests\MCPControllerTest\WriteTool;
use Mcp\Server\ClientGateway;
use Mcp\Server\Exception\ToolCallException;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\LoggerInterface;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Dev\SapphireTest;

class RegisteredToolTest extends SapphireTest
{
    protected $usesDatabase = true;

    /** What the assistant is told of a tool */
    private function listed(array $about, string $name = 'GetStamp'): array
    {
        return json_decode(json_encode((new RegisteredTool($name, EchoTool::class, $about))->definition()), true);
    }

    private function schemaOf(array $parameter): array
    {
        return $this->listed(['parameters' => ['P' => $parameter]])['inputSchema']['properties']['P'];
    }

    private function execute(string $class, array $arguments): mixed
    {
        return (new RegisteredTool('GetStamp', $class, $class::describe()))
            ->execute($arguments, $this->createStub(ClientGateway::class));
    }

    public function testDefinition(): void
    {
        $listed = $this->listed(['description' => 'Reads.', 'title' => 'A stamp', 'readOnly' => true, 'openWorld' => false]);
        $this->assertSame(['GetStamp', 'A stamp', 'Reads.'], [$listed['name'], $listed['title'], $listed['description']]);
        $this->assertSame(['title' => 'A stamp', 'readOnlyHint' => true, 'openWorldHint' => false], $listed['annotations']);
        $this->assertSame([['type' => 'oauth2', 'scopes' => ['read']]], $listed['_meta']['securitySchemes']);

        // One that says nothing is taken for one that changes data
        $listed = $this->listed([]);
        $this->assertSame(['title' => 'Get stamp', 'readOnlyHint' => false], $listed['annotations']);
        $this->assertSame(['write'], $listed['_meta']['securitySchemes'][0]['scopes']);
        $this->assertStringContainsString('"properties":{}', json_encode((new RegisteredTool('A', EchoTool::class, []))->definition()));
    }

    public function testTheTitleIsTheNameInWords(): void
    {
        foreach (['GetPersonChildren' => 'Get person children', 'ReadPDFFile' => 'Read pdf file', 'Echo' => 'Echo'] as $name => $title) {
            $this->assertSame($title, $this->listed([], $name)['title']);
        }
    }

    public function testRequiredBecomesTheObjectsList(): void
    {
        $schema = $this->listed(['parameters' => ['ID' => ['type' => 'integer', 'required' => true], 'Note' => ['description' => 'x', 'required' => false]]])['inputSchema'];
        $this->assertSame(['ID'], $schema['required']);
        $this->assertSame(['type' => 'integer'], $schema['properties']['ID']);
        $this->assertSame('string', $schema['properties']['Note']['type'], 'only described, so a text');
        $this->assertFalse($schema['additionalProperties']);
    }

    public function testAnObjectTakesOnlyThePropertiesItNames(): void
    {
        $object = ['type' => 'object', 'properties' => ['ID' => ['type' => 'integer', 'required' => true]]];
        $closed = ['type' => 'object', 'properties' => ['ID' => ['type' => 'integer']], 'additionalProperties' => false, 'required' => ['ID']];
        $this->assertEquals($closed, $this->schemaOf($object));
        $this->assertEquals($closed, $this->schemaOf(['type' => 'array', 'items' => $object])['items']);
        $this->assertEquals($closed, $this->schemaOf(['type' => 'object', 'properties' => ['In' => $object]])['properties']['In']);
        $this->assertTrue($this->schemaOf($object + ['additionalProperties' => true])['additionalProperties']);
        // One that names none, and what is written as JSON Schema itself, stay as they were
        foreach ([['type' => 'object'], ['oneOf' => [['type' => 'object', 'properties' => ['ID' => ['type' => 'integer']]]]], ['enum' => [1, 2]]] as $own) {
            $this->assertSame($own, $this->schemaOf($own));
        }
    }

    public function testExecute(): void
    {
        $this->assertSame('x', $this->execute(EchoTool::class, ['Text' => 'x'])['Text']);
    }

    /** @return array[] what a tool ran into, and what the person is told */
    public static function provideFailures(): array
    {
        return [
            'what the tool refuses' => ['refuse', 'You may not see this record.'],
            'a record that is not valid' => ['invalid', 'The year is wrong.'],
            'anything else' => ['break', 'The tool failed.'],
            'a long text' => ['long', str_repeat('ك', 300)],
            'an answer that is no text' => ['bytes', 'The result could not be encoded.'],
        ];
    }

    #[DataProvider('provideFailures')]
    public function testExecuteTellsOnlyWhatIsMeantForPeople(string $text, string $told): void
    {
        $log = $this->createMock(LoggerInterface::class);
        // Its name and the kind of error, never the arguments or what the error says
        $log->expects($text === 'bytes' ? $this->never() : $this->once())->method('warning')->with(
            '[MCP] Tool failed',
            $this->callback(fn($context) => array_keys($context) === ['tool', 'error'] && class_exists($context['error']))
        );
        Injector::inst()->registerService($log, LoggerInterface::class);
        $this->expectExceptionObject(new ToolCallException($told));
        $this->execute(EchoTool::class, ['Text' => $text]);
    }

    public function testAToolThatChangesDataSpends(): void
    {
        $connection = Connection::create(['OwnerID' => $this->createMemberWithPermission('VIEW_SITE')->ID]);
        $connection->write();
        $grant = new Grant($connection->Owner(), $connection);
        foreach ([[[], 1], [['Items' => []], 2], [['Items' => [5, 6, 7]], 5]] as [$arguments, $spent]) {
            $grant->act(fn() => $this->execute(WriteTool::class, $arguments));
            $this->assertSame($spent, (int) Connection::get()->byID($connection->ID)->WriteCount);
        }
    }
}
