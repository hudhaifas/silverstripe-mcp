<?php

namespace Hudhaifas\MCP\Tests;

use Hudhaifas\MCP\Controller\MCPController;
use Hudhaifas\MCP\Grant;
use Hudhaifas\MCP\Model\Connection;
use Hudhaifas\MCP\Tests\MCPControllerTest\AdminTool;
use Hudhaifas\MCP\Tests\MCPControllerTest\BrokenMetrics;
use Hudhaifas\MCP\Tests\MCPControllerTest\BrokenTool;
use Hudhaifas\MCP\Tests\MCPControllerTest\EchoTool;
use Hudhaifas\MCP\Tests\MCPControllerTest\RenameGroupTool;
use Hudhaifas\MCP\Tests\MCPControllerTest\UndeclaredTool;
use Hudhaifas\MCP\Tests\MCPControllerTest\WriteTool;
use Hudhaifas\MCP\ToolRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use RuntimeException;
use SilverStripe\Control\Director;
use SilverStripe\Control\HTTPResponse;
use SilverStripe\Core\Config\Config;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Dev\FunctionalTest;
use SilverStripe\Security\Group;
use SilverStripe\Security\Member;
use SilverStripe\Security\Security;

class MCPControllerTest extends FunctionalTest
{
    protected $usesDatabase = true;

    protected function setUp(): void
    {
        parent::setUp();
        $this->logOut();
        Config::modify()->set(ToolRegistry::class, 'tools', [
            'Echo' => EchoTool::class,
            'AdminOnly' => AdminTool::class,
            'Undeclared' => UndeclaredTool::class,
            'Change' => WriteTool::class,
            'AdminChange' => WriteTool::class,
        ]);
        Config::modify()->set(ToolRegistry::class, 'admin_only', ['AdminChange']);
        // The site's own line of configuration, ahead of the CMS's catch-all
        Config::modify()->set(Director::class, 'rules', ['mcp//$Action' => MCPController::class] + Director::config()->get('rules'));
        WriteTool::$runs = 0;
        Config::modify()->set(MCPController::class, 'server_name', 'stamps');
        Config::modify()->set(MCPController::class, 'server_title', 'Stamp collectors');
        Config::modify()->set(MCPController::class, 'instructions', 'A site about stamps.');
    }

    private function connect(string $plain, string $permission = 'VIEW_SITE', array $fields = []): string
    {
        Connection::create($fields + [
            'Title' => $plain,
            'IsActive' => true,
            'AccessHash' => Connection::hash($plain),
            'AccessExpires' => '2999-01-01 00:00:00',
            'OwnerID' => $this->createMemberWithPermission($permission)->ID,
        ])->write();

        return $plain;
    }

    private function send(?string $token, string $method, array $params = [], string $url = 'mcp', array $headers = []): HTTPResponse
    {
        return $this->postRaw($url, $token, json_encode(['jsonrpc' => '2.0', 'id' => 7, 'method' => $method, 'params' => (object) $params]), $headers);
    }

    private function postRaw(string $url, ?string $token, string $body, array $headers = []): HTTPResponse
    {
        return $this->mainSession->sendRequest('POST', $url, [], array_filter($headers + [
            'Content-Type' => 'application/json',
            'Accept' => 'application/json, text/event-stream',
            'Authorization' => $token ? "Bearer $token" : null,
        ]), null, $body);
    }

    private function rpc(?string $token, string $method, array $params = [], string $url = 'mcp'): array
    {
        return json_decode($this->send($token, $method, $params, $url)->getBody(), true);
    }

    private function names(?string $token): array
    {
        return array_column($this->rpc($token, 'tools/list')['result']['tools'], 'name');
    }

    private function tool(?string $token, string $name, array $arguments = []): array
    {
        return $this->rpc($token, 'tools/call', ['name' => $name, 'arguments' => (object) $arguments]);
    }

    private const START = ['protocolVersion' => '2025-11-25', 'clientInfo' => ['name' => 'test', 'version' => '1']];

