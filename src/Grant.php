<?php

namespace Hudhaifas\MCP;

use Hudhaifas\MCP\Models\Connection;
use SilverStripe\Control\HTTPRequest;
use SilverStripe\ORM\FieldType\DBDatetime;
use SilverStripe\Security\Member;
use SilverStripe\Security\Permission;

/**
 * What one request may do: the member it acts for, and whether it may change data. It comes from the token the request
 * carried, never from the browser's session.
 */
class Grant
{
    /** @internal */
    private static ?Grant $current = null;

    public function __construct(
        public readonly Member $member,
        public readonly bool $write,
        public readonly Connection $connection
    ) {
    }

    /** What a request may do, by the access token in its header, or null when it carries no valid one */
    public static function from(HTTPRequest $request): ?Grant
    {
        $header = (string) $request->getHeader('Authorization');
        if (!str_starts_with($header, 'Bearer ')) {
            return null;
        }
        $now = DBDatetime::now()->getTimestamp();
        $connection = Connection::get()->filter([
            'AccessHash' => Connection::hash(trim(substr($header, 7))),
            'AccessExpires:GreaterThan' => date('Y-m-d H:i:s', $now),
            'IsActive' => true,
        ])->first();
        $member = $connection?->activeOwner();
        if (!$member) {
            return null;
        }
        // Shown to the member; to the quarter of an hour, so a busy assistant doesn't write on every call
        if ((int) strtotime((string) $connection->LastUsed) < $now - 900) {
            $connection->swap(['LastUsed' => date('Y-m-d H:i:s', $now)]);
        }

        return new Grant($member, $connection->Access === 'Write', $connection);
    }

    /**
     * Whether it may be given a tool, by the tool's level. A tool that doesn't say readOnly => true changes data, so a
     * read only grant never has it, not even an administrator's. One for administrators needs a member who is one.
     */
    public function allows(array $tool): bool
    {
        return (($tool['readOnly'] ?? false) === true || $this->write)
            && (($tool['admin'] ?? false) !== true || Permission::checkMember($this->member, 'ADMIN'));
    }

    /** Runs $callback as this grant's member */
    public function act(callable $callback): mixed
    {
        $before = Grant::$current;
        Grant::$current = $this;
        try {
            return Member::actAs($this->member, $callback);
        } finally {
            Grant::$current = $before;
        }
    }

    /** The grant of the call being answered. Null outside one. */
    public static function current(): ?Grant
    {
        return Grant::$current;
    }
}
