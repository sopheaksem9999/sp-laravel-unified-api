<?php

declare(strict_types=1);

namespace Sopheak\Core\Tests\Feature;

use Illuminate\Auth\GenericUser;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Sopheak\Core\Enums\RecordColumnTypeEnum;
use Sopheak\Core\Http\Controllers\AttachmentUploadController;
use Sopheak\Core\Tests\TestCase;
use Sopheak\Core\Types\RecordColumnType;
use Sopheak\Core\Utilities\SchemaRegistryUtils;

/**
 * Characterization of the HTTP upload's `replace_old` (links of the record's collection are dropped, and the
 * attachments only they used, row and file), tenant scoped. Pins AttachmentAccessService::replaceOldLinks()
 * as the controller uses it.
 */
class AttachmentUploadReplaceOldHttpTest extends TestCase
{
    private const string TENANT_A = 'tenant-a';

    private const string TENANT_B = 'tenant-b';

    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);

        $app['config']->set('record.id_type', 'uuid');
        $tables = (require __DIR__ . '/../../config/sp-attachments.php')['tables'];
        foreach (['sp_attachments', 'sp_attachment_links'] as $name) {
            $tables[$name]->columns['tenant_id'] = new RecordColumnType(type: RecordColumnTypeEnum::STRING);
        }

        $app['config']->set('attachments.tables', $tables);
        $app['config']->set('attachments.enabled', true);
        $app['config']->set('record.enable_tenant_id', true);
    }

    protected function setUp(): void
    {
        parent::setUp();

        // The upload functions now need create:attachment (and delete:attachment for replace_old) themselves.
        config(['record.authorization' => fn (mixed $user, string $permission): bool => in_array($permission, ['create:attachment', 'delete:attachment'], true)]);
        auth('api')->setUser(new GenericUser(['id' => 7]));

        Storage::fake('local');
        Schema::dropIfExists('sp_attachments');
        Schema::dropIfExists('sp_attachment_links');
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
            $table->timestamps();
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
        SchemaRegistryUtils::refresh();
    }

    private function seedAttachment(string $id, string $tenant, string $recordId = '1', string $collection = 'avatar'): string
    {
        $path = 'attachments/private/' . $id . '.txt';
        Storage::disk('local')->put($path, 'content-' . $id);
        DB::table('sp_attachments')->insert(['id' => $id, 'tenant_id' => $tenant, 'disk' => 'local', 'path' => $path, 'filename' => 'old.txt', 'mime_type' => 'text/plain', 'size' => 5, 'visibility' => 'private', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('sp_attachment_links')->insert(['tenant_id' => $tenant, 'attachment_id' => $id, 'record_type' => 'users', 'record_id' => $recordId, 'collection_name' => $collection]);

        return $path;
    }

    /**
     * @return array<string, mixed>
     */
    private function upload(string $tenant): array
    {
        $request = Request::create('/attachments/upload', 'POST', [
            'record_type' => 'users',
            'record_id' => '1',
            'collection_name' => 'avatar',
            'replace_old' => true,
            'visibility' => 'private',
        ], [], ['file' => UploadedFile::fake()->create('new.txt', 1, 'text/plain')]);
        $request->attributes->set('resolved_tenant_id', $tenant);

        $response = (new AttachmentUploadController())->upload($request);
        $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());

        return (array) $response->getData(true);
    }

    /**
     * @param array<string, mixed> $body
     */
    private function newId(array $body): string
    {
        $data = $body['data'] ?? [];
        $this->assertNotEmpty($data['id'] ?? null, json_encode($body));

        return (string) $data['id'];
    }

    public function test_replace_old_removes_the_old_file_row_and_link_and_adds_the_new_link(): void
    {
        $oldId = '11111111-1111-4111-8111-111111111111';
        $oldPath = $this->seedAttachment($oldId, self::TENANT_A);

        $newId = $this->newId($this->upload(self::TENANT_A));

        $this->assertFalse(Storage::disk('local')->exists($oldPath));
        $this->assertSame(0, DB::table('sp_attachments')->where('id', $oldId)->count());
        $this->assertSame(0, DB::table('sp_attachment_links')->where('attachment_id', $oldId)->count());
        $this->assertSame(1, DB::table('sp_attachments')->where('id', $newId)->count());
        $this->assertSame(1, DB::table('sp_attachment_links')->where(['attachment_id' => $newId, 'record_type' => 'users', 'record_id' => '1', 'collection_name' => 'avatar', 'tenant_id' => self::TENANT_A])->count());
    }

    public function test_replace_old_never_touches_another_tenants_link_row_or_file(): void
    {
        $idB = '22222222-2222-4222-8222-222222222222';
        $pathB = $this->seedAttachment($idB, self::TENANT_B);

        $newId = $this->newId($this->upload(self::TENANT_A));

        $this->assertTrue(Storage::disk('local')->exists($pathB));
        $this->assertSame(1, DB::table('sp_attachments')->where('id', $idB)->count());
        $this->assertSame(1, DB::table('sp_attachment_links')->where(['attachment_id' => $idB, 'tenant_id' => self::TENANT_B])->count());
        $this->assertSame(1, DB::table('sp_attachment_links')->where('attachment_id', $newId)->count());
    }

    public function test_replace_old_keeps_an_attachment_that_another_link_still_uses(): void
    {
        $oldId = '33333333-3333-4333-8333-333333333333';
        $oldPath = $this->seedAttachment($oldId, self::TENANT_A);
        DB::table('sp_attachment_links')->insert(['tenant_id' => self::TENANT_A, 'attachment_id' => $oldId, 'record_type' => 'users', 'record_id' => '2', 'collection_name' => 'avatar']);

        $this->upload(self::TENANT_A);

        $this->assertTrue(Storage::disk('local')->exists($oldPath));
        $this->assertSame(1, DB::table('sp_attachments')->where('id', $oldId)->count());
        $this->assertSame(0, DB::table('sp_attachment_links')->where(['attachment_id' => $oldId, 'record_id' => '1'])->count());
        $this->assertSame(1, DB::table('sp_attachment_links')->where(['attachment_id' => $oldId, 'record_id' => '2'])->count());
    }
}
