<?php

declare(strict_types=1);

namespace Sopheak\Core\Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Sopheak\Core\Tests\TestCase;
use Sopheak\Core\Utilities\SchemaRegistryUtils;

/**
 * A client `select` can leave `path` and `disk` out of an attachment row. The URL fields are then built from
 * the API view URL (it needs only the id) instead of a made-up storage path, and a disk that cannot build a
 * direct URL never fails the whole list.
 */
class AttachmentUrlMissingColumnsTest extends TestCase
{
    use RefreshDatabase;

    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);

        // The 'local' disk serves its files through the `storage.local` route, as in the reported app.
        $app['config']->set('filesystems.disks.local.serve', true);
    }

    protected function setUp(): void
    {
        parent::setUp();

        if (!Schema::hasTable('sp_attachments')) {
            Schema::create('sp_attachments', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->uuid('folder_id')->nullable();
                $table->string('title')->nullable();
                $table->text('caption')->nullable();
                $table->string('disk');
                $table->string('path');
                $table->string('filename');
                $table->string('mime_type');
                $table->unsignedBigInteger('size');
                $table->string('visibility');
                $table->timestamp('temp_timeout')->nullable();
                $table->timestamps();
            });
        }

        $config = require __DIR__ . '/../../config/sp-attachments.php';
        $tableConfig = $config['tables']['sp_attachments'];
        $tableConfig->isAuthRead = false;

        Config::set('record.tables', ['sp_attachments' => $tableConfig]);
        Config::set('attachments.protect_temp_public_via_download', false);
        SchemaRegistryUtils::refresh();
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function visibilityAndStrategy(): array
    {
        $cases = [];
        foreach (['private', 'public', 'temp_public'] as $visibility) {
            foreach (['auto', 'api', 'temporary', 'direct'] as $strategy) {
                $cases[$visibility . ' / ' . $strategy] = [$visibility, $strategy];
            }
        }

        return $cases;
    }

    #[DataProvider('visibilityAndStrategy')]
    public function test_a_select_without_path_and_disk_still_lists_with_view_urls(string $visibility, string $strategy): void
    {
        Config::set('attachments.url_strategy', $strategy);
        $id = $this->insertRow(['visibility' => $visibility]);

        $response = $this->getJson('/api/sp_attachments?select=id,title,visibility,created_at');

        $response->assertStatus(200);
        $this->assertSame($id, (string) $response->json('data.0.id'));
        $this->assertStringEndsWith('/' . $id . '/view', (string) $response->json('data.0.url'));
        $this->assertStringEndsWith('/' . $id . '/download', (string) $response->json('data.0.download_url'));
    }

    #[DataProvider('visibilityAndStrategy')]
    public function test_a_row_with_an_empty_path_does_not_break_the_list(string $visibility, string $strategy): void
    {
        Config::set('attachments.url_strategy', $strategy);
        $id = $this->insertRow(['visibility' => $visibility, 'path' => '']);

        $response = $this->getJson('/api/sp_attachments');

        $response->assertStatus(200);
        $this->assertStringEndsWith('/' . $id . '/view', (string) $response->json('data.0.url'));
    }

    public function test_one_bad_row_does_not_fail_the_other_rows(): void
    {
        Config::set('attachments.url_strategy', 'temporary');
        $this->insertRow(['visibility' => 'public', 'path' => '', 'filename' => 'a.txt']);
        $this->insertRow(['visibility' => 'private', 'filename' => 'b.txt']);

        $response = $this->getJson('/api/sp_attachments?select=id,visibility,filename');

        $response->assertStatus(200);
        $this->assertCount(2, $response->json('data'));
    }

    public function test_a_full_row_keeps_its_direct_url(): void
    {
        Config::set('attachments.url_strategy', 'auto');
        $this->insertRow(['visibility' => 'public', 'disk' => 'public', 'path' => 'attachments/public/pic.png']);

        $response = $this->getJson('/api/sp_attachments');

        $response->assertStatus(200);
        $this->assertStringContainsString('storage/attachments/public/pic.png', (string) $response->json('data.0.url'));
    }

    #[DataProvider('visibilityAndStrategy')]
    public function test_a_disk_that_cannot_build_a_direct_url_falls_back_to_the_view_url(string $visibility, string $strategy): void
    {
        if ('private' === $visibility || 'api' === $strategy) {
            $this->markTestSkipped('These combinations never ask the disk for a direct URL.');
        }

        $disk = Mockery::mock(FilesystemAdapter::class);
        $disk->shouldReceive('url')->andThrow(new RuntimeException('no url for this disk'));
        $disk->shouldReceive('temporaryUrl')->andThrow(new RuntimeException('no temporary url for this disk'));
        Storage::set('broken', $disk);

        Config::set('attachments.url_strategy', $strategy);
        $id = $this->insertRow(['visibility' => $visibility, 'disk' => 'broken', 'path' => 'x/y.png']);

        $response = $this->getJson('/api/sp_attachments');

        $response->assertStatus(200);
        $this->assertStringEndsWith('/' . $id . '/view', (string) $response->json('data.0.url'));
    }

    /**
     * @param array<string, mixed> $overrides
     */
    private function insertRow(array $overrides = []): string
    {
        $id = DB::table('sp_attachments')->insertGetId(array_merge([
            'disk' => 'local',
            'path' => 'attachments/file.png',
            'filename' => 'file.png',
            'mime_type' => 'image/png',
            'size' => 123,
            'visibility' => 'private',
            'created_at' => now(),
            'updated_at' => now(),
        ], $overrides));

        return (string) $id;
    }
}
