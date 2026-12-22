<?php

declare(strict_types=1);

namespace Sopheak\Core\Tests\Feature;

/** The same resource-server behaviour on the `laravel` driver. */
class McpOAuthResourceLaravelDriverTest extends McpOAuthResourceTest
{
    protected string $driver = 'laravel';
}
