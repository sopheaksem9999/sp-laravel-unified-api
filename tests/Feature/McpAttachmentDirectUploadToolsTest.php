<?php

declare(strict_types=1);

namespace Sopheak\Core\Tests\Feature;

use DateTimeInterface;
use Illuminate\Auth\GenericUser;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Mockery;
use RuntimeException;
use Sopheak\Core\Mcp\Attachments\AttachmentToolSupport;
use Sopheak\Core\Mcp\McpPrincipal;
use Sopheak\Core\Services\AttachmentPresignService;
use Sopheak\Core\Services\McpServerService;
use Sopheak\Core\Tests\TestCase;
use Sopheak\Core\Types\RecordTableTriggerType;
use Sopheak\Core\Utilities\SchemaRegistryUtils;

class DirectUploadHookSpy
{
    /** @var list<array{table: string, context: array<string, mixed>}> */
    public static array $created = [];

    public static bool $fail = false;

    /** @param array<string, mixed> $context */
    public static function afterCreate(Request $request, string $table, array $context): void
    {
        self::$created[] = ['table' => $table, 'context' => $context];
        if (self::$fail) {
            throw new RuntimeException('webhook to https://hooks.internal.example/secret-token-123 failed');
        }
    }
}

/** A presign service for a disk that can presign (the fake local disk cannot). */
class FakePresignService extends AttachmentPresignService
{
    public static bool $throw = false;

    public function supportsPresignedUploads(string $disk): bool
    {
        return true;
    }

    /**
     * @return array<string, string|array<string, string[]>>
     */
    public function presignedUploadUrl(string $disk, string $path, ?string $contentType, DateTimeInterface $expiresAt): array
    {
        if (self::$throw) {
            throw new RuntimeException('S3 said no for bucket secret-bucket');
        }

        return ['url' => 'https://bucket.example/' . $path . '?X-Amz-Signature=sig123', 'headers' => ['Content-Type' => [(string) $contentType]]];
    }
}

class EmptyHeadersPresignService extends FakePresignService
{
    /**
     * @return array<string, string>
     */
    public function presignedUploadUrl(string $disk, string $path, ?string $contentType, DateTimeInterface $expiresAt): array
    {
        return ['url' => 'https://bucket.example/' . $path . '?sig=1'];
    }
}

class McpAttachmentDirectUploadToolsTest extends TestCase
{
    private const string TENANT_A = 'tenant-a';

    private const int MAX = 1024;

