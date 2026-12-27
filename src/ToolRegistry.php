<?php

namespace Hudhaifas\MCP;

use LogicException;
use Psr\Log\LoggerInterface;
use SilverStripe\Core\Config\Configurable;
use SilverStripe\Core\Injector\Injector;
use Throwable;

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
            try {
                $about = is_subclass_of($class, Tool::class) ? $class::describe() : throw new LogicException();
            } catch (Throwable $e) {
                // One that is broken is given to nobody, and the others go on
                Injector::inst()->get(LoggerInterface::class)
                    ->error('[MCP] Not a working Tool', ['tool' => $name, 'error' => get_class($e)]);
                continue;
            }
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
