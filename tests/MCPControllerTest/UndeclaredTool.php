<?php

namespace Hudhaifas\MCP\Tests\MCPControllerTest;

use Hudhaifas\MCP\Tool;
use SilverStripe\Dev\TestOnly;

/** A tool that doesn't say whether it changes data */
class UndeclaredTool extends Tool implements TestOnly
{
    public static function describe(): array
    {
        return ['description' => 'Says nothing of its level.'];
    }

    public static function run(array $params): array|string
    {
        return [];
    }
}
