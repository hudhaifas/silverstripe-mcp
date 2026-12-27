<?php

namespace Hudhaifas\MCP\Tests\AssistantTraitTest;

use Hudhaifas\MCP\Tool;
use SilverStripe\Dev\TestOnly;

class NestedTool extends Tool implements TestOnly
{
    public static function describe(): array
    {
        $properties = ['ID' => ['type' => 'integer', 'required' => true]];

        return [
            'readOnly' => true,
            'description' => 'Takes objects',
            'parameters' => [
                'Items' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => $properties]],
                'Named' => ['type' => 'object', 'properties' => $properties, 'additionalProperties' => true],
                'Any' => ['type' => 'object'],
            ],
        ];
    }

    public static function run(array $params): array
    {
        return $params;
    }
}
