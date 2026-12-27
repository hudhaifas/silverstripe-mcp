<?php

namespace Hudhaifas\MCP\Admins;

use Hudhaifas\MCP\Models\Connection;
use SilverStripe\Admin\ModelAdmin;

/** The assistants that members connected, for an administrator to see and to delete */
class ConnectionAdmin extends ModelAdmin
{
    private static $managed_models = [
        Connection::class
    ];
    private static $url_segment = 'mcp-connections';

    private static $menu_title = 'Connected assistants';
    private static $menu_icon_class = 'font-icon-link';

    public $showImportForm = false;
}
