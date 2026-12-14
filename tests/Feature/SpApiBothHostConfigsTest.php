<?php

declare(strict_types=1);

namespace Sopheak\Core\Tests\Feature;

use Illuminate\Foundation\Application;
use Sopheak\Core\Tests\TestCase;

/** A host with both files: sp-api wins, legacy fills gaps. */
class SpApiBothHostConfigsTest extends TestCase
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
        $app['config']->set('sp-api', ['auth' => ['guard' => 'new-guard']]);

        parent::resolveApplicationBootstrappers($app);
    }

    /** @test */
    public function the_new_key_wins_and_the_legacy_key_fills_gaps(): void
    {
        $this->assertSame('new-guard', config('sp-api.auth.guard'));
        $this->assertFalse(config('sp-api.response.include_request_id'));
    }
}
