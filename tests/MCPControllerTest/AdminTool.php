<?php

namespace Hudhaifas\MCP\Tests\MCPControllerTest;

use Hudhaifas\MCP\Tool;
use SilverStripe\Dev\TestOnly;

class AdminTool extends Tool implements TestOnly
{
    public static function describe(): array
    {
        return ['readOnly' => true, 'admin' => true, 'description' => 'For administrators.'];
    }

    public static function run(array $params): array|string
    {
        return 'done';
    }
}
