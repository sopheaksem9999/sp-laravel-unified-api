<?php

declare(strict_types=1);

namespace Sopheak\Core\Tests\Feature;

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\File;
use Sopheak\Core\Tests\TestCase;

/**
 * SPAPI-152 (b): `vendor:publish --tag=sp-api-config` (the tag `sp-api:setup` guards) must not write
 * config/sp-api.php, or any sp-* file, over a still-present old-named config, because the sp-* file wins
 * every key both set and would silently shadow the host's customised file.
 */
class DirectConfigPublishGuardTest extends TestCase
{
    private string $configDir;

    private const string LEGACY = "<?php\n\nreturn ['auth' => ['guard' => 'portal']];\n";

    protected function setUp(): void
    {
        $this->configDir = sys_get_temp_dir() . '/sp_publish_guard_' . uniqid('', true);
        mkdir($this->configDir, 0o755, true);

        parent::setUp();

        // A real `php artisan` run re-routes Symfony's command events to Laravel's CommandStarting; the
        // kernel's call() used by artisan() in tests does not, so do what handle() does.
        $this->rerouteCommandEvents();
    }

    private function rerouteCommandEvents(): void
    {
        $kernel = $this->app->make(Kernel::class);
        $kernel->rerouteSymfonyCommandEvents();
        $kernel->setArtisan(null);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->configDir);

        parent::tearDown();
    }

    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);

        $app->useConfigPath($this->configDir);
    }

    /** @return list<string> */
    private function tags(): array
    {
        return ['sp-api-config', 'sp-laravel-api-config'];
    }

    public function test_publishing_the_config_tag_does_not_write_sp_api_php_over_the_legacy_file(): void
    {
        foreach ($this->tags() as $tag) {
            $this->refreshApplication();
            $this->rerouteCommandEvents();
            file_put_contents($this->configDir . '/sp-laravel-api.php', self::LEGACY);

            $this->artisan('vendor:publish', ['--tag' => $tag])
                ->expectsOutputToContain('NOT published')
                ->assertExitCode(0);

            $this->assertFileDoesNotExist($this->configDir . '/sp-api.php', $tag);
            $this->assertSame(self::LEGACY, file_get_contents($this->configDir . '/sp-laravel-api.php'));
            // The files nothing shadows are still published.
            $this->assertFileExists($this->configDir . '/sp-audit.php', $tag);
            File::cleanDirectory($this->configDir);
        }
    }

    public function test_an_old_named_record_config_blocks_publishing_sp_record_php(): void
    {
        file_put_contents($this->configDir . '/record.php', "<?php\n\nreturn ['api_prefix' => 'api/v9'];\n");

        $this->artisan('vendor:publish', ['--tag' => 'sp-api-config'])->expectsOutputToContain('config/sp-record.php')->assertExitCode(0);

        $this->assertFileDoesNotExist($this->configDir . '/sp-record.php');
        $this->assertFileExists($this->configDir . '/sp-api.php');
    }

    public function test_force_publishes_as_asked(): void
    {
        file_put_contents($this->configDir . '/sp-laravel-api.php', self::LEGACY);

        $this->artisan('vendor:publish', ['--tag' => 'sp-api-config', '--force' => true])->assertExitCode(0);

        $this->assertFileExists($this->configDir . '/sp-api.php');
    }

    public function test_nothing_changes_without_an_old_named_file(): void
    {
        $this->artisan('vendor:publish', ['--tag' => 'sp-api-config'])
            ->doesntExpectOutputToContain('NOT published')
            ->assertExitCode(0);

        $this->assertFileExists($this->configDir . '/sp-api.php');
        $this->assertFileExists($this->configDir . '/sp-record.php');
    }

    public function test_an_existing_sp_api_php_is_left_to_vendor_publish_own_overwrite_rule(): void
    {
        file_put_contents($this->configDir . '/sp-laravel-api.php', self::LEGACY);
        file_put_contents($this->configDir . '/sp-api.php', "<?php\n\nreturn [];\n");

        $this->artisan('vendor:publish', ['--tag' => 'sp-api-config'])->doesntExpectOutputToContain('NOT published')->assertExitCode(0);

        $this->assertSame("<?php\n\nreturn [];\n", file_get_contents($this->configDir . '/sp-api.php'));
    }

    public function test_validate_warns_when_both_package_config_spellings_exist(): void
    {
        file_put_contents($this->configDir . '/sp-laravel-api.php', self::LEGACY);
        file_put_contents($this->configDir . '/sp-api.php', "<?php\n\nreturn [];\n");

        $this->artisan('sp-api:validate')->expectsOutputToContain('both exist')->run();
        $this->countOutputExpectations();
    }
}
