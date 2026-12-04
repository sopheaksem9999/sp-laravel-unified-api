<?php

declare(strict_types=1);

namespace Sopheak\Core\Tests\Feature;

use Sopheak\Core\Tests\TestCase;

class ValidateMcpDriverTest extends TestCase
{
    public function test_an_enabled_legacy_driver_is_reported_as_deprecated(): void
    {
        config(['record.mcp.enabled' => true, 'record.mcp.driver' => 'legacy']);

        $this->artisan('sp-laravel-api:validate')
            ->expectsOutputToContain('The legacy MCP driver is deprecated. Removal is deferred to a future major release.')
            ->run();

        $this->countOutputExpectations();
    }

    public function test_the_laravel_driver_is_not_reported(): void
    {
        config(['record.mcp.enabled' => true, 'record.mcp.driver' => 'laravel']);

        $this->artisan('sp-laravel-api:validate')
            ->doesntExpectOutputToContain('legacy MCP driver is deprecated')
            ->run();

        $this->countOutputExpectations();
    }

    public function test_a_disabled_mcp_module_is_not_reported(): void
    {
        config(['record.mcp.enabled' => false, 'record.mcp.driver' => 'legacy']);

        $this->artisan('sp-laravel-api:validate')
            ->doesntExpectOutputToContain('legacy MCP driver is deprecated')
            ->run();

        $this->countOutputExpectations();
    }
}
