<?php

namespace Hudhaifas\MCP\Tests;

use Hudhaifas\MCP\Grant;
use Hudhaifas\MCP\Models\Connection;
use RuntimeException;
use SilverStripe\Control\HTTPRequest;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\ORM\FieldType\DBDatetime;
use SilverStripe\Security\Member;
use SilverStripe\Security\Security;

class GrantTest extends SapphireTest
{
    protected $usesDatabase = true;

    private function request(?string $header): HTTPRequest
    {
        $request = new HTTPRequest('POST', 'mcp');

        return $header === null ? $request : $request->addHeader('Authorization', $header);
    }

    private function connection(array $fields = []): Connection
    {
        $connection = Connection::create($fields + [
            'IsActive' => true,
            'AccessHash' => Connection::hash('token'),
            'AccessExpires' => '2026-01-01 10:00:00',
            'OwnerID' => $this->createMemberWithPermission('VIEW_SITE')->ID,
        ]);
        $connection->write();

        return $connection;
    }

    public function testFrom(): void
    {
        $connection = $this->connection();
        $from = fn(?string $header = 'Bearer token') => Grant::from($this->request($header));
        DBDatetime::withFixedNow('2026-01-01 09:59:59', function () use ($from, $connection) {
            $grant = $from();
            $this->assertSame([$connection->ID, $connection->OwnerID], [$grant->connection->ID, $grant->member->ID]);
            foreach ([null, 'Bearer other', 'token', 'Basic token', 'Bearer '] as $header) {
                $this->assertNull($from($header), (string) $header);
            }
        });
        DBDatetime::withFixedNow('2026-01-01 10:00:00', fn() => $this->assertNull($from(), 'its token ran out'));
        DBDatetime::withFixedNow('2026-01-01 09:00:00', function () use ($from, $connection) {
            $connection->swap(['IsActive' => 0]);
            $this->assertNull($from(), 'it ended');
            $connection->swap(['IsActive' => 1]);
            $connection->Owner()->delete();
            $this->assertNull($from(), 'its member is gone');
        });
    }

    public function testFromSaysWhenItWasUsedToTheQuarterOfAnHour(): void
    {
        $id = $this->connection()->ID;
        foreach (['09:00:00' => '09:00:00', '09:15:00' => '09:00:00', '09:15:01' => '09:15:01'] as $now => $said) {
            DBDatetime::withFixedNow("2026-01-01 $now", fn() => Grant::from($this->request('Bearer token')));
            $this->assertSame("2026-01-01 $said", Connection::get()->byID($id)->LastUsed);
        }
    }

    public function testAllows(): void
    {
        $tools = [
            'read' => ['readOnly' => true],
            'nothing said' => [],
            'not quite true' => ['readOnly' => 1],
            'admin read' => ['readOnly' => true, 'admin' => true],
            'admin write' => ['admin' => true],
            'admin as a text' => ['readOnly' => true, 'admin' => 'true'],
            'admin left empty' => ['readOnly' => true, 'admin' => null],
            'admin as a number' => ['readOnly' => true, 'admin' => 1],
            'not for admins' => ['readOnly' => true, 'admin' => false],
        ];
        $allowed = fn(string $permission, string $access) => array_keys(array_filter($tools, fn($tool) => (new Grant(
            $this->createMemberWithPermission($permission),
            Connection::create(['Access' => $access])
        ))->allows($tool)));

        $this->assertSame(['read', 'not for admins'], $allowed('VIEW_SITE', 'Read'));
        $this->assertSame(['read', 'nothing said', 'not quite true', 'not for admins'], $allowed('VIEW_SITE', 'Write'));
        $this->assertSame(['read', 'admin read', 'admin as a text', 'admin left empty', 'admin as a number', 'not for admins'], $allowed('ADMIN', 'Read'));
        $this->assertSame(array_keys($tools), $allowed('ADMIN', 'Write'));
    }

    public function testActAndCurrent(): void
    {
        $this->logOut();
        $this->assertNull(Grant::current());
        $outer = new Grant($this->createMemberWithPermission('VIEW_SITE'), Connection::create());
        $answer = $outer->act(function () use ($outer) {
            $this->assertSame($outer->member->ID, Security::getCurrentUser()->ID);
            try {
                (new Grant(Member::create(), Connection::create()))->act(fn() => throw new RuntimeException());
            } catch (RuntimeException) {
            }
            $this->assertSame($outer, Grant::current());

            return 'done';
        });
        $this->assertSame('done', $answer);
        $this->assertNull(Grant::current());
        $this->assertNull(Security::getCurrentUser());
    }
}