    /** @var list<string> */
    private array $granted = [];

    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);

        $app['config']->set('record.id_type', 'uuid');
        $attachments = require __DIR__ . '/../../config/sp-attachments.php';
        $app['config']->set('attachments.tables', $attachments['tables']);
        $app['config']->set('attachments.enabled', true);
        $app['config']->set('attachments.max_upload_size', 1);
        $app['config']->set('attachments.direct_upload.enabled', true);
        $app['config']->set('record.enable_tenant_id', true);
        $app['config']->set('record.mcp.enabled', true);
        $app['config']->set('record.mcp.read_only', false);
        $app['config']->set('record.mcp.attachments.enabled', true);
        $app['config']->set('record.mcp.attachments.max_inline_upload_bytes', 1024);
        $app['config']->set('record.mcp.attachments.max_inline_read_bytes', 1024);
        $app['config']->set('audit.enabled', true);
        $app['config']->set('audit.queue_enabled', false);
    }

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Storage::fake('public');
        DirectUploadHookSpy::$created = [];
        DirectUploadHookSpy::$fail = false;
        FakePresignService::$throw = false;
        $this->app->bind(AttachmentPresignService::class, FakePresignService::class);
        Carbon::setTestNow();

        Schema::dropIfExists('sp_attachments');
        Schema::dropIfExists('sp_attachment_links');
        Schema::dropIfExists('sp_audit_logs');
        Schema::create('sp_audit_logs', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('tenant_id')->nullable();
            $table->string('entity_name')->nullable();
            $table->string('entity_type')->nullable();
            $table->string('entity_id')->nullable();
            $table->string('user_id')->nullable();
            $table->string('event')->nullable();
            $table->string('title')->nullable();
            $table->string('subject')->nullable();
            $table->text('recap')->nullable();
            $table->json('old_data')->nullable();
            $table->json('new_data')->nullable();
            $table->json('metadata')->nullable();
            $table->string('ip_address')->nullable();
            $table->string('user_agent')->nullable();
            $table->string('request_id')->nullable();
            $table->timestamps();
        });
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

        $this->granted = ['view:attachment', 'create:attachment'];
        config(['record.authorization' => fn (mixed $user, string $permission): bool => in_array($permission, $this->granted, true)]);
        auth('api')->setUser(new GenericUser(['id' => 7, 'name' => 'Agent']));
        request()->attributes->set('resolved_tenant_id', self::TENANT_A);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /**
     * @param array<string, mixed> $arguments
     * @return array<string, mixed>
     */
    private function rpc(string $tool, array $arguments): array
    {
        return (new McpServerService())->handleRequest(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => $arguments]]);
    }

    /**
     * @param array<string, mixed> $arguments
     * @return array<string, mixed>
     */
    private function ok(string $tool, array $arguments): array
    {
        $response = $this->rpc($tool, $arguments);
        $this->assertArrayNotHasKey('error', $response, json_encode($response, JSON_THROW_ON_ERROR));
        $this->assertFalse($response['result']['isError'] ?? false, json_encode($response, JSON_THROW_ON_ERROR));

        return $response['result']['structuredContent'];
    }

    /**
     * @param array<string, mixed> $arguments
     */
    private function assertToolError(string $text, string $tool, array $arguments): void
    {
        $response = $this->rpc($tool, $arguments);
        $this->assertTrue($response['result']['isError'] ?? false, json_encode($response, JSON_THROW_ON_ERROR));
        $this->assertSame($text, $response['result']['content'][0]['text']);
    }

    /**
     * @param array<string, mixed> $arguments
     */
    private function assertRpcError(int $code, string $contains, string $tool, array $arguments): void
    {
        $response = $this->rpc($tool, $arguments);
        $this->assertSame($code, $response['error']['code'] ?? null, json_encode($response, JSON_THROW_ON_ERROR));
        $this->assertStringContainsString($contains, (string) $response['error']['message']);
    }

    /**
     * @param array<string, mixed> $extra
     * @return array<string, mixed>
     */
    private function createArgs(array $extra = []): array
    {
        return $extra + ['file_name' => 'note.txt', 'content_type' => 'text/plain', 'size' => 5];
    }

    /**
     * @param array<string, mixed> $extra
     * @return array<string, mixed>
     */
    private function create(array $extra = []): array
    {
        return $this->ok('attachment_create_upload_url', $this->createArgs($extra));
    }

    /**
     * Creates an upload url and puts the bytes where the client's PUT would.
     *
     * @param array<string, mixed> $extra
     * @return array<string, mixed>
     */
    private function issued(string $bytes = 'hello', array $extra = []): array
    {
        $issued = $this->create($extra);
        $visibility = $extra['visibility'] ?? 'private';
        Storage::disk(in_array($visibility, ['public', 'temp_public'], true) ? 'public' : 'local')->put($issued['key'], $bytes);

        return $issued;
    }

    /**
     * @param array<string, mixed> $issued
     * @param array<string, mixed> $extra
     * @return array<string, mixed>
     */
    private function completeArgs(array $issued, array $extra = []): array
    {
        return $extra + ['key' => $issued['key'], 'upload_token' => $issued['upload_token'], 'expires_at' => $issued['expires_at']];
    }

    /**
     * @param array<string, mixed> $issued
     * @param array<string, mixed> $extra
     * @return array<string, mixed>
     */
    private function complete(array $issued, array $extra = []): array
    {
        return $this->ok('attachment_complete_upload', $this->completeArgs($issued, $extra));
    }

    private function assertNoRows(): void
    {
        $this->assertSame(0, DB::table('sp_attachments')->count());
        $this->assertSame(0, DB::table('sp_attachment_links')->count());
    }

    /**
     * @return array<string, mixed>
     */
    private function row(string $id): array
    {
        return (array) DB::table('sp_attachments')->where('id', $id)->first();
    }

    // --- listing, scope, read-only ----------------------------------------

    public function test_both_tools_are_listed_as_write_tools_with_their_arguments(): void
    {
        $tools = (new McpServerService())->handleRequest(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])['result']['tools'];
        $byName = array_column($tools, null, 'name');

        foreach (['attachment_create_upload_url' => ['file_name', 'content_type', 'size'], 'attachment_complete_upload' => ['key', 'upload_token', 'expires_at']] as $name => $required) {
            $this->assertArrayHasKey($name, $byName);
            $this->assertFalse($byName[$name]['annotations']['readOnlyHint']);
            $this->assertSame($required, $byName[$name]['inputSchema']['required']);
            $this->assertFalse($byName[$name]['inputSchema']['additionalProperties']);
        }
    }

    public function test_both_hidden_and_refused_in_read_only_mode(): void
    {
        config(['record.mcp.read_only' => true]);

        $names = array_column((new McpServerService())->handleRequest(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])['result']['tools'], 'name');
        $this->assertNotContains('attachment_create_upload_url', $names);
        $this->assertNotContains('attachment_complete_upload', $names);
        $this->assertContains('attachment_read', $names);

        $this->assertRpcError(-32601, 'attachment_create_upload_url', 'attachment_create_upload_url', $this->createArgs());
        $this->assertRpcError(-32601, 'attachment_complete_upload', 'attachment_complete_upload', ['key' => 'k', 'upload_token' => 't', 'expires_at' => 1]);
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_principal_without_write_scope_gets_32002_on_both(): void
    {
        $issued = $this->issued();
        foreach ([['mcp:write'], ['mcp:read', 'attachment:read'], ['mcp:write', 'attachment:read']] as $scopes) {
            request()->attributes->set(McpPrincipal::ATTRIBUTE, new McpPrincipal(scopes: $scopes, rateLimitKey: 'key-1'));
            $this->assertRpcError(-32002, 'Forbidden', 'attachment_create_upload_url', $this->createArgs());
            $this->assertRpcError(-32002, 'Forbidden', 'attachment_complete_upload', $this->completeArgs($issued));
        }

        $this->assertNoRows();
        $this->assertTrue(Storage::disk('local')->exists($issued['key']));
    }

    public function test_principal_with_write_scope_may_use_both(): void
    {
        request()->attributes->set(McpPrincipal::ATTRIBUTE, new McpPrincipal(scopes: ['mcp:write', 'attachment:write'], rateLimitKey: 'key-1'));
        $issued = $this->issued();

        $this->assertSame(5, $this->complete($issued)['size']);
    }

    public function test_unknown_argument_names_it_on_both(): void
    {
        $this->assertRpcError(-32602, 'storage_key', 'attachment_create_upload_url', $this->createArgs(['storage_key' => 'x']));
        $this->assertRpcError(-32602, 'path', 'attachment_complete_upload', $this->completeArgs($this->issued(), ['path' => '/etc/passwd']));
        $this->assertRpcError(-32602, 'replace_old', 'attachment_complete_upload', $this->completeArgs($this->issued(), ['replace_old' => true]));
    }

    public function test_create_permission_absent_is_refused_on_both(): void
    {
        $issued = $this->issued();
        $this->granted = ['view:attachment'];

        $this->assertRpcError(-32002, 'Forbidden', 'attachment_create_upload_url', $this->createArgs());
        $this->assertRpcError(-32002, 'Forbidden', 'attachment_complete_upload', $this->completeArgs($issued));
        $this->assertNoRows();
        $this->assertTrue(Storage::disk('local')->exists($issued['key']));
    }

    public function test_unauthenticated_is_refused_on_both(): void
    {
        $issued = $this->issued();
        auth('api')->forgetUser();

        $this->assertRpcError(-32001, 'Unauthenticated', 'attachment_create_upload_url', $this->createArgs());
        $this->assertRpcError(-32001, 'Unauthenticated', 'attachment_complete_upload', $this->completeArgs($issued));
        $this->assertNoRows();
    }

    public function test_missing_tenant_is_refused_on_both(): void
    {
        $issued = $this->issued();
        request()->attributes->remove('resolved_tenant_id');

        foreach ([['attachment_create_upload_url', $this->createArgs()], ['attachment_complete_upload', $this->completeArgs($issued)]] as [$tool, $args]) {
            $response = $this->rpc($tool, $args);
            $this->assertSame(-32001, $response['error']['code'] ?? null, json_encode($response, JSON_THROW_ON_ERROR));
        }

        $this->assertNoRows();
    }

    // --- create_upload_url -------------------------------------------------

    public function test_create_returns_presigned_fields(): void
    {
        $out = $this->create();

        $this->assertSame(['expires_at', 'headers', 'key', 'method', 'upload_token', 'upload_url'], $this->sorted($out));
        $this->assertSame('PUT', $out['method']);
        $this->assertSame('https://bucket.example/' . $out['key'] . '?X-Amz-Signature=sig123', $out['upload_url']);
        $this->assertSame(['Content-Type' => ['text/plain']], (array) $out['headers']);
        $this->assertMatchesRegularExpression('#^attachments/private/\d{4}/\d{2}/\d{2}/[0-9a-f-]{36}\.txt$#', $out['key']);
        $this->assertSame(now()->addSeconds(1800)->getTimestamp(), $out['expires_at']);
        $this->assertSame(64, strlen((string) $out['upload_token']));
        $this->assertNoRows();
    }

    /**
     * @param array<string, mixed> $value
     * @return list<string>
     */
    private function sorted(array $value): array
    {
        $keys = array_keys($value);
        sort($keys);

        return $keys;
    }

    public function test_create_empty_headers_are_a_json_object(): void
    {
        $this->app->bind(AttachmentPresignService::class, EmptyHeadersPresignService::class);

        $out = $this->create();

        $this->assertSame('{}', json_encode($out['headers'], JSON_THROW_ON_ERROR));
    }

    public function test_create_public_visibility_uses_the_public_prefix(): void
    {
        $out = $this->create(['visibility' => 'public']);

        $this->assertStringStartsWith('attachments/public/', $out['key']);
    }

    public function test_create_refused_when_direct_upload_disabled(): void
    {
        config(['attachments.direct_upload.enabled' => false]);

        $this->assertToolError('Direct upload is disabled.', 'attachment_create_upload_url', $this->createArgs());
    }

    public function test_complete_refused_when_direct_upload_disabled(): void
    {
        $issued = $this->issued();
        config(['attachments.direct_upload.enabled' => false]);

        $this->assertToolError('Direct upload is disabled.', 'attachment_complete_upload', $this->completeArgs($issued));
        $this->assertNoRows();
    }

    public function test_create_refuses_blocked_extension_and_blocked_content_type(): void
    {
        $this->assertToolError('File type not allowed for upload', 'attachment_create_upload_url', $this->createArgs(['file_name' => 'shell.php']));
        $this->assertToolError('File type not allowed for upload', 'attachment_create_upload_url', $this->createArgs(['file_name' => 'a.b.PHP']));
        $this->assertToolError('File type not allowed for upload', 'attachment_create_upload_url', $this->createArgs(['content_type' => 'application/x-php']));
        $this->create(['file_name' => 'note.pdf']);
    }

    public function test_create_honours_the_allowed_extensions_list(): void
    {
        config(['attachments.allowed_extensions' => ['pdf']]);

        $this->assertToolError('File type not allowed for upload', 'attachment_create_upload_url', $this->createArgs());
        $this->create(['file_name' => 'a.pdf']);
    }

    public function test_create_size_boundary_at_the_module_limit(): void
    {
        $this->create(['size' => self::MAX]);

        $this->assertRpcError(-32602, 'size', 'attachment_create_upload_url', $this->createArgs(['size' => self::MAX + 1]));
    }

    public function test_create_invalid_sizes_are_invalid_params(): void
    {
        foreach ([0, -1, 1.5, 5.0, '5', true, null, []] as $size) {
            $this->assertRpcError(-32602, 'size', 'attachment_create_upload_url', $this->createArgs(['size' => $size]));
        }

        $args = $this->createArgs();
        unset($args['size']);
        $this->assertRpcError(-32602, 'size', 'attachment_create_upload_url', $args);
    }

    public function test_create_argument_types_are_checked(): void
    {
        $this->assertRpcError(-32602, 'file_name', 'attachment_create_upload_url', $this->createArgs(['file_name' => 5]));
        $this->assertRpcError(-32602, 'file_name', 'attachment_create_upload_url', $this->createArgs(['file_name' => '']));
        $this->assertRpcError(-32602, 'content_type', 'attachment_create_upload_url', $this->createArgs(['content_type' => 5]));
        $this->assertRpcError(-32602, 'content_type', 'attachment_create_upload_url', $this->createArgs(['content_type' => str_repeat('a', 256)]));
        $this->assertRpcError(-32602, 'visibility', 'attachment_create_upload_url', $this->createArgs(['visibility' => 'world']));
        $this->assertRpcError(-32602, 'record_id', 'attachment_create_upload_url', $this->createArgs(['record_type' => 'users']));
        $this->assertRpcError(-32602, 'record_type', 'attachment_create_upload_url', $this->createArgs(['record_id' => '1']));
        $this->assertRpcError(-32602, 'collection_name', 'attachment_create_upload_url', $this->createArgs(['collection_name' => 5]));
    }

    public function test_create_name_is_sanitised_before_it_picks_the_extension(): void
    {
        $out = $this->create(['file_name' => '../../etc/evil.txt']);

        $this->assertStringEndsWith('.txt', $out['key']);
        $this->assertStringNotContainsString('..', $out['key']);
        $this->assertStringNotContainsString('evil', $out['key']);
    }

    public function test_create_unauthorized_record_link_refused(): void
    {
        $seen = [];
        config(['attachments.access.record_authorizer' => static function (Request $request, string $action, ?string $table, mixed $id, mixed $tenant) use (&$seen): bool {
            $seen = [$action, $table, $id, $tenant];

            return false;
        }]);

        $this->assertRpcError(-32002, 'Forbidden', 'attachment_create_upload_url', $this->createArgs(['record_type' => 'users', 'record_id' => '9']));
        $this->assertSame(['link', 'users', '9', self::TENANT_A], $seen);
    }

    public function test_create_missing_record_and_folder_refused(): void
    {
        config(['attachments.access.validate_record_exists' => true, 'attachments.access.fail_unknown_record_tables' => true]);
        $this->assertToolError('Target record not found', 'attachment_create_upload_url', $this->createArgs(['record_type' => 'ghosts', 'record_id' => '1']));

        config(['attachments.access.validate_folder_exists' => true]);
        Schema::dropIfExists('sp_attachment_folders');
        Schema::create('sp_attachment_folders', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('tenant_id')->nullable();
            $table->string('name')->nullable();
            $table->string('scope')->nullable();
            $table->string('visibility')->nullable();
            $table->timestamps();
        });
        SchemaRegistryUtils::refresh();
        $this->assertToolError('Folder not found', 'attachment_create_upload_url', $this->createArgs(['folder_id' => '8a1c1f40-0000-4000-8000-000000000001']));
    }

    public function test_create_refused_when_the_storage_cannot_presign(): void
    {
        $this->app->bind(AttachmentPresignService::class, AttachmentPresignService::class);

        $response = $this->rpc('attachment_create_upload_url', $this->createArgs());

        $this->assertTrue($response['result']['isError'] ?? false);
        $this->assertSame('Direct upload is not available for this storage.', $response['result']['content'][0]['text']);
        $this->assertStringNotContainsString('complete-upload', json_encode($response, JSON_THROW_ON_ERROR));
    }

    public function test_create_presign_failure_gives_fixed_text_and_logs_class_only(): void
    {
        FakePresignService::$throw = true;
        Log::spy();

        $response = $this->rpc('attachment_create_upload_url', $this->createArgs());

        $this->assertSame('Upload URL could not be created.', $response['result']['content'][0]['text']);
        $this->assertStringNotContainsString('secret-bucket', json_encode($response, JSON_THROW_ON_ERROR));
        Log::shouldHaveReceived('warning')->withArgs(static fn (string $message, array $context = []): bool => ['exception' => RuntimeException::class] === $context)->atLeast()->once();
    }

    public function test_create_unconfigured_disk_gives_fixed_text_without_naming_it(): void
    {
        config(['attachments.disk_private' => 'vault-of-secrets']);
        $this->app->bind(AttachmentPresignService::class, AttachmentPresignService::class);

        $response = $this->rpc('attachment_create_upload_url', $this->createArgs());

        $this->assertTrue($response['result']['isError'] ?? false);
        $this->assertStringNotContainsString('vault-of-secrets', json_encode($response, JSON_THROW_ON_ERROR));
    }

    public function test_create_logs_nothing_with_the_url_or_token(): void
    {
        Log::spy();

        $this->create();

        Log::shouldNotHaveReceived('warning');
        Log::shouldNotHaveReceived('info');
        Log::shouldNotHaveReceived('error');
    }

    // --- complete_upload ---------------------------------------------------

    public function test_complete_copies_to_fresh_key_and_returns_meta(): void
    {
        $issued = $this->issued('hello world');

        $out = $this->complete($issued, ['title' => 'Greeting']);

        $this->assertSame('Greeting', $out['title']);
        $this->assertSame('text/plain', $out['mime_type']);
        $this->assertSame(11, $out['size']);
        $this->assertSame('private', $out['visibility']);
        $row = $this->row($out['id']);
        $this->assertNotSame($issued['key'], $row['path']);
        $this->assertSame('local', $row['disk']);
        $this->assertSame(self::TENANT_A, $row['tenant_id']);
        $this->assertTrue(Storage::disk('local')->exists($row['path']));
        $this->assertSame('hello world', Storage::disk('local')->get($row['path']));
        $this->assertFalse(Storage::disk('local')->exists($issued['key']));
        $this->assertCount(1, Storage::disk('local')->allFiles());
        $this->assertMatchesRegularExpression('#^attachments/private/\d{4}/\d{2}/\d{2}/[0-9a-f-]{36}\.txt$#', $row['path']);
        $this->assertNull($out['created_by'] ?? null);
    }

    public function test_complete_result_has_no_path_disk_key_or_url(): void
    {
        $issued = $this->issued();

        $out = $this->complete($issued);

        $json = json_encode($out, JSON_THROW_ON_ERROR);
        $row = $this->row($out['id']);
        foreach ([(string) $row['path'], $issued['key'], $issued['upload_token'], 'attachments/', '"path"', '"disk"', '"key"', 'http'] as $leak) {
            $this->assertStringNotContainsString($leak, $json);
        }
    }

    public function test_complete_stored_type_is_the_sniffed_one_not_a_declared_one(): void
    {
        $issued = $this->issued('<html><script>alert(1)</script></html>', ['file_name' => 'pic.png', 'content_type' => 'image/png']);

        $out = $this->complete($issued);

        $this->assertSame('text/html', $out['mime_type']);
    }

    public function test_complete_public_visibility_uses_the_public_disk(): void
    {
        $issued = $this->issued('abc', ['visibility' => 'public']);

        $out = $this->complete($issued);

        $row = $this->row($out['id']);
        $this->assertSame('public', $out['visibility']);
        $this->assertSame('public', $row['disk']);
        $this->assertTrue(Storage::disk('public')->exists($row['path']));
        $this->assertFalse(Storage::disk('public')->exists($issued['key']));
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_complete_temp_visibility_gets_a_timeout(): void
    {
        $issued = $this->issued('abc', ['visibility' => 'temp_private']);

        $out = $this->complete($issued);

        $this->assertSame('temp_private', $out['visibility']);
        $this->assertNotNull($this->row($out['id'])['temp_timeout']);
    }

    public function test_complete_links_to_the_record(): void
    {
        $issued = $this->issued();

        $out = $this->complete($issued, ['record_type' => 'users', 'record_id' => '1', 'collection_name' => 'avatar']);

        $this->assertSame(['avatar', 'users', '1'], [$out['collection_name'], $out['record_type'], $out['record_id']]);
        $link = (array) DB::table('sp_attachment_links')->first();
        $this->assertSame([$out['id'], 'users', '1', 'avatar', self::TENANT_A], [$link['attachment_id'], $link['record_type'], $link['record_id'], $link['collection_name'], $link['tenant_id']]);
    }

    public function test_complete_without_collection_uses_default(): void
    {
        $out = $this->complete($this->issued(), ['record_type' => 'users', 'record_id' => '1']);

        $this->assertSame('default', $out['collection_name']);
    }

    public function test_complete_argument_types_are_checked(): void
    {
        $issued = $this->issued();

        foreach ([['key', 5], ['key', ''], ['upload_token', 5], ['upload_token', ''], ['expires_at', '123'], ['expires_at', 1.5], ['expires_at', true], ['expires_at', null], ['title', 5], ['title', str_repeat('a', 256)], ['collection_name', 5], ['folder_id', 5]] as [$name, $value]) {
            $this->assertRpcError(-32602, $name, 'attachment_complete_upload', array_merge($this->completeArgs($issued), [$name => $value]));
        }

        foreach (['key', 'upload_token', 'expires_at'] as $name) {
            $args = $this->completeArgs($issued);
            unset($args[$name]);
            $this->assertRpcError(-32602, $name, 'attachment_complete_upload', $args);
        }

        $this->assertRpcError(-32602, 'record_id', 'attachment_complete_upload', $this->completeArgs($issued, ['record_type' => 'users']));
        $this->assertRpcError(-32602, 'record_type', 'attachment_complete_upload', $this->completeArgs($issued, ['record_id' => '1']));
        $this->assertNoRows();
        $this->assertTrue(Storage::disk('local')->exists($issued['key']));
    }

    public function test_complete_with_tampered_token_refused(): void
    {
        $issued = $this->issued();
        $bad = $issued;
        $bad['upload_token'] = str_repeat('0', 64);

        $this->assertToolError('Invalid or expired upload token', 'attachment_complete_upload', $this->completeArgs($bad));
        $bad['upload_token'] = strrev((string) $issued['upload_token']);
        $this->assertToolError('Invalid or expired upload token', 'attachment_complete_upload', $this->completeArgs($bad));
        $bad['upload_token'] = strtoupper((string) $issued['upload_token']);
        $this->assertToolError('Invalid or expired upload token', 'attachment_complete_upload', $this->completeArgs($bad));

        $this->assertNoRows();
        $this->assertTrue(Storage::disk('local')->exists($issued['key']));
    }

    public function test_complete_with_tampered_expiry_refused(): void
    {
        $issued = $this->issued();
        $bad = $issued;
        $bad['expires_at'] = $issued['expires_at'] + 3600;

        $this->assertToolError('Invalid or expired upload token', 'attachment_complete_upload', $this->completeArgs($bad));
        $this->assertNoRows();
    }

    public function test_complete_with_another_files_token_refused(): void
    {
        $first = $this->issued('one');
        $second = $this->issued('two');
        $mixed = ['key' => $first['key'], 'upload_token' => $second['upload_token'], 'expires_at' => $second['expires_at']];

        $this->assertToolError('Invalid or expired upload token', 'attachment_complete_upload', $mixed);
        $this->assertNoRows();
    }

    public function test_complete_expiry_boundary(): void
    {
        $start = Carbon::parse('2026-12-05 10:00:00');
        Carbon::setTestNow($start);
        $issued = $this->issued();
        $this->assertSame($start->getTimestamp() + 1800, $issued['expires_at']);

        // One second before the expiry and exactly at it (the HTTP rule: expired is strictly in the past).
        Carbon::setTestNow($start->copy()->addSeconds(1799));
        $this->assertSame(5, $this->complete($issued)['size']);

        Carbon::setTestNow($start);
        $second = $this->issued();
        Carbon::setTestNow($start->copy()->addSeconds(1800));
        $this->assertSame(5, $this->complete($second)['size']);

        Carbon::setTestNow($start);
        $third = $this->issued();
        Carbon::setTestNow($start->copy()->addSeconds(1801));
        $this->assertToolError('Invalid or expired upload token', 'attachment_complete_upload', $this->completeArgs($third));
        $this->assertSame(2, DB::table('sp_attachments')->count());
        // The expired upload is left for the storage lifecycle: nothing was claimed.
        $this->assertTrue(Storage::disk('local')->exists($third['key']));
    }

    public function test_complete_other_tenants_key_refused(): void
    {
        $issued = $this->issued();
        request()->attributes->set('resolved_tenant_id', 'tenant-b');

        $this->assertToolError('Invalid or expired upload token', 'attachment_complete_upload', $this->completeArgs($issued));

        $this->assertNoRows();
        $this->assertTrue(Storage::disk('local')->exists($issued['key']));
    }

    public function test_complete_other_users_token_refused(): void
    {
        $issued = $this->issued();
        auth('api')->setUser(new GenericUser(['id' => 8, 'name' => 'Other']));

        $this->assertToolError('Invalid or expired upload token', 'attachment_complete_upload', $this->completeArgs($issued));

        $this->assertNoRows();
        $this->assertTrue(Storage::disk('local')->exists($issued['key']));
    }

    public function test_complete_other_mcp_keys_token_refused(): void
    {
        request()->attributes->set(McpPrincipal::ATTRIBUTE, new McpPrincipal(scopes: ['mcp:write', 'attachment:write'], rateLimitKey: 'key-1'));
        $issued = $this->issued();
        request()->attributes->set(McpPrincipal::ATTRIBUTE, new McpPrincipal(scopes: ['mcp:write', 'attachment:write'], rateLimitKey: 'key-2'));

        $this->assertToolError('Invalid or expired upload token', 'attachment_complete_upload', $this->completeArgs($issued));
        $this->assertNoRows();

        request()->attributes->set(McpPrincipal::ATTRIBUTE, new McpPrincipal(scopes: ['mcp:write', 'attachment:write'], rateLimitKey: 'key-1'));
        $this->complete($issued);
    }

    public function test_complete_refuses_an_http_issued_token(): void
    {
        // An HTTP token (empty context) is not an MCP token: a client cannot swap flows.
        $key = 'attachments/private/' . date('Y/m/d') . '/' . '11111111-1111-4111-8111-111111111111.txt';
        Storage::disk('local')->put($key, 'x');
        $expires = now()->addMinutes(5)->getTimestamp();
        $token = app(AttachmentPresignService::class)->issueUploadToken($key, 'local', self::TENANT_A, '', $expires);

        $this->assertToolError('Invalid or expired upload token', 'attachment_complete_upload', ['key' => $key, 'upload_token' => $token, 'expires_at' => $expires]);
        $this->assertNoRows();
    }

    public function test_complete_refuses_a_key_the_tool_never_issued(): void
    {
        $key = 'attachments/private/' . date('Y/m/d') . '/22222222-2222-4222-8222-222222222222.txt';
        Storage::disk('local')->put($key, 'planted');

        $this->assertToolError('Invalid or expired upload token', 'attachment_complete_upload', ['key' => $key, 'upload_token' => str_repeat('a', 64), 'expires_at' => now()->addHour()->getTimestamp()]);

        $this->assertNoRows();
        $this->assertTrue(Storage::disk('local')->exists($key));
    }

    public function test_complete_refuses_keys_outside_the_layout_even_with_a_matching_token(): void
    {
        $this->assertToolError('Invalid upload key', 'attachment_complete_upload', ['key' => '../../etc/passwd', 'upload_token' => 'a', 'expires_at' => now()->addHour()->getTimestamp()]);
        $this->assertToolError('Invalid upload key', 'attachment_complete_upload', ['key' => '/etc/passwd', 'upload_token' => 'a', 'expires_at' => now()->addHour()->getTimestamp()]);

        $key = 'attachments/private/other.txt';
        $expires = now()->addHour()->getTimestamp();
        $token = app(AttachmentPresignService::class)->issueUploadToken($key, 'local', self::TENANT_A, AttachmentToolSupport::uploadContext('private'), $expires);
        $this->assertToolError('Invalid upload key', 'attachment_complete_upload', ['key' => $key, 'upload_token' => $token, 'expires_at' => $expires]);
    }

    public function test_complete_replay_is_refused_because_the_original_is_gone(): void
    {
        $issued = $this->issued();
        $this->complete($issued);

        $this->assertToolError('File not found', 'attachment_complete_upload', $this->completeArgs($issued));
        $this->assertSame(1, DB::table('sp_attachments')->count());
    }

    public function test_complete_token_is_single_use_even_after_a_re_put(): void
    {
        $issued = $this->issued('one');
        $first = $this->complete($issued);
        // The presigned PUT is still valid until the expiry: the client writes the key again.
        Storage::disk('local')->put($issued['key'], 'two');

        $this->assertToolError('File not found', 'attachment_complete_upload', $this->completeArgs($issued));

        $this->assertSame(1, DB::table('sp_attachments')->count());
        $this->assertCount(2, Storage::disk('local')->allFiles());
        $this->assertSame('one', Storage::disk('local')->get($this->row($first['id'])['path']));
    }

    public function test_complete_refused_while_another_completion_of_the_token_is_running(): void
    {
        $issued = $this->issued();
        // What a parallel completion that passed the token check and has not finished leaves behind.
        Cache::add('mcp-attachment-complete:' . hash('sha256', (string) $issued['upload_token']), true, 100);

        $this->assertToolError('File not found', 'attachment_complete_upload', $this->completeArgs($issued));

        $this->assertNoRows();
        $this->assertTrue(Storage::disk('local')->exists($issued['key']));
        $this->assertCount(1, Storage::disk('local')->allFiles());
    }

    public function test_complete_not_uploaded_yet_releases_the_token_for_a_retry(): void
    {
        $issued = $this->create();
        $this->assertToolError('File not found', 'attachment_complete_upload', $this->completeArgs($issued));

        Storage::disk('local')->put($issued['key'], 'hello');

        $this->assertSame(5, $this->complete($issued)['size']);
    }

    public function test_complete_copy_failure_releases_the_token_for_a_retry(): void
    {
        $issued = $this->issued();
        $real = Storage::disk('local');
        $disk = Mockery::mock(Filesystem::class);
        $disk->shouldReceive('exists')->andReturn(true);
        $disk->shouldReceive('size')->andReturn(5);
        $disk->shouldReceive('copy')->andReturn(false);
        $disk->shouldReceive('delete')->andReturn(true);
        Storage::set('local', $disk);
        $this->assertToolError('Upload failed.', 'attachment_complete_upload', $this->completeArgs($issued));

        Storage::set('local', $real);
        $this->assertSame(5, $this->complete($issued)['size']);
    }

    public function test_complete_marker_does_not_outlive_the_token(): void
    {
        $start = Carbon::parse('2026-12-05 10:00:00');
        Carbon::setTestNow($start);
        $issued = $this->issued();
        Carbon::setTestNow($start->copy()->addSeconds(600));
        $ttls = [];
        Cache::partialMock()->shouldReceive('add')->andReturnUsing(static function (string $key, mixed $value, mixed $ttl) use (&$ttls): bool {
            if (str_starts_with($key, 'mcp-attachment-complete:')) {
                $ttls[] = [$key, $ttl];
            }

            return true;
        });

        $this->complete($issued);

        $this->assertSame([['mcp-attachment-complete:' . hash('sha256', (string) $issued['upload_token']), 1200]], $ttls);
    }

    public function test_complete_a_successful_completion_keeps_the_marker(): void
    {
        $issued = $this->issued();
        $this->complete($issued);

        $this->assertFalse(Cache::add('mcp-attachment-complete:' . hash('sha256', (string) $issued['upload_token']), true, 10));
    }

    public function test_complete_fails_fast_before_any_copy_on_oversize_and_blocked_extension(): void
    {
        $over = $this->issued(str_repeat('a', self::MAX + 1));
        $blockedKey = 'attachments/private/' . date('Y/m/d') . '/44444444-4444-4444-8444-444444444444.php';
        Storage::disk('local')->put($blockedKey, 'plain');
        $expires = now()->addHour()->getTimestamp();
        $blocked = ['key' => $blockedKey, 'upload_token' => app(AttachmentPresignService::class)->issueUploadToken($blockedKey, 'local', self::TENANT_A, AttachmentToolSupport::uploadContext('private'), $expires), 'expires_at' => $expires];

        $disk = Mockery::mock(Filesystem::class);
        $disk->shouldReceive('exists')->andReturn(true);
        $disk->shouldReceive('size')->andReturn(self::MAX + 1, 5);
        $disk->shouldReceive('delete')->andReturn(true);
        $disk->shouldNotReceive('copy');
        $disk->shouldNotReceive('readStream');
        Storage::set('local', $disk);

        $this->assertToolError('File exceeds the maximum allowed size', 'attachment_complete_upload', $this->completeArgs($over));
        $this->assertToolError('File type not allowed for upload', 'attachment_complete_upload', $blocked);
    }

    public function test_complete_object_missing_is_refused(): void
    {
        $issued = $this->create();

        $this->assertToolError('File not found', 'attachment_complete_upload', $this->completeArgs($issued));
        $this->assertNoRows();
    }

    public function test_complete_sniffed_blocked_content_is_deleted_and_refused(): void
    {
        $issued = $this->issued("<?php echo 'x';", ['file_name' => 'harmless.txt']);

        $this->assertToolError('File type not allowed for upload', 'attachment_complete_upload', $this->completeArgs($issued));

        $this->assertNoRows();
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_complete_blocked_extension_key_is_deleted_and_refused(): void
    {
        // The tool never issues such a key; a token for one could only come from a changed block list.
        $key = 'attachments/private/' . date('Y/m/d') . '/33333333-3333-4333-8333-333333333333.php';
        Storage::disk('local')->put($key, 'plain');
        $expires = now()->addHour()->getTimestamp();
        $token = app(AttachmentPresignService::class)->issueUploadToken($key, 'local', self::TENANT_A, AttachmentToolSupport::uploadContext('private'), $expires);

        $this->assertToolError('File type not allowed for upload', 'attachment_complete_upload', ['key' => $key, 'upload_token' => $token, 'expires_at' => $expires]);

        $this->assertNoRows();
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_complete_size_boundary_at_the_module_limit(): void
    {
        $atLimit = $this->issued(str_repeat('a', self::MAX));
        $this->assertSame(self::MAX, $this->complete($atLimit)['size']);

        $over = $this->issued(str_repeat('a', self::MAX + 1));
        $this->assertToolError('File exceeds the maximum allowed size', 'attachment_complete_upload', $this->completeArgs($over));

        $this->assertSame(1, DB::table('sp_attachments')->count());
        $this->assertFalse(Storage::disk('local')->exists($over['key']));
        $this->assertCount(1, Storage::disk('local')->allFiles());
    }

    public function test_complete_empty_object_is_refused_and_deleted(): void
    {
        $issued = $this->issued('');

        $this->assertToolError('File not found', 'attachment_complete_upload', $this->completeArgs($issued));

        $this->assertNoRows();
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_complete_unauthorized_record_link_refused_and_nothing_claimed(): void
    {
        $issued = $this->issued();
        config(['attachments.access.record_authorizer' => static fn (): bool => false]);

        $this->assertRpcError(-32002, 'Forbidden', 'attachment_complete_upload', $this->completeArgs($issued, ['record_type' => 'users', 'record_id' => '9']));

        $this->assertNoRows();
        $this->assertTrue(Storage::disk('local')->exists($issued['key']));
    }

    public function test_complete_missing_record_and_folder_refused(): void
    {
        $issued = $this->issued();
        config(['attachments.access.validate_record_exists' => true, 'attachments.access.fail_unknown_record_tables' => true]);
        $this->assertToolError('Target record not found', 'attachment_complete_upload', $this->completeArgs($issued, ['record_type' => 'ghosts', 'record_id' => '1']));

        config(['attachments.access.validate_folder_exists' => true]);
        Schema::dropIfExists('sp_attachment_folders');
        Schema::create('sp_attachment_folders', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('tenant_id')->nullable();
            $table->string('name')->nullable();
            $table->string('scope')->nullable();
            $table->string('visibility')->nullable();
            $table->timestamps();
        });
        SchemaRegistryUtils::refresh();
        $this->assertToolError('Folder not found', 'attachment_complete_upload', $this->completeArgs($issued, ['folder_id' => '8a1c1f40-0000-4000-8000-000000000001']));

        $this->assertNoRows();
        $this->assertTrue(Storage::disk('local')->exists($issued['key']));
    }

    public function test_complete_hook_context_carries_no_storage_location(): void
    {
        config(['record.global_triggers' => ['afterCreate' => new RecordTableTriggerType(DirectUploadHookSpy::class, 'afterCreate')]]);
        $issued = $this->issued();

        $out = $this->complete($issued, ['record_type' => 'users', 'record_id' => '1']);
        $path = (string) $this->row($out['id'])['path'];

        $events = array_values(array_filter(DirectUploadHookSpy::$created, static fn (array $e): bool => 'sp_attachments' === $e['table']));
        $this->assertCount(1, $events);
        $this->assertSame($out['id'], $events[0]['context']['id']);
        $this->assertSame(self::TENANT_A, $events[0]['context']['tenant_id']);
        $keys = [];
        array_walk_recursive($events[0]['context'], static function (mixed $value, mixed $key) use (&$keys): void {
            $keys[] = (string) $key;
        });
        $this->assertNotContains('path', $keys);
        $this->assertNotContains('disk', $keys);
        $json = json_encode($events[0]['context'], JSON_THROW_ON_ERROR | JSON_PARTIAL_OUTPUT_ON_ERROR);
        foreach ([$path, $issued['key'], $issued['upload_token']] as $leak) {
            $this->assertStringNotContainsString($leak, $json);
            $this->assertStringNotContainsString($leak, (string) $events[0]['context']['response']->getContent());
        }
    }

    public function test_complete_a_failing_hook_does_not_undo_or_leak(): void
    {
        DirectUploadHookSpy::$fail = true;
        config(['record.global_triggers' => ['afterCreate' => new RecordTableTriggerType(DirectUploadHookSpy::class, 'afterCreate')]]);
        $issued = $this->issued();
        Log::spy();

        $response = $this->rpc('attachment_complete_upload', $this->completeArgs($issued));

        $this->assertFalse($response['result']['isError'] ?? false, json_encode($response, JSON_THROW_ON_ERROR));
        $this->assertSame(1, DB::table('sp_attachments')->count());
        $this->assertStringNotContainsString('secret-token-123', json_encode($response, JSON_THROW_ON_ERROR));
        Log::shouldHaveReceived('warning')->withArgs(static fn (string $message, array $context = []): bool => !str_contains(json_encode($context) ?: '', 'secret-token-123'))->atLeast()->once();
    }

    public function test_complete_logs_nothing_with_a_path_key_or_token(): void
    {
        Log::spy();
        $issued = $this->issued();

        $this->complete($issued);

        Log::shouldNotHaveReceived('warning');
        Log::shouldNotHaveReceived('info');
        Log::shouldNotHaveReceived('error');
    }

    public function test_complete_refusals_log_nothing_with_a_path_key_or_token(): void
    {
        $issued = $this->issued();
        $bad = $issued;
        $bad['upload_token'] = str_repeat('0', 64);
        Log::spy();

        $this->rpc('attachment_complete_upload', $this->completeArgs($bad));
        $this->rpc('attachment_complete_upload', $this->completeArgs($this->create()));

        Log::shouldNotHaveReceived('error');
        Log::shouldNotHaveReceived('warning');
    }

    public function test_complete_database_failure_gives_fixed_text_and_leaves_no_file(): void
    {
        $issued = $this->issued();
        Schema::drop('sp_attachments');
        Log::spy();

        $response = $this->rpc('attachment_complete_upload', $this->completeArgs($issued));

        $this->assertSame('Upload failed.', $response['result']['content'][0]['text']);
        $json = json_encode($response, JSON_THROW_ON_ERROR);
        foreach (['sp_attachments', 'SQLSTATE', 'attachments/private', 'local'] as $leak) {
            $this->assertStringNotContainsString($leak, $json);
        }

        $this->assertSame([], Storage::disk('local')->allFiles());
        Log::shouldHaveReceived('warning')->withArgs(static fn (string $message, array $context = []): bool => !str_contains(json_encode($context) ?: '', 'SQLSTATE'))->atLeast()->once();
    }

    public function test_complete_link_failure_rolls_back_the_row_and_removes_the_copy(): void
    {
        $issued = $this->issued();
        Schema::drop('sp_attachment_links');

        $this->assertToolError('Upload failed.', 'attachment_complete_upload', $this->completeArgs($issued, ['record_type' => 'users', 'record_id' => '1']));

        $this->assertSame(0, DB::table('sp_attachments')->count());
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_complete_unconfigured_disk_gives_fixed_text_without_naming_it(): void
    {
        $issued = $this->issued();
        config(['attachments.disk_private' => 'vault-of-secrets']);
        Log::spy();

        $response = $this->rpc('attachment_complete_upload', $this->completeArgs($issued));

        // The token binds the disk it was issued for, so a changed disk config refuses it before any storage call.
        $this->assertTrue($response['result']['isError'] ?? false);
        $this->assertStringNotContainsString('vault-of-secrets', json_encode($response, JSON_THROW_ON_ERROR));
        $this->assertNoRows();
    }

    public function test_complete_copy_failure_gives_fixed_text_without_the_driver_message(): void
    {
        $issued = $this->issued();
        $real = Storage::disk('local');
        $disk = Mockery::mock(Filesystem::class);
        $disk->shouldReceive('exists')->andReturn(true);
        $disk->shouldReceive('size')->andReturn(5);
        $disk->shouldReceive('copy')->andThrow(new RuntimeException('Unable to copy /var/www/secret/dir/file'));
        $disk->shouldReceive('delete')->andReturn(true);
        Storage::set('local', $disk);
        Log::spy();

        $response = $this->rpc('attachment_complete_upload', $this->completeArgs($issued));

        $this->assertSame('Upload failed.', $response['result']['content'][0]['text']);
        $this->assertStringNotContainsString('/var/www', json_encode($response, JSON_THROW_ON_ERROR));
        Log::shouldHaveReceived('warning')->withArgs(static fn (string $message, array $context = []): bool => !str_contains(json_encode($context) ?: '', '/var/www'))->atLeast()->once();
        $this->assertSame(0, DB::table('sp_attachments')->count());
        $this->assertNotNull($real);
    }

    public function test_complete_closes_the_sniff_stream(): void
    {
        $issued = $this->issued('hello');
        $stream = fopen('php://memory', 'r+');
        fwrite($stream, 'hello');
        rewind($stream);
        $real = Storage::disk('local');
        $disk = Mockery::mock(Filesystem::class);
        $disk->shouldReceive('exists')->andReturn(true);
        $disk->shouldReceive('size')->andReturn(5);
        $disk->shouldReceive('copy')->andReturn(true);
        $disk->shouldReceive('readStream')->andReturn($stream);
        $disk->shouldReceive('delete')->andReturn(true);
        Storage::set('local', $disk);

        $this->ok('attachment_complete_upload', $this->completeArgs($issued));

        $this->assertFalse(is_resource($stream), 'the sniff stream must be closed');
        $this->assertNotNull($real);
    }

    public function test_complete_unreadable_copy_is_refused_and_removed(): void
    {
        $issued = $this->issued('hello');
        $disk = Mockery::mock(Filesystem::class);
        $disk->shouldReceive('exists')->andReturn(true);
        $disk->shouldReceive('size')->andReturn(5);
        $disk->shouldReceive('copy')->andReturn(true);
        $disk->shouldReceive('readStream')->andReturn(null);
        $disk->shouldReceive('delete')->atLeast()->twice()->andReturn(true);
        Storage::set('local', $disk);

        $this->assertToolError('Upload failed.', 'attachment_complete_upload', $this->completeArgs($issued));
        $this->assertSame(0, DB::table('sp_attachments')->count());
    }

    public function test_complete_audit_row_is_written(): void
    {
        $issued = $this->issued();

        $out = $this->complete($issued);

        $this->assertSame(1, DB::table('sp_audit_logs')->where('entity_id', $out['id'])->count());
    }
}
