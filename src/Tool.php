<?php

namespace Hudhaifas\MCP;

/**
 * A tool an assistant may call. Implement it, and register the class under the name it is called by:
 *
 *   Hudhaifas\MCP\ToolRegistry:
 *     tools:
 *       GetArticle: MyArticleTool
 *
 * The server checks the tool's level (readOnly, admin) and the arguments before run(). Whether this member may see or
 * change this record is the tool's own check, with canView() and canEdit() as anywhere in Silverstripe.
 */
interface Tool
{
    /**
     * What the tool is:
     *
     *   description  what it does and answers, for the assistant to choose by
     *   title        the name people see; made from the name when left out
     *   readOnly     true: only reads. Anything else, or left out, is a tool that changes data, and only a connection
     *                that may write has it
     *   admin        true: listed and run only for an administrator
     *   destructive  true: overwrites or removes what was there
     *   idempotent   true: the same call again changes nothing more
     *   openWorld    true: reaches out of the site (sends an email, asks another service); false: it doesn't
     *   counts       the parameter whose items each change a record, to count against a connection's hourly limit
     *   parameters   name => JSON Schema of the value, with 'required' => true on the ones it needs. An object
     *                takes only the properties it names, in objects and lists inside it too, unless it says
     *                'additionalProperties' => true. A schema under oneOf, anyOf or allOf is sent as it is written
     */
    public static function describe(): array;

    /**
     * Does it, with the arguments as checked against describe(). The answer is an array or a string; a failure the
     * person should read is a ToolException.
     */
    public static function run(array $params);
}
