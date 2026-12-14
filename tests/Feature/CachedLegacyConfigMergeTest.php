<?php

declare(strict_types=1);

namespace Sopheak\Core\Tests\Feature;

use Illuminate\Foundation\Application;
use Sopheak\Core\Tests\TestCase;

/**
 * SPAPI-152 (c): the new (`sp-api`) / legacy (`sp-laravel-api`) config merge when the host's config is cached
 * (`php artisan config:cache`): the cached tree is loaded as is, `mergeConfigFrom()` is skipped, and
 * ConfigNamespaceBridge still runs on every boot.
 */
class CachedLegacyConfigMergeTest extends TestCase
{
    private ?string $cacheFile = null;

    private string|false $previousCachePath = false;

    protected function setUp(): void
    {
        $this->previousCachePath = getenv('APP_CONFIG_CACHE');

        parent::setUp();
    }

    protected function tearDown(): void
    {
        if (null !== $this->cacheFile && is_file($this->cacheFile)) {
            unlink($this->cacheFile);
        }

        false === $this->previousCachePath ? putenv('APP_CONFIG_CACHE') : putenv('APP_CONFIG_CACHE=' . $this->previousCachePath);
        unset($_ENV['APP_CONFIG_CACHE'], $_SERVER['APP_CONFIG_CACHE']);

        parent::tearDown();
    }

    /**
     * @param Application $app
     */
    protected function resolveApplicationBootstrappers($app)
    {
        if (null !== $this->cacheFile && is_file($this->cacheFile)) {
            // What LoadConfiguration does with a cached config: the cached tree IS the configuration.
            // (Testbench's own loader ignores the cache file, so do it here.)
            foreach ((array) require $this->cacheFile as $key => $value) {
                $app['config']->set($key, $value);
            }

            parent::resolveApplicationBootstrappers($app);

            return;
        }

        $app['config']->set('sp-laravel-api', [
            'auth' => ['guard' => 'legacy-guard'],
            'response' => ['include_request_id' => false],
        ]);
        $app['config']->set('sp-api', [
            'response' => ['include_request_id' => true],
        ]);

        parent::resolveApplicationBootstrappers($app);
    }

    /**
     * What `config:cache` writes for this host: the fully booted configuration (package merges and bridge
     * included), exported with var_export().
     */
    private function cacheCurrentConfig(): void
    {
        $this->cacheFile = sys_get_temp_dir() . '/sp_config_cache_' . uniqid('', true) . '.php';
        file_put_contents($this->cacheFile, '<?php return ' . var_export(config()->all(), true) . ';' . PHP_EOL);

        putenv('APP_CONFIG_CACHE=' . $this->cacheFile);
        $_ENV['APP_CONFIG_CACHE'] = $_SERVER['APP_CONFIG_CACHE'] = $this->cacheFile;
    }

    public function test_the_merge_before_caching_is_the_documented_precedence(): void
    {
        $this->assertSame('legacy-guard', config('sp-api.auth.guard'), 'legacy fills a key sp-api does not set');
        $this->assertTrue(config('sp-api.response.include_request_id'), 'sp-api wins a key both set');
        $this->assertNotNull(config('sp-api.openapi.output'), 'packaged defaults fill the rest');
    }

    public function test_a_cached_config_keeps_the_merged_values_and_boots_the_package(): void
    {
        $this->cacheCurrentConfig();
        $this->refreshApplication();

        $this->assertTrue($this->app->configurationIsCached(), 'the second application must have loaded the cache');

        $this->assertSame('legacy-guard', config('sp-api.auth.guard'));
        $this->assertTrue(config('sp-api.response.include_request_id'));
        $this->assertNotNull(config('sp-api.openapi.output'));
        $this->assertSame('legacy-guard', config('sp-laravel-api.auth.guard'), 'the legacy key still reads back the resolved values');
        $this->assertTrue(config('sp-laravel-api.response.include_request_id'));
        $this->assertArrayHasKey('tables', config('webhooks'), 'canonical namespaces are in the cache');
    }

    public function test_a_cached_config_is_not_remerged_with_later_defaults(): void
    {
        $this->cacheCurrentConfig();
        // The cache is the whole truth: a key removed from it is not refilled from the packaged file.
        $cached = require $this->cacheFile;
        unset($cached['sp-api']['openapi']);
        $cached['sp-laravel-api'] = $cached['sp-api'];
        file_put_contents($this->cacheFile, '<?php return ' . var_export($cached, true) . ';' . PHP_EOL);

        $this->refreshApplication();

        $this->assertTrue($this->app->configurationIsCached());
        $this->assertNull(config('sp-api.openapi.output'));
        $this->assertSame('legacy-guard', config('sp-api.auth.guard'));
    }

    public function test_the_package_still_serves_requests_from_a_cached_config(): void
    {
        $this->cacheCurrentConfig();
        $this->refreshApplication();

        $this->assertTrue($this->app->configurationIsCached());
        $this->get('/api-docs/openapi.json')->assertOk();
    }
}
