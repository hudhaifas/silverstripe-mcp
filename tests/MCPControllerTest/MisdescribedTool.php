<?php

namespace Hudhaifas\MCP\Tests\MCPControllerTest;

/** Answers describe() with the wrong shape */
class MisdescribedTool extends UndeclaredTool
{
    public static function describe(): array
    {
        return ['readOnly' => true, 'title' => ['wrong']];
    }
}
