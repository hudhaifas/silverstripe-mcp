<?php

namespace Hudhaifas\MCP\Models;

use Hudhaifas\MCP\ToolException;
use SilverStripe\Control\HTTPRequest;
use SilverStripe\ORM\DB;
use SilverStripe\ORM\DataObject;
use SilverStripe\ORM\FieldType\DBDatetime;
use SilverStripe\ORM\Queries\SQLUpdate;
use SilverStripe\Security\Member;
use SilverStripe\Security\Permission;

/**
 * An assistant that a member connected to their account, by signing in and agreeing (OAuthController). It acts as that
 * member. Its tokens are kept as hashes, and change only through swap().
 *
 * @method Member Owner()
 */
class Connection extends DataObject
{
    private static $table_name = 'MCPConnection';
    private static $singular_name = 'Connected assistant';
    private static $plural_name = 'Connected assistants';

    private static $db = [
        'Title' => 'Varchar(255)',
        'IsActive' => 'Boolean',
        'Access' => "Enum('Read,Write','Read')", // with Read it is never given a tool that changes data
        'ClientID' => 'Text', // the assistant its tokens are for
        'CodeHash' => 'Varchar(64)',
        'CodeChallenge' => 'Varchar(128)',
        'RedirectURI' => 'Text',
        'CodeExpires' => 'Datetime',
        'RefreshHash' => 'Varchar(64)',
        'PreviousHash' => 'Varchar(64)', // of the refresh token used last
        'FamilyHash' => 'Varchar(64)', // of the part that all its refresh tokens share, to know a used one
        'AccessHash' => 'Varchar(64)',
        'AccessExpires' => 'Datetime', // of the access token
        'LastUsed' => 'Datetime',
        'WriteCount' => 'Int', // the changes made in the hour that began at WriteSince
        'WriteSince' => 'Datetime'
    ];

    private static $has_one = [
        'Owner' => Member::class
    ];

    private static $indexes = [
        'CodeHash' => true,
        'RefreshHash' => true,
        'FamilyHash' => true,
        'AccessHash' => true
    ];

    /**
     * @config
     * How many changes a connection may make in an hour, and one whose member is an administrator. A call of a tool
     * that changes data is one, or as many as the items of the list the tool names in describe()'s `counts`
     */
    private static $write_limit = 500;
    private static $admin_write_limit = 1500;

    private static $summary_fields = [
        'Title' => 'Assistant',
        'Owner.Name' => 'Member',
        'Access' => 'Access',
        'IsActive.Nice' => 'Active',
        'Created' => 'Connected',
        'LastUsed' => 'Last used'
    ];

    private static $default_sort = 'Created DESC';

    public static function hash(string $token): string
    {
        return hash('sha256', $token);
    }

    /**
     * The connection whose access token the request carries, also one that ended or whose token ran out: it says who
     * asked, never what they may do. That is Grant::from().
     */
    public static function from(HTTPRequest $request): ?Connection
    {
        $header = (string) $request->getHeader('Authorization');

        return str_starts_with($header, 'Bearer ')
            ? Connection::get()->find('AccessHash', Connection::hash(trim(substr($header, 7))))
            : null;
    }

    /** Only a member makes one, by connecting an assistant */
    public function canCreate($member = null, $context = [])
    {
        return false;
    }

    /** An administrator ends one by deleting it: what could be turned on again would undo the member's disconnecting */
    public function canEdit($member = null)
    {
        return false;
    }

    /** Without the assistant's tokens */
    public function getCMSFields()
    {
        $fields = parent::getCMSFields();
        $shown = ['Title', 'IsActive', 'Access', 'LastUsed'];
        $fields->removeByName(array_diff(array_keys(static::config()->get('db')), $shown));

        return $fields;
    }

    /** The member it acts for, or null once they are deleted, or while Silverstripe wouldn't let them sign in */
    public function activeOwner(): ?Member
    {
        $owner = $this->Owner();

        return $owner->exists() && $owner->canLogin() ? $owner : null;
    }

    /**
     * Sets columns in one statement, and only while the $where columns still hold their values: of two requests with
     * the same code or refresh token, one changes the row. A write() of a connection read a moment earlier could put
     * back a token that was just revoked.
     *
     * @return bool whether it changed
     */
    public function swap(array $set, array $where = []): bool
    {
        $assign = [];
        foreach ($set as $column => $value) {
            $assign["\"$column\""] = $value;
        }
        $table = static::getSchema()->tableName(Connection::class);
        $conditions = [];
        foreach (['ID' => $this->ID] + $where as $column => $value) {
            $conditions["\"$table\".\"$column\" = ?"] = $value;
        }
        SQLUpdate::create("\"$table\"", $assign, $conditions)->execute();

        return DB::affected_rows() === 1;
    }

    /**
     * Counts its changes against its hour, before they are made.
     *
     * @throws ToolException when they would pass the limit
     */
    public function spend(int $cost): void
    {
        $isAdmin = Permission::checkMember($this->Owner(), 'ADMIN');
        $limit = (int) static::config()->get($isAdmin ? 'admin_write_limit' : 'write_limit');
        $hour = date('Y-m-d H:00:00', DBDatetime::now()->getTimestamp());
        // MySQL assigns left to right: the count is worked out against the hour as it was, then the hour is set
        $table = static::getSchema()->tableName(Connection::class);
        DB::prepared_query(
            "UPDATE \"$table\""
            . ' SET "WriteCount" = CASE WHEN "WriteSince" = ? THEN "WriteCount" + ? ELSE ? END, "WriteSince" = ?'
            . ' WHERE "ID" = ? AND ? <= ? AND ("WriteSince" IS NULL OR "WriteSince" <> ? OR "WriteCount" + ? <= ?)',
            [$hour, $cost, $cost, $hour, $this->ID, $cost, $limit, $hour, $cost, $limit]
        );
        if (DB::affected_rows() !== 1) {
            // Counted by the clock's hours, and told in minutes, as the member's clock may be in another zone
            $wait = (int) ceil((strtotime("$hour +1 hour") - DBDatetime::now()->getTimestamp()) / 60);
            throw new ToolException(
                "This connection may make $limit changes an hour, and this would pass it. Nothing was saved: "
                . ($cost > $limit
                    ? 'send fewer at a time, or continue on the site.'
                    : "the limit opens again in $wait minute(s), at the next full hour. Continue then, or on the site.")
            );
        }
    }
}
