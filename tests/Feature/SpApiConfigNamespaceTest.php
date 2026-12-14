<?php

declare(strict_types=1);

namespace Sopheak\Core\Tests\Feature;

use Illuminate\Support\ServiceProvider;
use Illuminate\Config\Repository;
use Sopheak\Core\Config\ConfigNamespaceBridge;
use Sopheak\Core\Tests\TestCase;

/**
 * SPAPI-147: the package's own config namespace is `sp-api`. The old
 * `sp-laravel-api` namespace keeps working as a fallback.
 *
 * Precedence: package defaults < legacy `sp-laravel-api` values < `sp-api` values.
 */
class SpApiConfigNamespaceTest extends TestCase
{
    /** @test */
    public function the_package_defaults_are_merged_under_sp_api(): void
    {
        $this->assertSame('api', config('sp-api.auth.guard'));
        $this->assertNotNull(config('sp-api.openapi'));
        $this->assertTrue((bool) config('sp-api.response.include_request_id'));
    }

    /** @test */
    public function the_resolved_values_are_mirrored_onto_the_legacy_namespace(): void
    {
        $this->assertSame(config('sp-api'), config('sp-laravel-api'));
    }

    /** @test */
    public function the_packaged_config_file_is_named_sp_api(): void
    {
        $this->assertFileExists(__DIR__ . '/../../config/sp-api.php');
        $this->assertFileDoesNotExist(__DIR__ . '/../../config/sp-laravel-api.php');
    }

    /** @test */
    public function adopt_folds_legacy_values_into_sp_api_and_new_values_win(): void
    {
        $config = new Repository([
            'sp-laravel-api' => ['auth' => ['guard' => 'legacy'], 'openapi' => ['output' => 'legacy.json'], 'only_legacy' => true],
            'sp-api' => ['auth' => ['guard' => 'new']],
        ]);

        ConfigNamespaceBridge::adopt($config);

        $this->assertSame('new', $config->get('sp-api.auth.guard'));
        $this->assertSame('legacy.json', $config->get('sp-api.openapi.output'));
        $this->assertTrue($config->get('sp-api.only_legacy'));
    }

    /** @test */
    public function adopt_leaves_sp_api_alone_when_no_legacy_namespace_exists(): void
    {
        $config = new Repository(['sp-api' => ['auth' => ['guard' => 'new']]]);

        ConfigNamespaceBridge::adopt($config);

        $this->assertSame(['auth' => ['guard' => 'new']], $config->get('sp-api'));
    }

    /** @test */
    public function mirror_copies_sp_api_onto_the_legacy_namespace(): void
    {
        $config = new Repository(['sp-api' => ['auth' => ['guard' => 'new']]]);

        ConfigNamespaceBridge::mirror($config);

        $this->assertSame('new', $config->get('sp-laravel-api.auth.guard'));
    }

    /** @test */
    public function legacy_config_file_detection_only_looks_at_the_given_directory(): void
    {
        $dir = sys_get_temp_dir() . '/sp-api-legacy-' . uniqid();
        mkdir($dir);

        try {
            $this->assertFalse(ConfigNamespaceBridge::hasLegacyNamespaceFile($dir));
            file_put_contents($dir . '/sp-laravel-api.php', "<?php\nreturn [];\n");
            $this->assertTrue(ConfigNamespaceBridge::hasLegacyNamespaceFile($dir));
        } finally {
            @unlink($dir . '/sp-laravel-api.php');
            @rmdir($dir);
        }
    }

    /** @test */
    public function the_package_publishes_under_the_sp_api_tags_and_keeps_the_legacy_tags(): void
    {
        foreach (['config', 'migrations', 'agent'] as $suffix) {
            $new = ServiceProvider::pathsToPublish(null, 'sp-api-' . $suffix);
            $old = ServiceProvider::pathsToPublish(null, 'sp-laravel-api-' . $suffix);

            $this->assertNotEmpty($new, 'tag sp-api-' . $suffix);
            $this->assertSame($new, $old, 'legacy tag sp-laravel-api-' . $suffix . ' must publish the same files');
        }

        $this->assertContains(config_path('sp-api.php'), ServiceProvider::pathsToPublish(null, 'sp-api-config'));
    }
}