    public function testEveryRequestNeedsAToken(): void
    {
        $this->connect('off', 'VIEW_SITE', ['IsActive' => false]);
        $this->connect('old', 'VIEW_SITE', ['AccessExpires' => '2001-01-01 00:00:00']);
        // Whoever is signed in to the site in this browser lends the request nothing
        $this->logInWithPermission('ADMIN');
        foreach ([null, 'wrong', 'off', 'old'] as $token) {
            $response = $this->send($token, 'tools/call', ['name' => 'Change']);
            $this->assertSame(401, $response->getStatusCode(), (string) $token);
            $this->assertNotEmpty($response->getHeader('WWW-Authenticate'));
        }
        $this->assertSame(0, WriteTool::$runs);
        $token = $this->connect('new', 'VIEW_SITE', []);
        $this->assertSame(200, $this->send($token, 'tools/list')->getStatusCode());
        $this->assertSame(['Echo'], $this->names($token));
    }

    public function testTheSiteSaysWhoItIsByConfiguration(): void
    {
        $result = $this->rpc($this->connect('k'), 'initialize', self::START + ['capabilities' => (object) []])['result'];
        $this->assertSame('stamps', $result['serverInfo']['name']);
        $this->assertSame('Stamp collectors', $result['serverInfo']['title']);
        $this->assertSame('A site about stamps.', $result['instructions']);
    }

    /** @return array[] what the member is, the access they gave, and every tool the assistant has */
    public static function provideLevels(): array
    {
        return [
            'a member who gave nothing' => ['VIEW_SITE', null, ['Echo']],
            'a member who lets it read' => ['VIEW_SITE', 'Read', ['Echo']],
            'a member who lets it write' => ['VIEW_SITE', 'Write', ['Echo', 'Undeclared', 'Change']],
            'an administrator who lets it read' => ['ADMIN', 'Read', ['Echo', 'AdminOnly']],
            'an administrator who lets it write' => ['ADMIN', 'Write', ['Echo', 'AdminOnly', 'Undeclared', 'Change', 'AdminChange']],
        ];
    }

    #[DataProvider('provideLevels')]
    public function testLevels(string $permission, ?string $access, array $expected): void
    {
        $token = $this->connect('k', $permission, $access ? ['Access' => $access] : []);

        $this->assertSame($expected, $this->names($token));
        foreach (['AdminOnly', 'Undeclared', 'Change', 'AdminChange'] as $name) {
            $before = WriteTool::$runs;
            $answer = $this->tool($token, $name);
            if (in_array($name, $expected, true)) {
                $this->assertFalse($answer['result']['isError'], $name);
            } else {
                $this->assertSame(-32602, $answer['error']['code'], $name);
                $this->assertSame($before, WriteTool::$runs, $name);
            }
        }
        $this->assertNull(Security::getCurrentUser());
        $this->assertNull(Grant::current());
    }

    public function testEachConnectionActsAsItsOwnMember(): void
    {
        foreach (['a' => 'ADMIN', 'b' => 'CMS_ACCESS_CMSMain'] as $token => $permission) {
            $this->connect($token, $permission);
            $member = $this->tool($token, 'Echo', ['Text' => 'x'])['result']['structuredContent']['Member'];
            $this->assertSame(Connection::get()->find('Title', $token)->OwnerID, $member);
        }
    }

    public function testAGrantInsideAnotherPutsItBack(): void
    {
        $outer = new Grant(Member::create(), false, Connection::create());
        $outer->act(function () use ($outer) {
            try {
                (clone $outer)->act(fn() => throw new RuntimeException());
            } catch (RuntimeException) {
            }
            $this->assertSame($outer, Grant::current());
        });
        $this->assertNull(Grant::current());
    }

    public function testBrokenMetricsDoNotFailTheCall(): void
    {
        MCPController::add_extension(BrokenMetrics::class);
        try {
            $this->assertFalse($this->tool($this->connect('k', 'VIEW_SITE', ['Access' => 'Write']), 'Change')['result']['isError']);
        } finally {
            MCPController::remove_extension(BrokenMetrics::class);
        }
        $this->assertSame(1, WriteTool::$runs);
    }

