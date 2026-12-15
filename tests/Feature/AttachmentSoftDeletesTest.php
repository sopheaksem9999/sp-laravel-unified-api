<?php

declare(strict_types=1);

namespace Sopheak\Core\Tests\Feature;

use Illuminate\Auth\GenericUser;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Sopheak\Core\Enums\RecordColumnTypeEnum;
use Sopheak\Core\Services\AttachmentAccessService;
use Sopheak\Core\Services\AttachmentPreviewUrlService;
use Sopheak\Core\Services\RecordConfigService;
use Sopheak\Core\Tests\TestCase;
use Sopheak\Core\Types\RecordColumnType;
use Sopheak\Core\Utilities\SchemaRegistryUtils;

/**
 * SPAPI-172: with a deleted_at column on the attachment tables, trashed rows are hidden from every active
 * read, trashing keeps the stored file, and internal permanent removals leave no tombstone.
 */
class AttachmentSoftDeletesTest extends TestCase
{
    private const string TENANT_A = 'tenant-a';

    private const string TENANT_B = 'tenant-b';

    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);

        $app['config']->set('record.id_type', 'uuid');
        $tables = (require __DIR__ . '/../../config/sp-attachments.php')['tables'];
        foreach (['sp_attachments', 'sp_attachment_links', 'sp_attachment_folders'] as $name) {
            $tables[$name]->columns['tenant_id'] = new RecordColumnType(type: RecordColumnTypeEnum::STRING);
        }

        $app['config']->set('attachments.tables', $tables);
        $app['config']->set('attachments.enabled', true);
        $app['config']->set('record.enable_tenant_id', true);
    }

    protected function setUp(): void
    {
        parent::setUp();

        Schema::dropIfExists('sp_attachments');
        Schema::dropIfExists('sp_attachment_links');
        Schema::dropIfExists('sp_attachment_folders');
        Schema::create('sp_attachments', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('tenant_id')->nullable();
            $table->string('folder_id')->nullable();
            $table->string('title')->nullable();
            $table->text('caption')->nullable();
            $table->string('disk');
            $table->string('path');
            $table->string('filename');
            $table->string('mime_type');
            $table->unsignedBigInteger('size');
            $table->string('visibility')->default('private');
            $table->timestamp('temp_timeout')->nullable();
            $table->string('created_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('sp_attachment_links', function (Blueprint $table): void {
            $table->id();
            $table->string('tenant_id')->nullable();
            $table->string('attachment_id');
            $table->string('record_id');
            $table->string('record_type');
            $table->string('collection_name')->nullable();
            $table->timestamps();
        });
        Schema::create('sp_attachment_folders', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('tenant_id')->nullable();
            $table->string('name');
            $table->string('parent_id')->nullable();
            $table->string('scope')->default('internal');
            $table->string('visibility')->default('private');
            $table->string('owner_type')->nullable();
            $table->string('owner_id')->nullable();
            $table->text('metadata')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        SchemaRegistryUtils::refresh();

        config(['record.authorization' => fn (): bool => true]);
        auth('api')->setUser(new GenericUser(['id' => 7]));
        Storage::fake('local');
        config(['attachments.preview_url_enabled' => true]);
    }

    private function seedAttachment(string $tenant, string $filename = 'a.txt', bool $trashed = false): string
    {
        $id = (string) Str::uuid();
        $path = 'attachments/private/' . $id;
        Storage::disk('local')->put($path, 'file-bytes');
        DB::table('sp_attachments')->insert([
            'id' => $id, 'tenant_id' => $tenant, 'title' => $filename, 'disk' => 'local', 'path' => $path,
            'filename' => $filename, 'mime_type' => 'text/plain', 'size' => 10, 'visibility' => 'private',
            'created_at' => '2026-01-01 10:00:00', 'updated_at' => '2026-01-01 10:00:00',
            'deleted_at' => $trashed ? '2026-02-01 10:00:00' : null,
        ]);
        DB::table('sp_attachment_links')->insert([
            'tenant_id' => $tenant, 'attachment_id' => $id, 'record_type' => 'users', 'record_id' => '1', 'collection_name' => 'docs',
        ]);

        return $id;
    }

    private function fnUri(string $suffix): string
    {
        $rpc = RecordConfigService::rpcPrefix();

        return '/' . RecordConfigService::apiPrefix() . '/sp_attachments/' . ('' !== $rpc ? $rpc . '/' : '') . $suffix;
    }

    /**
     * @return array<string, string>
     */
    private function tenant(string $tenant = self::TENANT_A): array
    {
        return ['X-Tenant-ID' => $tenant];
    }

    public function test_trashed_attachment_is_hidden_from_view_download_and_preview(): void
    {
        $id = $this->seedAttachment(self::TENANT_A);
        $this->get($this->fnUri($id . '/view'), $this->tenant())->assertOk();

        $row = (array) DB::table('sp_attachments')->where('id', $id)->first();
        $signedUrl = app(AttachmentPreviewUrlService::class)->signedUrl($row);
        DB::table('sp_attachments')->where('id', $id)->update(['deleted_at' => now()]);

        $this->get($this->fnUri($id . '/view'), $this->tenant())->assertNotFound();
        $this->get($this->fnUri($id . '/download'), $this->tenant())->assertNotFound();
        $this->get($signedUrl, $this->tenant())->assertNotFound();
        Storage::disk('local')->assertExists($row['path']);
    }

    public function test_trashed_attachment_is_hidden_from_list_and_record_links(): void
    {
        $live = $this->seedAttachment(self::TENANT_A, 'live.txt');
        $trashed = $this->seedAttachment(self::TENANT_A, 'trashed.txt', true);

        $ids = array_column($this->getJson('/api/sp_attachments', $this->tenant())->assertOk()->json('data'), 'id');
        $this->assertSame([$live], $ids);

        $links = $this->getJson($this->fnUri('record/users/1'), $this->tenant())->assertOk()->json('data');
        $this->assertCount(1, $links);
        $this->assertSame($live, $links[0]['attachment_id']);
        $this->assertNotNull($links[0]['attachment']);
        $this->assertStringNotContainsString($trashed, (string) json_encode($links));
    }

    public function test_link_to_trashed_attachment_is_not_found(): void
    {
        $trashed = $this->seedAttachment(self::TENANT_A, 'trashed.txt', true);

        $this->postJson($this->fnUri('record/users/2'), ['attachment_id' => $trashed], $this->tenant())->assertNotFound();
        $this->postJson($this->fnUri('record/users/2'), ['attachment_ids' => [$trashed]], $this->tenant())->assertNotFound();
    }

    public function test_trashed_folder_is_hidden(): void
    {
        $live = (string) Str::uuid();
        $trashed = (string) Str::uuid();
        foreach ([[$live, null], [$trashed, '2026-02-01 10:00:00']] as [$id, $deletedAt]) {
            DB::table('sp_attachment_folders')->insert([
                'id' => $id, 'tenant_id' => self::TENANT_A, 'name' => 'f-' . $id, 'created_at' => '2026-01-01 10:00:00',
                'updated_at' => '2026-01-01 10:00:00', 'deleted_at' => $deletedAt,
            ]);
        }

        $ids = array_column($this->getJson($this->fnUri('folders'), $this->tenant())->assertOk()->json('data'), 'id');
        $this->assertSame([$live], $ids);
    }

    public function test_cross_tenant_stays_not_found(): void
    {
        $id = $this->seedAttachment(self::TENANT_A);

        $this->get($this->fnUri($id . '/view'), $this->tenant(self::TENANT_B))->assertNotFound();
    }

    public function test_trashing_keeps_the_file_and_restore_brings_the_attachment_back(): void
    {
        $id = $this->seedAttachment(self::TENANT_A);
        $path = (string) DB::table('sp_attachments')->where('id', $id)->value('path');

        $this->deleteJson('/api/sp_attachments/' . $id, [], $this->tenant())->assertOk();

        $this->assertNotNull(DB::table('sp_attachments')->where('id', $id)->value('deleted_at'));
        Storage::disk('local')->assertExists($path);
        $this->get($this->fnUri($id . '/view'), $this->tenant())->assertNotFound();

        $this->postJson('/api/sp_attachments/' . $id . '/restore', [], $this->tenant())->assertOk();

        $this->get($this->fnUri($id . '/view'), $this->tenant())->assertOk();
        Storage::disk('local')->assertExists($path);
    }

    public function test_force_delete_removes_the_file(): void
    {
        $id = $this->seedAttachment(self::TENANT_A);
        $path = (string) DB::table('sp_attachments')->where('id', $id)->value('path');

        $this->deleteJson('/api/sp_attachments/' . $id . '?force=true', [], $this->tenant())->assertOk();

        $this->assertDatabaseMissing('sp_attachments', ['id' => $id]);
        Storage::disk('local')->assertMissing($path);
    }

    public function test_replace_old_purges_the_row_without_a_tombstone(): void
    {
        $id = $this->seedAttachment(self::TENANT_A);

        $files = app(AttachmentAccessService::class)->replaceOldLinks('users', '1', 'docs', self::TENANT_A);

        $this->assertCount(1, $files);
        $this->assertDatabaseMissing('sp_attachments', ['id' => $id]);
    }

    public function test_table_without_deleted_at_still_hard_deletes_and_removes_the_file(): void
    {
        Schema::table('sp_attachments', function (Blueprint $table): void {
            $table->dropSoftDeletes();
        });
        SchemaRegistryUtils::refresh();
        $id = (string) Str::uuid();
        Storage::disk('local')->put('attachments/private/' . $id, 'x');
        DB::table('sp_attachments')->insert([
            'id' => $id, 'tenant_id' => self::TENANT_A, 'disk' => 'local', 'path' => 'attachments/private/' . $id,
            'filename' => 'a.txt', 'mime_type' => 'text/plain', 'size' => 1, 'visibility' => 'private',
            'created_at' => '2026-01-01 10:00:00', 'updated_at' => '2026-01-01 10:00:00',
        ]);

        $this->deleteJson('/api/sp_attachments/' . $id, [], $this->tenant())->assertOk();

        $this->assertDatabaseMissing('sp_attachments', ['id' => $id]);
        Storage::disk('local')->assertMissing('attachments/private/' . $id);
    }
}
