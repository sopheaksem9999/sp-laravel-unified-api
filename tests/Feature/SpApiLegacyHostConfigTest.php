<?php

declare(strict_types=1);

namespace Sopheak\Core\Tests\Feature;

use Sopheak\Core\Services\RecordConfigService;
use Illuminate\Foundation\Application;
use Sopheak\Core\Tests\TestCase;

/** A host that still ships config/sp-laravel-api.php (values loaded before providers register). */
class SpApiLegacyHostConfigTest extends TestCase
{
    /**
     * @param Application $app
     */
    protected function resolveApplicationBootstrappers($app)
    {
        $app['config']->set('sp-laravel-api', [
            'auth' => ['guard' => 'legacy-guard'],
            'response' => ['include_request_id' => false],
        ]);

        parent::resolveApplicationBootstrappers($app);
    }

    /** @test */
    public function a_legacy_host_config_is_honoured_through_the_new_key(): void
    {
        $this->assertSame('legacy-guard', config('sp-api.auth.guard'));
        $this->assertFalse(config('sp-api.response.include_request_id'));
        $this->assertSame('legacy-guard', RecordConfigService::authGuard());
    }

    /** @test */
    public function packaged_defaults_still_fill_the_gaps(): void
    {
        $this->assertNotNull(config('sp-api.openapi.output'));
    }

    /** @test */
    public function the_legacy_key_still_reads_back_the_resolved_values(): void
    {
        $this->assertSame('legacy-guard', config('sp-laravel-api.auth.guard'));
    }
}
