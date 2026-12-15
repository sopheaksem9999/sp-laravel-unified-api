<?php

declare(strict_types=1);

namespace Sopheak\Core\Tests\Feature;

use Illuminate\Testing\TestResponse;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use DateTimeInterface;
use Illuminate\Auth\GenericUser;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Mockery;
use Sopheak\Core\Contracts\Attachment\AttachmentMultipartDriver;
use Sopheak\Core\Services\AttachmentPreviewUrlService;
use Sopheak\Core\Services\RecordConfigService;
use Sopheak\Core\Enums\RecordColumnTypeEnum;
use Sopheak\Core\Tests\TestCase;
use Sopheak\Core\Types\RecordColumnType;
use Sopheak\Core\Utilities\SchemaRegistryUtils;

/**
 * Attachment HTTP functions have no `pmsName`, so the controller applies the generic endpoints' decision
 * itself. `view` and `download` need `view:attachment` before any lookup or storage access.
 */
class AttachmentEndpointPermissionTest extends TestCase
{
    private const string TENANT_A = 'tenant-a';

    private const string TENANT_B = 'tenant-b';

    /** @var list<string> */
    private array $granted = ['view:attachment'];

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
        $app['config']->set('attachments.direct_upload.enabled', true);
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
        });
        SchemaRegistryUtils::refresh();

        $this->granted = ['view:attachment'];
        config(['record.authorization' => fn (mixed $user, string $permission): bool => in_array($permission, $this->granted, true)]);
        auth('api')->setUser(new GenericUser(['id' => 7]));
        Storage::fake('local');
        config(['attachments.preview_url_enabled' => true]);
    }

    private function seedAttachment(string $tenant, string $filename, string $bytes = 'secret-bytes'): string
    {
        $id = (string) Str::uuid();
        $path = 'attachments/private/' . $id;
        Storage::disk('local')->put($path, $bytes);
        DB::table('sp_attachments')->insert([
            'id' => $id, 'tenant_id' => $tenant, 'title' => $filename, 'disk' => 'local', 'path' => $path,
            'filename' => $filename, 'mime_type' => 'text/plain', 'size' => strlen($bytes), 'visibility' => 'private',
            'created_by' => '999',
            'created_at' => '2026-01-01 10:00:00', 'updated_at' => '2026-01-01 10:00:00',
        ]);

        return $id;
    }

    private function fnUri(string $id, string $function): string
    {
        $rpc = RecordConfigService::rpcPrefix();

        return '/' . RecordConfigService::apiPrefix() . '/sp_attachments/' . ('' !== $rpc ? $rpc . '/' : '') . $id . '/' . $function;
    }

    /**
     * @return array<string, string>
     */
    private function tenantHeader(string $tenant): array
    {
        return ['X-Tenant-ID' => $tenant];
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    private function withoutRequestId(array $body): array
    {
        unset($body['meta']['request_id']);

        return $body;
    }

    /**
     * Swap the disk for a spy so a refusal can be proven to touch no storage.
     */
    private function spyDisk(): MockInterface
    {
        $spy = Mockery::spy(FilesystemAdapter::class);
        Storage::set('local', $spy);

        return $spy;
    }

    /**
     * @return array<string, array{string}>
     */
    public static function serveFunctions(): array
    {
        return ['view' => ['view'], 'download' => ['download']];
    }

    #[DataProvider('serveFunctions')]
    public function test_file_serving_refused_without_view_attachment(string $function): void
    {
        $id = $this->seedAttachment(self::TENANT_A, 'secret.txt');
        $this->granted = [];

        $response = $this->get($this->fnUri($id, $function), $this->tenantHeader(self::TENANT_A));

        $this->assertSame(403, $response->getStatusCode(), (string) $response->getContent());

        // Same status and body as the generic list refusal for the same user.
        $generic = $this->getJson('/api/sp_attachments', $this->tenantHeader(self::TENANT_A));
        $this->assertSame($generic->getStatusCode(), $response->getStatusCode());
        $this->assertSame($this->withoutRequestId($generic->json()), $this->withoutRequestId($response->json()));
        $this->assertStringNotContainsString('secret-bytes', (string) $response->getContent());
        $this->assertStringNotContainsString('secret.txt', (string) $response->getContent());
    }

    #[DataProvider('serveFunctions')]
    public function test_refusal_reads_no_file_and_runs_no_query(string $function): void
    {
        $id = $this->seedAttachment(self::TENANT_A, 'secret.txt');
        $this->granted = [];
        $spy = $this->spyDisk();
        $queries = [];
        DB::listen(function ($query) use (&$queries): void {
            $queries[] = $query->sql;
        });

        $this->get($this->fnUri($id, $function), $this->tenantHeader(self::TENANT_A))->assertStatus(403);

        foreach (['exists', 'response', 'download', 'get', 'readStream', 'path'] as $method) {
            $spy->shouldNotHaveReceived($method);
        }

        $this->assertSame([], array_filter($queries, fn (string $sql): bool => str_contains($sql, 'sp_attachment') && !str_starts_with($sql, 'PRAGMA')), 'no attachment query before the guard');
    }

    #[DataProvider('serveFunctions')]
    public function test_file_serving_allowed_with_view_attachment(string $function): void
    {
        $id = $this->seedAttachment(self::TENANT_A, 'visible.txt', 'visible-bytes');

        $response = $this->get($this->fnUri($id, $function), $this->tenantHeader(self::TENANT_A));

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        $this->assertSame('visible-bytes', $response->streamedContent());
    }

    #[DataProvider('serveFunctions')]
    public function test_file_serving_still_tenant_scoped(string $function): void
    {
        $id = $this->seedAttachment(self::TENANT_B, 'theirs.txt', 'theirs-bytes');

        $response = $this->get($this->fnUri($id, $function), $this->tenantHeader(self::TENANT_A));

        $this->assertSame(404, $response->getStatusCode(), (string) $response->getContent());
        $this->assertStringNotContainsString('theirs-bytes', (string) $response->getContent());
    }

    public function test_other_attachment_permissions_do_not_grant_file_access(): void
    {
        $id = $this->seedAttachment(self::TENANT_A, 'secret.txt');
        $this->granted = ['create:attachment', 'delete:attachment', 'update:attachment'];

        $this->get($this->fnUri($id, 'download'), $this->tenantHeader(self::TENANT_A))->assertStatus(403);
    }

    public function test_preview_still_public_with_valid_signature(): void
    {
        $id = $this->seedAttachment(self::TENANT_A, 'shared.txt', 'preview-bytes');
        $row = (array) DB::table('sp_attachments')->where('id', $id)->first();
        $signedUrl = app(AttachmentPreviewUrlService::class)->signedUrl($row);
        auth('api')->forgetUser();
        $this->granted = [];

        $response = $this->get($signedUrl, $this->tenantHeader(self::TENANT_A));

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        $this->assertSame('preview-bytes', $response->streamedContent());
    }

    #[DataProvider('serveFunctions')]
    public function test_view_and_download_unauthenticated_is_401(string $function): void
    {
        $id = $this->seedAttachment(self::TENANT_A, 'secret.txt');
        auth('api')->forgetUser();

        $response = $this->get($this->fnUri($id, $function), $this->tenantHeader(self::TENANT_A));

        $this->assertSame(401, $response->getStatusCode(), (string) $response->getContent());
        $this->assertStringNotContainsString('secret-bytes', (string) $response->getContent());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function uploadFamilyFunctions(): array
    {
        return [
            'upload' => ['upload'],
            'clone-temp' => ['clone-temp'],
            'create-upload-url' => ['create-upload-url'],
            'complete-upload' => ['complete-upload'],
            'create-multipart-upload' => ['create-multipart-upload'],
            'sign-multipart-part' => ['sign-multipart-part'],
            'abort-multipart-upload' => ['abort-multipart-upload'],
            'complete-multipart-upload' => ['complete-multipart-upload'],
        ];
    }

    private function collectionUri(string $function): string
    {
        $rpc = RecordConfigService::rpcPrefix();

        return '/' . RecordConfigService::apiPrefix() . '/sp_attachments/' . ('' !== $rpc ? $rpc . '/' : '') . $function;
    }

    /**
     * Minimal payload per function. A refused call never reads it; it just has to look like a real request.
     *
     * @return array<string, mixed>
     */
    private function uploadPayload(string $function): array
    {
        $record = ['record_type' => 'users', 'record_id' => '1', 'collection_name' => 'docs'];

        return match ($function) {
            'upload' => ['file' => UploadedFile::fake()->create('new.txt', 1, 'text/plain'), 'visibility' => 'private'] + $record,
            'clone-temp' => ['attachment_id' => 'any'] + $record,
            'create-upload-url' => ['filename' => 'a.txt', 'content_type' => 'text/plain'],
            'complete-upload' => ['key' => 'attachments/private/x.txt', 'upload_token' => 't', 'expires_at' => 4102444800],
            default => ['key' => 'attachments/private/x.txt', 'upload_id' => 'u', 'part_number' => 1, 'upload_token' => 't', 'expires_at' => 4102444800],
        };
    }

    /**
     * @return array{int, int, list<string>}
     */
    private function stateSnapshot(): array
    {
        return [
            DB::table('sp_attachments')->count(),
            DB::table('sp_attachment_links')->count(),
            Storage::disk('local')->allFiles(),
        ];
    }

    #[DataProvider('uploadFamilyFunctions')]
    public function test_upload_family_refused_without_create_attachment(string $function): void
    {
        $this->seedAttachment(self::TENANT_A, 'existing.txt');
        $this->granted = [];
        $before = $this->stateSnapshot();
        $spy = $this->spyDisk();

        $response = $this->post($this->collectionUri($function), $this->uploadPayload($function), $this->tenantHeader(self::TENANT_A) + ['Accept' => 'application/json']);

        $this->assertSame(403, $response->getStatusCode(), (string) $response->getContent());
        $generic = $this->getJson('/api/sp_attachments', $this->tenantHeader(self::TENANT_A));
        $this->assertSame($this->withoutRequestId($generic->json()), $this->withoutRequestId($response->json()), 'same refusal envelope as the generic endpoints');
        foreach (['put', 'putFile', 'putFileAs', 'writeStream', 'copy', 'move', 'delete', 'exists', 'get', 'size', 'mimeType', 'temporaryUploadUrl'] as $method) {
            $spy->shouldNotHaveReceived($method);
        }

        $this->assertSame($before[0], DB::table('sp_attachments')->count(), 'no attachment row created');
        $this->assertSame($before[1], DB::table('sp_attachment_links')->count(), 'links untouched');
    }

    #[DataProvider('uploadFamilyFunctions')]
    public function test_upload_family_refused_with_only_view_attachment(string $function): void
    {
        $this->granted = ['view:attachment', 'update:attachment'];

        $response = $this->post($this->collectionUri($function), $this->uploadPayload($function), $this->tenantHeader(self::TENANT_A) + ['Accept' => 'application/json']);

        $this->assertSame(403, $response->getStatusCode(), (string) $response->getContent());
        $this->assertSame(0, DB::table('sp_attachments')->count());
    }

    #[DataProvider('uploadFamilyFunctions')]
    public function test_upload_family_unauthenticated_is_401(string $function): void
    {
        auth('api')->forgetUser();

        $response = $this->post($this->collectionUri($function), $this->uploadPayload($function), $this->tenantHeader(self::TENANT_A) + ['Accept' => 'application/json']);

        $this->assertSame(401, $response->getStatusCode(), (string) $response->getContent());
    }

    public function test_upload_allowed_with_create_attachment(): void
    {
        $this->granted = ['create:attachment'];

        $response = $this->post($this->collectionUri('upload'), $this->uploadPayload('upload'), $this->tenantHeader(self::TENANT_A) + ['Accept' => 'application/json']);

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        $this->assertSame(1, DB::table('sp_attachments')->count());
        $this->assertSame(1, DB::table('sp_attachment_links')->count());
    }

    public function test_create_upload_url_and_complete_upload_allowed_with_create_attachment(): void
    {
        config(['attachments.disk_private' => 'local']);
        $this->granted = ['create:attachment'];
        $headers = $this->tenantHeader(self::TENANT_A) + ['Accept' => 'application/json'];

        $issued = $this->post($this->collectionUri('create-upload-url'), ['filename' => 'a.txt', 'content_type' => 'text/plain'], $headers);
        $this->assertSame(200, $issued->getStatusCode(), (string) $issued->getContent());

        $data = (array) $issued->json('data');
        $completed = $this->post($this->collectionUri('complete-upload'), [
            'key' => $data['key'],
            'upload_token' => $data['upload_token'],
            'expires_at' => $data['expires_at'],
            'visibility' => 'private',
            'file' => UploadedFile::fake()->create('a.txt', 1, 'text/plain'),
        ], $headers);

        $this->assertSame(200, $completed->getStatusCode(), (string) $completed->getContent());
        $this->assertSame(1, DB::table('sp_attachments')->count());
    }

    public function test_upload_replace_old_requires_delete_attachment(): void
    {
        $oldId = $this->seedAttachment(self::TENANT_A, 'old.txt');
        DB::table('sp_attachment_links')->insert(['tenant_id' => self::TENANT_A, 'attachment_id' => $oldId, 'record_type' => 'users', 'record_id' => '1', 'collection_name' => 'docs']);
        $headers = $this->tenantHeader(self::TENANT_A) + ['Accept' => 'application/json'];
        $payload = ['replace_old' => 'true'] + $this->uploadPayload('upload');

        $this->granted = ['create:attachment'];
        $before = $this->stateSnapshot();
        $refused = $this->post($this->collectionUri('upload'), $payload, $headers);

        $this->assertSame(403, $refused->getStatusCode(), (string) $refused->getContent());
        $this->assertSame($before, $this->stateSnapshot(), 'nothing stored, deleted or linked');
        $this->assertTrue(DB::table('sp_attachment_links')->where('attachment_id', $oldId)->exists());

        $this->granted = ['create:attachment', 'delete:attachment'];
        $allowed = $this->post($this->collectionUri('upload'), ['replace_old' => 'true'] + $this->uploadPayload('upload'), $headers);

        $this->assertSame(200, $allowed->getStatusCode(), (string) $allowed->getContent());
        $this->assertFalse(DB::table('sp_attachment_links')->where('attachment_id', $oldId)->exists());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function replaceOldFunctions(): array
    {
        return [
            'upload' => ['upload'],
            'clone-temp' => ['clone-temp'],
            'complete-upload' => ['complete-upload'],
            'complete-multipart-upload' => ['complete-multipart-upload'],
        ];
    }

    #[DataProvider('replaceOldFunctions')]
    public function test_every_replace_old_function_requires_delete_attachment(string $function): void
    {
        $oldId = $this->seedAttachment(self::TENANT_A, 'old.txt');
        DB::table('sp_attachment_links')->insert(['tenant_id' => self::TENANT_A, 'attachment_id' => $oldId, 'record_type' => 'users', 'record_id' => '1', 'collection_name' => 'docs']);
        $this->granted = ['create:attachment'];
        $before = $this->stateSnapshot();

        $response = $this->post($this->collectionUri($function), ['replace_old' => 'true'] + $this->uploadPayload($function), $this->tenantHeader(self::TENANT_A) + ['Accept' => 'application/json']);

        $this->assertSame(403, $response->getStatusCode(), (string) $response->getContent());
        $this->assertSame($before, $this->stateSnapshot(), 'nothing stored, deleted or linked');
    }

    #[DataProvider('uploadFamilyFunctions')]
    public function test_guard_runs_before_validation_and_storage(string $function): void
    {
        $this->granted = [];
        $spy = $this->spyDisk();

        // An empty payload would fail validation (422) if the guard ran after it.
        $response = $this->post($this->collectionUri($function), [], $this->tenantHeader(self::TENANT_A) + ['Accept' => 'application/json']);

        $this->assertSame(403, $response->getStatusCode(), (string) $response->getContent());
        foreach (['put', 'putFile', 'putFileAs', 'writeStream', 'copy', 'move', 'delete', 'exists', 'get'] as $method) {
            $spy->shouldNotHaveReceived($method);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function headersWithJson(): array
    {
        return $this->tenantHeader(self::TENANT_A) + ['Accept' => 'application/json'];
    }

    /**
     * @return array<string, mixed>
     */
    private function startMultipart(): array
    {
        $this->app->bind(AttachmentMultipartDriver::class, PermissionTestMultipartDriver::class);
        $created = $this->post($this->collectionUri('create-multipart-upload'), ['filename' => 'movie.mp4', 'visibility' => 'private'], $this->headersWithJson());
        $this->assertSame(200, $created->getStatusCode(), (string) $created->getContent());

        return (array) $created->json('data');
    }

    public function test_multipart_functions_allowed_with_create_attachment(): void
    {
        $this->granted = ['create:attachment'];
        $created = $this->startMultipart();
        $common = ['key' => $created['key'], 'upload_id' => $created['upload_id'], 'visibility' => 'private', 'upload_token' => $created['upload_token'], 'expires_at' => $created['expires_at']];

        $sign = $this->post($this->collectionUri('sign-multipart-part'), $common + ['part_number' => 1], $this->headersWithJson());
        $this->assertSame(200, $sign->getStatusCode(), (string) $sign->getContent());

        $abort = $this->post($this->collectionUri('abort-multipart-upload'), $common, $this->headersWithJson());
        $this->assertSame(200, $abort->getStatusCode(), (string) $abort->getContent());

        $complete = $this->post($this->collectionUri('complete-multipart-upload'), $common + ['parts' => [['part_number' => 1, 'etag' => '"e"']]], $this->headersWithJson());
        $this->assertSame(200, $complete->getStatusCode(), (string) $complete->getContent());
        $this->assertSame(1, DB::table('sp_attachments')->count());
    }

    #[DataProvider('replaceOldFunctions')]
    public function test_replace_old_succeeds_with_create_and_delete_attachment(string $function): void
    {
        $oldId = $this->seedAttachment(self::TENANT_A, 'old.txt');
        DB::table('sp_attachment_links')->insert(['tenant_id' => self::TENANT_A, 'attachment_id' => $oldId, 'record_type' => 'users', 'record_id' => '1', 'collection_name' => 'docs']);
        $this->granted = ['create:attachment', 'delete:attachment'];
        $record = ['record_type' => 'users', 'record_id' => '1', 'collection_name' => 'docs', 'replace_old' => 'true'];

        $payload = match ($function) {
            'upload' => $this->uploadPayload('upload') + $record,
            'clone-temp' => ['attachment_id' => $this->seedAttachment(self::TENANT_A, 'source.txt'), 'visibility' => 'private'] + $record,
            'complete-upload' => $this->issuedUploadPayload() + $record,
            default => $this->issuedMultipartPayload() + $record,
        };

        $response = $this->post($this->collectionUri($function), $payload, $this->headersWithJson());

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        $this->assertFalse(DB::table('sp_attachment_links')->where('attachment_id', $oldId)->exists(), 'old link replaced');
        $this->assertSame(1, DB::table('sp_attachment_links')->count(), 'only the new link remains');
    }

    /**
     * @return array<string, mixed>
     */
    private function issuedUploadPayload(): array
    {
        $issued = $this->post($this->collectionUri('create-upload-url'), ['filename' => 'a.txt', 'content_type' => 'text/plain'], $this->headersWithJson());
        $this->assertSame(200, $issued->getStatusCode(), (string) $issued->getContent());
        $data = (array) $issued->json('data');

        return ['key' => $data['key'], 'upload_token' => $data['upload_token'], 'expires_at' => $data['expires_at'], 'visibility' => 'private', 'file' => UploadedFile::fake()->create('a.txt', 1, 'text/plain')];
    }

    /**
     * @return array<string, mixed>
     */
    private function issuedMultipartPayload(): array
    {
        $created = $this->startMultipart();

        return ['key' => $created['key'], 'upload_id' => $created['upload_id'], 'visibility' => 'private', 'upload_token' => $created['upload_token'], 'expires_at' => $created['expires_at'], 'parts' => [['part_number' => 1, 'etag' => '"e"']]];
    }

    /**
     * Folder and link functions: case => [permission the generic endpoint needs].
     *
     * @return array<string, array{string, string}>
     */
    public static function folderAndLinkCases(): array
    {
        return [
            'list folders' => ['list-folders', 'view:attachment'],
            'create folder' => ['create-folder', 'create:attachment'],
            'update folder' => ['update-folder', 'update:attachment'],
            'delete folder' => ['delete-folder', 'delete:attachment'],
            'link' => ['link', 'create:attachment'],
            'unlink' => ['unlink', 'delete:attachment'],
        ];
    }

    private function foldersAndLinks(): string
    {
        return json_encode([DB::table('sp_attachment_folders')->get(), DB::table('sp_attachment_links')->get()], JSON_THROW_ON_ERROR);
    }

    private function seedFolder(string $tenant, string $name = 'Docs'): string
    {
        $id = (string) Str::uuid();
        DB::table('sp_attachment_folders')->insert(['id' => $id, 'tenant_id' => $tenant, 'name' => $name, 'scope' => 'internal', 'visibility' => 'private', 'created_at' => '2026-01-01 10:00:00', 'updated_at' => '2026-01-01 10:00:00']);

        return $id;
    }

    private function seedLink(string $tenant, string $attachmentId): void
    {
        DB::table('sp_attachment_links')->insert(['tenant_id' => $tenant, 'attachment_id' => $attachmentId, 'record_type' => 'users', 'record_id' => '1', 'collection_name' => 'docs']);
    }

    /**
     * @param array<string, mixed> $body overrides the default valid payload when not null
     */
    private function callFolderOrLink(string $case, string $folderId, string $attachmentId, string $tenant = self::TENANT_A, ?array $body = null): TestResponse
    {
        $headers = $this->tenantHeader($tenant) + ['Accept' => 'application/json'];

        return match ($case) {
            'list-folders' => $this->get($this->collectionUri('folders'), $headers),
            'create-folder' => $this->post($this->collectionUri('folders'), $body ?? ['name' => 'New folder'], $headers),
            'update-folder' => $this->put($this->collectionUri('folders/' . $folderId), $body ?? ['name' => 'Renamed'], $headers),
            'delete-folder' => $this->delete($this->collectionUri('folders/' . $folderId), [], $headers),
            'link' => $this->post($this->collectionUri('record/users/1'), $body ?? ['attachment_id' => $attachmentId, 'collection_name' => 'docs'], $headers),
            default => $this->delete($this->collectionUri('record/users/1/' . $attachmentId), [], $headers),
        };
    }

    #[DataProvider('folderAndLinkCases')]
    public function test_folder_and_link_actions_refused_without_permission(string $case, string $needed): void
    {
        $folderId = $this->seedFolder(self::TENANT_A);
        $attachmentId = $this->seedAttachment(self::TENANT_A, 'a.txt');
        $this->seedLink(self::TENANT_A, $attachmentId);
        $this->granted = [];
        $calls = 0;
        config(['attachments.access.record_authorizer' => function () use (&$calls): bool {
            ++$calls;

            return true;
        }]);
        $before = $this->foldersAndLinks();

        $response = $this->callFolderOrLink($case, $folderId, $attachmentId);

        $this->assertSame(403, $response->getStatusCode(), (string) $response->getContent());
        $generic = $this->getJson('/api/sp_attachments', $this->tenantHeader(self::TENANT_A));
        $this->assertSame($this->withoutRequestId($generic->json()), $this->withoutRequestId($response->json()));
        $this->assertSame($before, $this->foldersAndLinks(), 'no folder or link row changed');
        $this->assertSame(0, $calls, 'record authorizer not reached');
    }

    #[DataProvider('folderAndLinkCases')]
    public function test_folder_and_link_guard_runs_before_validation(string $case, string $needed): void
    {
        $folderId = $this->seedFolder(self::TENANT_A);
        $attachmentId = $this->seedAttachment(self::TENANT_A, 'a.txt');
        $this->granted = [];

        // Empty payload: would be a 422 for create-folder and link if validation ran first.
        $response = $this->callFolderOrLink($case, $folderId, $attachmentId, self::TENANT_A, []);

        $this->assertSame(403, $response->getStatusCode(), (string) $response->getContent());
    }

    #[DataProvider('folderAndLinkCases')]
    public function test_folder_and_link_actions_refused_with_only_other_permissions(string $case, string $needed): void
    {
        $folderId = $this->seedFolder(self::TENANT_A);
        $attachmentId = $this->seedAttachment(self::TENANT_A, 'a.txt');
        $this->seedLink(self::TENANT_A, $attachmentId);
        $this->granted = array_values(array_diff(['view:attachment', 'create:attachment', 'update:attachment', 'delete:attachment'], [$needed]));
        $before = $this->foldersAndLinks();

        $response = $this->callFolderOrLink($case, $folderId, $attachmentId);

        $this->assertSame(403, $response->getStatusCode(), (string) $response->getContent());
        $this->assertSame($before, $this->foldersAndLinks());
    }

    #[DataProvider('folderAndLinkCases')]
    public function test_folder_and_link_unauthenticated_is_401(string $case, string $needed): void
    {
        $folderId = $this->seedFolder(self::TENANT_A);
        $attachmentId = $this->seedAttachment(self::TENANT_A, 'a.txt');
        auth('api')->forgetUser();

        $this->assertSame(401, $this->callFolderOrLink($case, $folderId, $attachmentId)->getStatusCode());
    }

    #[DataProvider('folderAndLinkCases')]
    public function test_folder_and_link_actions_allowed_with_exactly_the_mapped_permission(string $case, string $needed): void
    {
        $folderId = $this->seedFolder(self::TENANT_A);
        $attachmentId = $this->seedAttachment(self::TENANT_A, 'a.txt');
        $this->granted = [$needed];
        if ('unlink' === $case) {
            $this->seedLink(self::TENANT_A, $attachmentId);
        }

        $response = $this->callFolderOrLink($case, $folderId, $attachmentId);

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        match ($case) {
            'list-folders' => $this->assertStringContainsString('Docs', (string) $response->getContent()),
            'create-folder' => $this->assertTrue(DB::table('sp_attachment_folders')->where('name', 'New folder')->where('tenant_id', self::TENANT_A)->exists()),
            'update-folder' => $this->assertSame('Renamed', DB::table('sp_attachment_folders')->where('id', $folderId)->value('name')),
            'delete-folder' => $this->assertFalse(DB::table('sp_attachment_folders')->where('id', $folderId)->exists()),
            'link' => $this->assertTrue(DB::table('sp_attachment_links')->where('attachment_id', $attachmentId)->where('tenant_id', self::TENANT_A)->exists()),
            default => $this->assertSame(0, DB::table('sp_attachment_links')->count()),
        };
    }

    public function test_allowed_link_and_unlink_still_checked_by_the_record_authorizer(): void
    {
        $attachmentId = $this->seedAttachment(self::TENANT_A, 'a.txt');
        $this->seedLink(self::TENANT_A, $attachmentId);
        $this->granted = ['create:attachment', 'delete:attachment'];
        config(['attachments.access.record_authorizer' => fn (): bool => false]);
        $linksBefore = DB::table('sp_attachment_links')->count();

        $link = $this->callFolderOrLink('link', '', $attachmentId);
        $unlink = $this->callFolderOrLink('unlink', '', $attachmentId);

        $this->assertSame(403, $link->getStatusCode(), (string) $link->getContent());
        $this->assertSame(403, $unlink->getStatusCode(), (string) $unlink->getContent());
        $this->assertSame('Attachment access denied', $link->json('message'));
        $this->assertSame($linksBefore, DB::table('sp_attachment_links')->count());
    }

    public function test_folder_actions_still_tenant_scoped(): void
    {
        $theirs = $this->seedFolder(self::TENANT_B, 'Theirs');
        $this->granted = ['view:attachment', 'update:attachment', 'delete:attachment'];

        $list = $this->callFolderOrLink('list-folders', '', '');
        $this->assertSame(200, $list->getStatusCode());
        $this->assertStringNotContainsString('Theirs', (string) $list->getContent());

        $update = $this->callFolderOrLink('update-folder', $theirs, '');
        $delete = $this->callFolderOrLink('delete-folder', $theirs, '');
        $this->assertSame(200, $update->getStatusCode(), (string) $update->getContent());
        $this->assertSame(200, $delete->getStatusCode(), (string) $delete->getContent());

        $this->assertSame('Theirs', DB::table('sp_attachment_folders')->where('id', $theirs)->value('name'), 'other tenant folder untouched');
    }

    public function test_update_folder_guard_runs_before_validation_and_parent_lookup(): void
    {
        $folderId = $this->seedFolder(self::TENANT_A);
        $this->granted = [];
        $before = $this->foldersAndLinks();

        // Both rules would answer 422 (name too long, parent folder missing) if the guard ran after them.
        $response = $this->callFolderOrLink('update-folder', $folderId, '', self::TENANT_A, ['name' => str_repeat('x', 300), 'parent_id' => 'no-such-folder']);

        $this->assertSame(403, $response->getStatusCode(), (string) $response->getContent());
        $this->assertSame($before, $this->foldersAndLinks());
    }

    public function test_delete_folder_refusal_does_not_leak_that_the_folder_is_not_empty(): void
    {
        config(['attachments.folder_delete_strategy' => 'restrict']);
        $folderId = $this->seedFolder(self::TENANT_A);
        DB::table('sp_attachment_folders')->insert(['id' => (string) Str::uuid(), 'tenant_id' => self::TENANT_A, 'name' => 'Child', 'parent_id' => $folderId, 'scope' => 'internal', 'visibility' => 'private', 'created_at' => '2026-01-01 10:00:00', 'updated_at' => '2026-01-01 10:00:00']);
        DB::table('sp_attachments')->insert(['id' => (string) Str::uuid(), 'tenant_id' => self::TENANT_A, 'folder_id' => $folderId, 'disk' => 'local', 'path' => 'p', 'filename' => 'f.txt', 'mime_type' => 'text/plain', 'size' => 1, 'visibility' => 'private', 'created_at' => '2026-01-01 10:00:00', 'updated_at' => '2026-01-01 10:00:00']);

        // Sanity: a permitted caller really gets the 409 on this folder, so the 403 below is the guard.
        $this->granted = ['delete:attachment'];
        $this->assertSame(409, $this->callFolderOrLink('delete-folder', $folderId, '')->getStatusCode());

        $this->granted = [];
        $before = $this->foldersAndLinks();
        $response = $this->callFolderOrLink('delete-folder', $folderId, '');

        $this->assertSame(403, $response->getStatusCode(), (string) $response->getContent());
        $this->assertStringNotContainsString('not empty', (string) $response->getContent());
        $this->assertSame($before, $this->foldersAndLinks());
    }

    public function test_unlink_refusal_does_not_leak_link_or_record_authorizer_state(): void
    {
        $this->granted = [];
        config(['attachments.access.record_authorizer' => fn (): bool => false]);

        // No such link: a permitted caller would get 403 (authorizer) here; the unpermitted one must get the generic refusal.
        $response = $this->callFolderOrLink('unlink', '', 'no-such-attachment');

        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame('Forbidden', $response->json('message'));
    }
}

class PermissionTestMultipartDriver implements AttachmentMultipartDriver
{
    /**
     * @var mixed[]|string[]
     */
    public $granted;

    public function supports(FilesystemAdapter $disk): bool
    {
        return true;
    }

    /**
     * @return array<string, string>
     */
    public function createMultipartUpload(FilesystemAdapter $disk, string $path, ?string $contentType): array
    {
        return ['upload_id' => 'fake-upload'];
    }

    /**
     * @return array<string, mixed[]|string>
     */
    public function presignPart(FilesystemAdapter $disk, string $path, string $uploadId, int $partNumber, DateTimeInterface $expiresAt): array
    {
        return ['url' => 'https://fake.example/part', 'headers' => []];
    }

    /**
     * @return array<string, string|int>
     */
    public function completeMultipart(FilesystemAdapter $disk, string $path, string $uploadId, array $parts): array
    {
        return ['content_type' => 'video/mp4', 'content_length' => 1024, 'etag' => '"final-etag"'];
    }

    public function abortMultipart(FilesystemAdapter $disk, string $path, string $uploadId): void
    {
    }
}
