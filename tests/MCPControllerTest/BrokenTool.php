<?php

namespace Hudhaifas\MCP\Tests\MCPControllerTest;

use Hudhaifas\MCP\Tool;
use RuntimeException;
use SilverStripe\Dev\TestOnly;

class BrokenTool implements Tool, TestOnly
{
    public static function describe(): array
    {
        throw new RuntimeException('SELECT secret');
    }

    public static function run(array $params)
    {
    }
}
