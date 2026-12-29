<?php

namespace Hudhaifas\MCP\Tests;

use Hudhaifas\MCP\Models\Connection;
use Hudhaifas\MCP\ToolException;
use SilverStripe\Control\HTTPRequest;
use SilverStripe\Core\Config\Config;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\ORM\FieldType\DBDatetime;

class ConnectionTest extends SapphireTest
{
    protected $usesDatabase = true;

    private function connection(array $fields = [], string $permission = 'VIEW_SITE'): Connection
    {
        $connection = Connection::create($fields + ['OwnerID' => $this->createMemberWithPermission($permission)->ID]);
        $connection->write();

        return $connection;
    }

    private function saved(Connection $connection): Connection
    {
        return Connection::get()->byID($connection->ID);
    }

    public function testHash(): void
    {
        $this->assertSame('3c469e9d6c5875d37a43f353d4f88e61fcf812c66eee3457465a40b0da4153e0', Connection::hash('token'));
    }

    /** Also one that ended, to say who asked */
    public function testFrom(): void
    {
        $connection = $this->connection(['IsActive' => false, 'AccessHash' => Connection::hash('token')]);
        $this->connection();
        $from = fn(string $header) => Connection::from((new HTTPRequest('POST', 'mcp'))->addHeader('Authorization', $header));
        $this->assertSame($connection->ID, $from('Bearer token')->ID);
        $this->assertNull($from('Bearer other'));
        $this->assertNull($from('Bearer '));
        $this->assertNull($from('token'));
        $this->assertNull(Connection::from(new HTTPRequest('POST', 'mcp')));
    }

    public function testNobodyMakesOrChangesOneByHand(): void
    {
        $admin = $this->createMemberWithPermission('ADMIN');
        $connection = $this->connection();
        $this->assertFalse($connection->canCreate($admin));
        $this->assertFalse($connection->canEdit($admin));
        $this->assertTrue($connection->canDelete($admin));
    }

    public function testItsFieldsShowNoToken(): void
    {
        $names = array_keys($this->connection()->getCMSFields()->dataFields());
        $this->assertContains('Access', $names);
        $this->assertSame([], preg_grep('/Hash|Challenge|Client|Redirect|Expires|Write/', $names));
    }

    public function testActiveOwner(): void
    {
        $connection = $this->connection();
        $owner = $connection->Owner();
        $this->assertSame($owner->ID, $connection->activeOwner()->ID);
        $owner->LockedOutUntil = '2999-01-01 00:00:00';
        $owner->write();
        $this->assertNull($this->saved($connection)->activeOwner());
        $owner->delete();
        $this->assertNull($this->saved($connection)->activeOwner());
    }

    public function testSwap(): void
    {
        $connection = $this->connection(['Title' => 'Claude', 'RefreshHash' => 'old']);
        $other = $this->connection(['RefreshHash' => 'old']);
        $this->assertTrue($connection->swap(['RefreshHash' => 'new'], ['RefreshHash' => 'old']));
        $this->assertFalse($connection->swap(['RefreshHash' => 'late'], ['RefreshHash' => 'old']), 'it was used');
        $this->assertSame(['new', 'Claude'], [$this->saved($connection)->RefreshHash, $this->saved($connection)->Title]);
        $this->assertSame('old', $this->saved($other)->RefreshHash);
        $this->assertTrue($connection->swap(['RefreshHash' => null]));
        $this->assertNull($this->saved($connection)->RefreshHash);
    }

    public function testSpend(): void
    {
        Config::modify()->set(Connection::class, 'write_limit', 3);
        Config::modify()->set(Connection::class, 'admin_write_limit', 4);
        $spends = function (Connection $connection, int $cost): bool {
            try {
                $connection->spend($cost);
            } catch (ToolException) {
                return false;
            }

            return true;
        };
        $member = $this->connection();
        $admin = $this->connection([], 'ADMIN');
        DBDatetime::withFixedNow('2026-01-01 09:59:59', function () use ($spends, $member, $admin) {
            $this->assertFalse($spends($member, 4), 'more than an hour has');
            $this->assertTrue($spends($member, 2));
            $this->assertFalse($spends($member, 2), 'none of it is counted');
            $this->assertTrue($spends($member, 1));
            $this->assertFalse($spends($member, 1));
            $this->assertTrue($spends($admin, 4));
            $this->assertFalse($spends($admin, 1));
        });
        DBDatetime::withFixedNow('2026-01-01 10:00:00', fn() => $this->assertTrue($spends($member, 3), 'a new hour'));
    }

    public function testTheLimitSaysWhenItOpensAgain()
    {
        Config::modify()->set(Connection::class, 'write_limit', 3);
        $connection = $this->connection();
        $refused = function (int $cost) use ($connection): string {
            try {
                $connection->spend($cost);
            } catch (ToolException $e) {
                return $e->getMessage();
            }

            return '';
        };
        DBDatetime::withFixedNow('2026-01-01 23:17:30', function () use ($connection, $refused) {
            $connection->spend(3);
            $this->assertStringContainsString('opens again in 43 minute(s), at the next full hour', $refused(1));
            // More than an hour has never fits, whenever it is sent
            $this->assertStringContainsString('send fewer at a time', $refused(4));
        });
        DBDatetime::withFixedNow('2026-01-01 23:59:59', fn() => $this->assertStringContainsString('in 1 minute(s)', $refused(1)));
    }
}
