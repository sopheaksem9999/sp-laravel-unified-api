<?php

declare(strict_types=1);

namespace Sopheak\Core\Tests\Feature;

use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Illuminate\Auth\GenericUser;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Mockery;
use Sopheak\Core\Services\AttachmentPreviewUrlService;
use Sopheak\Core\Services\RecordConfigService;
use Sopheak\Core\Tests\TestCase;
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
        $attachments = require __DIR__ . '/../../config/sp-attachments.php';
        $app['config']->set('attachments.tables', $attachments['tables']);
        $app['config']->set('attachments.enabled', true);
        $app['config']->set('record.enable_tenant_id', true);
    }

    protected function setUp(): void
    {
        parent::setUp();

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

        $this->assertSame([], array_filter($queries, fn (string $sql): bool => str_contains($sql, 'sp_attachment')), 'no attachment query before the guard');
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
}
