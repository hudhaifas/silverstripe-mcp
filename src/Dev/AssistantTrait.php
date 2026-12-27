<?php

namespace Hudhaifas\MCP\Dev;

use Hudhaifas\MCP\Models\Connection;
use SilverStripe\Control\Director;
use SilverStripe\Security\Member;

/** For a SapphireTest: calls the MCP server as an assistant that a member connected */
trait AssistantTrait
{
    /** The access token of a new connection of $member's */
    private function connect(Member $member, string $access = 'Write'): string
    {
        $token = bin2hex(random_bytes(16));
        Connection::create([
            'Title' => 'Claude',
            'IsActive' => true,
            'Access' => $access,
            'AccessHash' => Connection::hash($token),
            'AccessExpires' => '2999-01-01 00:00:00',
            'OwnerID' => $member->ID,
        ])->write();

        return $token;
    }

    private function rpc(string $token, string $method, array $params = []): array
    {
        $body = json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => (object) $params]);

        return json_decode(Director::test('mcp', [], [], 'POST', $body, [
            'Content-Type' => 'application/json',
            'Accept' => 'application/json, text/event-stream',
            'Authorization' => "Bearer $token",
        ])->getBody(), true);
    }

    /** The tools of a connection, by their names */
    private function tools(string $token): array
    {
        return array_column($this->rpc($token, 'tools/list')['result']['tools'], null, 'name');
    }

    private function callTool(string $token, string $tool, array $arguments = []): array
    {
        return $this->rpc($token, 'tools/call', ['name' => $tool, 'arguments' => (object) $arguments]);
    }

    /** Why a call did not work, or null when it did: the server's refusal, or the tool's own */
    private function refusalOf(array $answer): ?string
    {
        return $answer['error']['message']
            ?? (($answer['result']['isError'] ?? false) ? $answer['result']['content'][0]['text'] : null);
    }
}
