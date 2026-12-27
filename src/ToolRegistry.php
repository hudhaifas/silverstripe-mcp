<?php

namespace Hudhaifas\MCP;

use SilverStripe\Core\Config\Configurable;

/**
 * The tools of the site and its modules, each registered in the configuration of the module it belongs to.
 */
class ToolRegistry
{
    use Configurable;

    /** @config The name an assistant calls it by => its class, a Tool */
    private static $tools = [];

    /** @config Names of tools this site keeps for administrators. It can only restrict: a tool that says so itself stays so */
    private static $admin_only = [];

    /**
     * The tools a request may be given: the one place where the levels are applied. Only these are listed and run.
     *
     * @return RegisteredTool[]
     */
    public static function toolsFor(Grant $grant): array
    {
        $tools = [];
        foreach (array_filter(static::config()->get('tools')) as $name => $class) {
            $about = $class::describe();
            if (in_array($name, static::config()->get('admin_only'), true)) {
                $about['admin'] = true;
            }
            if ($grant->allows($about)) {
                $tools[] = new RegisteredTool($name, $class, $about);
            }
        }

        return $tools;
    }
}