    public function testAConnectionEndsWithItsMember(): void
    {
        $this->connect('k', 'CMS_ACCESS_CMSMain', ['Access' => 'Write']);
        $status = fn() => $this->send('k', 'tools/list')->getStatusCode();
        $owner = Member::get()->byID(Connection::get()->find('Title', 'k')->OwnerID);
        $owner->LockedOutUntil = '2999-01-01 00:00:00';
        $owner->write();
        $this->assertSame(401, $status());
        $owner->LockedOutUntil = null;
        $owner->write();
        $this->assertSame(200, $status());
        $owner->delete();
        $this->assertSame(401, $status());
    }

    public function testAToolChecksItsOwnRecord(): void
    {
        Config::modify()->merge(ToolRegistry::class, 'tools', ['RenameGroup' => RenameGroupTool::class]);
        $group = Group::create(['Title' => 'Old']);
        $group->write();
        $rename = fn(string $token) => $this->tool($token, 'RenameGroup', ['ID' => $group->ID, 'Title' => $token])['result'];

        $this->assertTrue($rename($this->connect('nobody', 'VIEW_SITE', ['Access' => 'Write']))['isError']);
        $this->assertSame('Old', Group::get()->byID($group->ID)->Title);
        $answer = $rename($this->connect('admin', 'ADMIN', ['Access' => 'Write']));
        $this->assertFalse($answer['isError'], json_encode($answer));
        $this->assertSame('admin', Group::get()->byID($group->ID)->Title);
    }

    public function testAFailureBeforeTheToolsSaysNothing(): void
    {
        Config::modify()->merge(ToolRegistry::class, 'tools', ['Broken' => BrokenTool::class]);
        $log = new class extends AbstractLogger {
            public string $text = '';
            public function log($level, $message, array $context = []): void
            {
                $this->text .= $message . json_encode($context);
            }
        };
        Injector::inst()->registerService($log, LoggerInterface::class);

        $response = $this->send($this->connect('k'), 'tools/list');
        $this->assertSame(500, $response->getStatusCode());
        $this->assertStringNotContainsString('secret', $response->getBody());
        $this->assertStringContainsString('RuntimeException', $log->text);
        $this->assertStringNotContainsString('secret', $log->text);
    }

    public function testHintsAndSchema(): void
    {
        $tools = array_column($this->rpc($this->connect('k', 'VIEW_SITE', ['Access' => 'Write']), 'tools/list')['result']['tools'], null, 'name');
        $this->assertTrue($tools['Echo']['annotations']['readOnlyHint']);
        // What a tool doesn't say isn't claimed
        $this->assertSame(['title' => 'Undeclared', 'readOnlyHint' => false], $tools['Undeclared']['annotations']);
        $this->assertFalse($tools['Change']['annotations']['destructiveHint']);
        $this->assertTrue($tools['Change']['annotations']['openWorldHint']);

        $schema = $tools['Echo']['inputSchema'];
        $this->assertSame(['Text'], $schema['required']);
        $this->assertArrayNotHasKey('required', $schema['properties']['Text']);
        $this->assertSame(['City'], $schema['properties']['Place']['required']);
        $this->assertSame(['oneOf'], array_keys($schema['properties']['Any']));
        $this->assertSame('string', $schema['properties']['Note']['type']);
    }

    public function testArgumentsAreCheckedAgainstTheListedSchema(): void
    {
        $token = $this->connect('k');
        foreach ([
            ['Times' => 3], ['Any' => 5], ['Any' => true], ['Size' => 2], ['Note' => 'x'], ['Place' => ['City' => 'x', 'Floor' => 3]], ['Code' => 5], ['Code' => 'AB'], ['Place' => ['City' => 'x', 'Tags' => []]],
        ] as $good) {
            $answer = $this->tool($token, 'Echo', ['Text' => 'x'] + $good);
            $this->assertSame(current($good), $answer['result']['structuredContent'][key($good)] ?? $answer);
        }
        foreach ([
            ['Text' => 'x', 'Any' => 'x'], ['Text' => 'x', 'Size' => 3], ['Text' => 'x', 'Note' => 1], ['Text' => 'x', 'Place' => ['City' => 'x', 'Floor' => 'top']],
            [], ['Text' => 5], ['Text' => 'x', 'Times' => 99], ['Text' => 'x', 'Other' => 1], ['Text' => 'x', 'Code' => 'ab'],
            ['Text' => 'x', 'Place' => []], ['Text' => 'x', 'Place' => (object) []], ['Text' => 'x', 'Place' => ['City' => 'x', 'Tags' => ['a' => 'b']]],
        ] as $bad) {
            $this->assertSame(-32602, $this->tool($token, 'Echo', $bad)['error']['code'] ?? null, json_encode($bad));
        }
    }

