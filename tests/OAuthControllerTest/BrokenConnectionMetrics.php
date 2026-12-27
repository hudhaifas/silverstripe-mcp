<?php

namespace Hudhaifas\MCP\Tests\OAuthControllerTest;

use RuntimeException;
use SilverStripe\Core\Extension;
use SilverStripe\Dev\TestOnly;

class BrokenConnectionMetrics extends Extension implements TestOnly
{
    protected function onAfterConnect(): void
    {
        throw new RuntimeException('metrics are down');
    }

    protected function onAfterDisconnect(): void
    {
        throw new RuntimeException('metrics are down');
    }
}
