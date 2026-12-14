<?php

declare(strict_types=1);

namespace Sopheak\Core\Tests\Feature;

use Illuminate\Support\Facades\File;
use Sopheak\Core\Tests\TestCase;

/**
 * SPAPI-152 (a): a host that overrode the docs page under the pre-rename view namespace
 * (`resources/views/vendor/sp-laravel-api/scalar.blade.php`) keeps seeing it at `/api-docs`.
 */
class ApiDocsViewOverrideTest extends TestCase
{
    private string $viewsDir;

    protected function setUp(): void
    {
        $this->viewsDir = sys_get_temp_dir() . '/sp_views_' . uniqid('', true);
        mkdir($this->viewsDir, 0o755, true);

        parent::setUp();
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->viewsDir);

        parent::tearDown();
    }

    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);

        $app['config']->set('view.paths', [$this->viewsDir]);
    }

    private function override(string $namespace, string $marker): void
    {
        mkdir($this->viewsDir . '/vendor/' . $namespace, 0o755, true);
        file_put_contents($this->viewsDir . '/vendor/' . $namespace . '/scalar.blade.php', $marker);
    }

    /**
     * A fresh application per case: the view finder resolves override paths while the provider boots.
     */
    private function docs(): string
    {
        $this->refreshApplication();

        return (string) $this->get('/api-docs')->assertOk()->getContent();
    }

    public function test_the_packaged_page_is_served_without_an_override(): void
    {
        $this->assertStringContainsString('<html', $this->docs());
    }

    public function test_an_override_under_the_old_view_namespace_is_honoured(): void
    {
        $this->override('sp-laravel-api', 'LEGACY-OVERRIDE');

        $this->assertSame('LEGACY-OVERRIDE', $this->docs());
    }

    public function test_an_override_under_the_new_view_namespace_is_honoured(): void
    {
        $this->override('sp-api', 'NEW-OVERRIDE');

        $this->assertSame('NEW-OVERRIDE', $this->docs());
    }

    public function test_the_new_override_wins_when_both_exist(): void
    {
        $this->override('sp-laravel-api', 'LEGACY-OVERRIDE');
        $this->override('sp-api', 'NEW-OVERRIDE');

        $this->assertSame('NEW-OVERRIDE', $this->docs());
    }
}
