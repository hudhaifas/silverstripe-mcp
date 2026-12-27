<?php

namespace Hudhaifas\MCP\Tests\MCPControllerTest;

use Hudhaifas\MCP\Tool;
use SilverStripe\Dev\TestOnly;

class AdminTool implements Tool, TestOnly
{
    public static function describe(): array
    {
        return ['readOnly' => true, 'admin' => true, 'description' => 'For administrators.'];
    }

    public static function run(array $params)
    {
        return 'done';
    }
}