    public function testOnlyWhatIsMeantForPeopleIsTold(): void
    {
        $token = $this->connect('k');
        foreach ([
            'refuse' => 'You may not see this record.',
            'break' => 'The tool failed.',
            'bytes' => 'The result could not be encoded.',
        ] as $text => $said) {
            $result = $this->tool($token, 'Echo', ['Text' => $text])['result'];
            $this->assertTrue($result['isError'], $text);
            $this->assertSame($said, $result['content'][0]['text']);
        }
    }

    public function testBothErasOfTheProtocol(): void
    {
        $token = $this->connect('k');
        $meta = ['_meta' => [
            'io.modelcontextprotocol/protocolVersion' => '2026-07-28',
            'io.modelcontextprotocol/clientInfo' => ['name' => 'test', 'version' => '1'],
            'io.modelcontextprotocol/clientCapabilities' => (object) [],
        ]];
        $new = fn(string $method, array $params = [], array $headers = []) => json_decode($this->send($token, $method, $params + $meta, 'mcp', $headers + [
            'MCP-Protocol-Version' => '2026-07-28',
            'Mcp-Method' => $method,
        ])->getBody(), true);
        $this->assertArrayHasKey('result', $new('server/discover'));
        $this->assertSame(['Echo'], array_column($new('tools/list')['result']['tools'], 'name'));
        // Nothing here changes while a client listens, so it isn't kept waiting
        $listen = $new('subscriptions/listen', ['notifications' => ['toolsListChanged' => true]], ['Accept' => 'application/json, text/event-stream']);
        $this->assertSame([7, -32601], [$listen['id'], $listen['error']['code']]);
        $this->assertArrayHasKey('error', $new('tools/call', ['name' => 'Change'], ['Mcp-Name' => 'Change']));
        $this->assertSame(0, WriteTool::$runs);
        $this->assertSame('2025-06-18', $this->rpc($token, 'initialize', ['protocolVersion' => '2025-06-18', 'capabilities' => (object) []] + self::START)['result']['protocolVersion']);
    }

    public function testRefusesWhatIsNotAnMcpRequest(): void
    {
        $token = $this->connect('k');
        $get = $this->get('mcp', null, ['Authorization' => "Bearer $token"]);
        $this->assertSame(405, $get->getStatusCode());
        $this->assertStringContainsString('POST', $get->getHeader('Allow'));
        $said = $this->postRaw('mcp', $token, '{"jsonrpc":"2.0","method":"notifications/initialized"}');
        $this->assertSame([202, ''], [$said->getStatusCode(), (string) $said->getBody()]);
        $this->assertStringContainsString('no-store', $said->getHeader('Cache-Control'));
        foreach ([$token, null] as $any) {
            $this->assertSame(403, $this->send($any, 'ping', [], 'mcp', ['Origin' => Director::protocolAndHost()])->getStatusCode());
        }
        foreach (['', '{', '[]', '[{"jsonrpc":"2.0","id":1,"method":"ping"}]', str_repeat('[', 5000) . str_repeat(']', 5000)] as $bad) {
            $this->assertSame(400, $this->postRaw('mcp', $token, $bad)->getStatusCode(), substr($bad, 0, 60));
        }
        Config::modify()->set(MCPController::class, 'max_body_bytes', 20);
        $this->assertSame(413, $this->send($token, 'ping')->getStatusCode());
    }
}
