<?php

declare(strict_types=1);

namespace Sopheak\Core\Tests\Feature;

use DateTimeInterface;
use Illuminate\Auth\GenericUser;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Sopheak\Core\Contracts\Attachment\AttachmentMultipartDriver;
use Sopheak\Core\Enums\RecordColumnTypeEnum;
use Sopheak\Core\Services\AttachmentPresignService;
use Sopheak\Core\Services\AttachmentStorageService;
use Sopheak\Core\Services\McpServerService;
use Sopheak\Core\Services\RecordConfigService;
use Sopheak\Core\Tests\TestCase;
use Sopheak\Core\Types\RecordColumnType;
use Sopheak\Core\Utilities\SchemaRegistryUtils;

/** Counts multipart starts so a refusal can be shown to have started nothing. */
class BlockTestMultipartDriver implements AttachmentMultipartDriver
{
    public static int $created = 0;

    public function supports(FilesystemAdapter $disk): bool
    {
        return true;
    }

    /**
     * @return array<string, string>
     */
    public function createMultipartUpload(FilesystemAdapter $disk, string $path, ?string $contentType): array
    {
        ++self::$created;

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
        return ['content_type' => 'text/plain', 'content_length' => 12];
    }

    public function abortMultipart(FilesystemAdapter $disk, string $path, string $uploadId): void
    {
    }
}

/** A block rule both entry points must ask: it refuses the made-up extension "zzz" and records every call. */
class OneRuleStorageService extends AttachmentStorageService
{
    /** @var list<string> */
    public static array $asked = [];

    public function isBlockedUpload(string $extension, string $mimeType): bool
    {
        self::$asked[] = $extension;

        return 'zzz' === $extension || parent::isBlockedUpload($extension, $mimeType);
    }
}

/**
 * The HTTP direct-upload functions (create-upload-url, complete-upload, create-multipart-upload,
 * complete-multipart-upload) refuse a blocked type with the multipart-form `upload` action's refusal, as the MCP
 * tools already do, and never leave a blocked object stored or a row behind.
 */
class AttachmentHttpDirectUploadBlockTest extends TestCase
{
    private const string TENANT = 'tenant-a';

    private const string PHP_BYTES = '<?php system($_GET["c"]); ?>';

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
        $app['config']->set('attachments.direct_upload.enabled', true);
        $app['config']->set('record.enable_tenant_id', true);
        $app['config']->set('record.mcp.enabled', true);
        $app['config']->set('record.mcp.read_only', false);
        $app['config']->set('record.mcp.attachments.enabled', true);
    }

    protected function setUp(): void
    {
        parent::setUp();

        BlockTestMultipartDriver::$created = 0;
        OneRuleStorageService::$asked = [];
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

        config(['record.authorization' => fn (mixed $user, string $permission): bool => in_array($permission, ['view:attachment', 'create:attachment'], true)]);
        auth('api')->setUser(new GenericUser(['id' => 7]));
        $this->app->bind(AttachmentMultipartDriver::class, BlockTestMultipartDriver::class);
    }

    private function uri(string $function): string
    {
        $rpc = RecordConfigService::rpcPrefix();

        return '/' . RecordConfigService::apiPrefix() . '/sp_attachments/' . ('' !== $rpc ? $rpc . '/' : '') . $function;
    }

    /**
     * @param array<string, mixed> $body
     */
    private function send(string $function, array $body): TestResponse
    {
        return $this->post($this->uri($function), $body, ['X-Tenant-ID' => self::TENANT, 'Accept' => 'application/json']);
    }

    private function assertRefusedLikeUpload(TestResponse $response): void
    {
        $upload = $this->send('upload', ['file' => UploadedFile::fake()->create('x.php', 1, 'application/x-php'), 'visibility' => 'private']);
        $this->assertSame(422, $upload->getStatusCode(), (string) $upload->getContent());
        $this->assertSame(422, $response->getStatusCode(), (string) $response->getContent());
        $this->assertSame($upload->json('message'), $response->json('message'));
        $this->assertSame($upload->json('error_code'), $response->json('error_code'));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function blockedDeclarations(): array
    {
        return [
            'php extension' => ['a.php', 'text/plain'],
            'sh extension' => ['a.sh', 'text/plain'],
            'php type with parameters' => ['a.txt', 'text/x-php; charset=utf-8'],
            'padded upper-case php type' => ['a.txt', ' TEXT/X-PHP '],
        ];
    }

    #[DataProvider('blockedDeclarations')]
    public function test_create_upload_url_refuses_blocked_extension_and_type(string $filename, string $type): void
    {
        $presign = Mockery::spy(AttachmentPresignService::class);
        $this->app->instance(AttachmentPresignService::class, $presign);

        $response = $this->send('create-upload-url', ['filename' => $filename, 'content_type' => $type]);

        $this->assertRefusedLikeUpload($response);
        $presign->shouldNotHaveReceived('issueUploadToken');
        $presign->shouldNotHaveReceived('presignedUploadUrl');
        $presign->shouldNotHaveReceived('supportsPresignedUploads');
    }

    #[DataProvider('blockedDeclarations')]
    public function test_create_multipart_upload_refuses_blocked(string $filename, string $type): void
    {
        $response = $this->send('create-multipart-upload', ['filename' => $filename, 'content_type' => $type, 'visibility' => 'private']);

        $this->assertRefusedLikeUpload($response);
        $this->assertSame(0, BlockTestMultipartDriver::$created, 'no multipart upload was started');
    }

    /**
     * @return array<string, mixed>
     */
    private function issuedUpload(string $filename = 'a.txt'): array
    {
        $issued = $this->send('create-upload-url', ['filename' => $filename, 'content_type' => 'text/plain']);
        $this->assertSame(200, $issued->getStatusCode(), (string) $issued->getContent());

        return (array) $issued->json('data');
    }

    /**
     * A key with the given extension and a token the server would have issued for it.
     *
     * @return array{key: string, upload_id: string, upload_token: string, expires_at: int}
     */
    private function forgedKey(string $extension, string $uploadId = ''): array
    {
        $key = 'attachments/private/' . date('Y/m/d') . '/' . Str::uuid() . ('' === $extension ? '' : '.' . $extension);
        $expires = time() + 600;
        $token = app(AttachmentPresignService::class)->issueUploadToken($key, 'local', self::TENANT, $uploadId, $expires);

        return ['key' => $key, 'upload_id' => $uploadId, 'upload_token' => $token, 'expires_at' => $expires];
    }

    private function assertNothingKept(string $key): void
    {
        $this->assertFalse(Storage::disk('local')->exists($key), 'the blocked object was deleted');
        $this->assertSame(0, DB::table('sp_attachments')->count(), 'no attachment row');
    }

    public function test_complete_upload_refuses_posted_file_that_sniffs_blocked(): void
    {
        $issued = $this->issuedUpload();

        $response = $this->send('complete-upload', [
            'key' => $issued['key'], 'upload_token' => $issued['upload_token'], 'expires_at' => $issued['expires_at'], 'visibility' => 'private',
            'file' => UploadedFile::fake()->createWithContent('a.txt', self::PHP_BYTES),
        ]);

        $this->assertRefusedLikeUpload($response);
        $this->assertNothingKept($issued['key']);
    }

    public function test_complete_upload_refuses_stored_object_that_sniffs_blocked(): void
    {
        $issued = $this->issuedUpload();
        Storage::disk('local')->put($issued['key'], self::PHP_BYTES);

        $response = $this->send('complete-upload', ['key' => $issued['key'], 'upload_token' => $issued['upload_token'], 'expires_at' => $issued['expires_at'], 'visibility' => 'private']);

        $this->assertRefusedLikeUpload($response);
        $this->assertNothingKept($issued['key']);
    }

    public function test_complete_upload_refuses_blocked_key_extension(): void
    {
        $forged = $this->forgedKey('php');
        Storage::disk('local')->put($forged['key'], 'just text');

        $response = $this->send('complete-upload', ['key' => $forged['key'], 'upload_token' => $forged['upload_token'], 'expires_at' => $forged['expires_at'], 'visibility' => 'private']);

        $this->assertRefusedLikeUpload($response);
        $this->assertNothingKept($forged['key']);
    }

    public function test_complete_multipart_upload_refuses_blocked_key_extension(): void
    {
        $forged = $this->forgedKey('php', 'fake-upload');
        Storage::disk('local')->put($forged['key'], 'just text');

        $response = $this->send('complete-multipart-upload', $forged + ['visibility' => 'private', 'parts' => [['part_number' => 1, 'etag' => '"e"']]]);

        $this->assertRefusedLikeUpload($response);
        $this->assertNothingKept($forged['key']);
    }

    public function test_complete_multipart_upload_refuses_stored_object_that_sniffs_blocked(): void
    {
        $forged = $this->forgedKey('txt', 'fake-upload');
        Storage::disk('local')->put($forged['key'], self::PHP_BYTES);

        $response = $this->send('complete-multipart-upload', $forged + ['visibility' => 'private', 'parts' => [['part_number' => 1, 'etag' => '"e"']]]);

        $this->assertRefusedLikeUpload($response);
        $this->assertNothingKept($forged['key']);
    }

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function legitimateFiles(): array
    {
        return [
            'png' => ['a.png', 'image/png', "\x89PNG\r\n\x1a\n" . str_repeat("\0", 64)],
            'pdf' => ['a.pdf', 'application/pdf', "%PDF-1.4\n1 0 obj\n<<>>\nendobj\n%%EOF"],
            'txt' => ['a.txt', 'text/plain', 'hello world'],
        ];
    }

    #[DataProvider('legitimateFiles')]
    public function test_legitimate_direct_upload_unchanged(string $filename, string $type, string $bytes): void
    {
        $issued = $this->issuedUpload($filename);
        $completed = $this->send('complete-upload', [
            'key' => $issued['key'], 'upload_token' => $issued['upload_token'], 'expires_at' => $issued['expires_at'], 'visibility' => 'private',
            'file' => UploadedFile::fake()->createWithContent($filename, $bytes),
        ]);
        $this->assertSame(200, $completed->getStatusCode(), (string) $completed->getContent());
        $this->assertSame(1, DB::table('sp_attachments')->count());
        $this->assertSame($bytes, Storage::disk('local')->get($issued['key']));

        $multipart = $this->send('create-multipart-upload', ['filename' => $filename, 'content_type' => $type, 'visibility' => 'private']);
        $this->assertSame(200, $multipart->getStatusCode(), (string) $multipart->getContent());
        $created = (array) $multipart->json('data');
        Storage::disk('local')->put($created['key'], $bytes);
        $done = $this->send('complete-multipart-upload', [
            'key' => $created['key'], 'upload_id' => $created['upload_id'], 'upload_token' => $created['upload_token'], 'expires_at' => $created['expires_at'],
            'visibility' => 'private', 'parts' => [['part_number' => 1, 'etag' => '"e"']],
        ]);
        $this->assertSame(200, $done->getStatusCode(), (string) $done->getContent());
        $this->assertSame(2, DB::table('sp_attachments')->count());
        $this->assertSame($bytes, Storage::disk('local')->get($created['key']), 'a legitimate object is kept');
    }

    public function test_blocked_key_extension_is_refused_even_when_the_object_cannot_be_read(): void
    {
        // The multipart driver reports metadata for an object that is not on the disk: only the key is known.
        $forged = $this->forgedKey('php', 'fake-upload');

        $response = $this->send('complete-multipart-upload', $forged + ['visibility' => 'private', 'parts' => [['part_number' => 1, 'etag' => '"e"']]]);

        $this->assertRefusedLikeUpload($response);
        $this->assertSame(0, DB::table('sp_attachments')->count());
    }

    #[DataProvider('blockedDeclarations')]
    public function test_create_functions_check_permission_before_the_type(string $filename, string $type): void
    {
        config(['record.authorization' => fn (): bool => false]);
        $presign = Mockery::spy(AttachmentPresignService::class);
        $this->app->instance(AttachmentPresignService::class, $presign);

        foreach (['create-upload-url', 'create-multipart-upload'] as $function) {
            $response = $this->send($function, ['filename' => $filename, 'content_type' => $type, 'visibility' => 'private']);

            $this->assertSame(403, $response->getStatusCode(), $function . ': ' . $response->getContent());
            $this->assertSame('Forbidden', $response->json('message'), $function);
        }

        $presign->shouldNotHaveReceived('issueUploadToken');
        $presign->shouldNotHaveReceived('presignedUploadUrl');
        $this->assertSame(0, BlockTestMultipartDriver::$created);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function blockedDisplayNames(): array
    {
        return ['php' => ['evil.php'], 'exe upper-case' => ['EVIL.EXE'], 'with a path' => ['../x/evil.sh']];
    }

    #[DataProvider('blockedDisplayNames')]
    public function test_complete_upload_refuses_blocked_display_filename(string $displayName): void
    {
        $issued = $this->issuedUpload();

        $response = $this->send('complete-upload', [
            'key' => $issued['key'], 'upload_token' => $issued['upload_token'], 'expires_at' => $issued['expires_at'], 'visibility' => 'private',
            'filename' => $displayName, 'file' => UploadedFile::fake()->createWithContent('a.txt', 'harmless text'),
        ]);

        $this->assertRefusedLikeUpload($response);
        $this->assertNothingKept($issued['key']);
    }

    #[DataProvider('blockedDisplayNames')]
    public function test_complete_multipart_upload_refuses_blocked_display_filename(string $displayName): void
    {
        $forged = $this->forgedKey('txt', 'fake-upload');
        Storage::disk('local')->put($forged['key'], 'harmless text');

        $response = $this->send('complete-multipart-upload', $forged + ['visibility' => 'private', 'filename' => $displayName, 'parts' => [['part_number' => 1, 'etag' => '"e"']]]);

        $this->assertRefusedLikeUpload($response);
        $this->assertNothingKept($forged['key']);
    }

    public function test_legitimate_display_filename_is_kept(): void
    {
        $issued = $this->issuedUpload('photo.png');
        $response = $this->send('complete-upload', [
            'key' => $issued['key'], 'upload_token' => $issued['upload_token'], 'expires_at' => $issued['expires_at'], 'visibility' => 'private',
            'filename' => 'holiday photo.PNG', 'file' => UploadedFile::fake()->createWithContent('a.txt', 'harmless text'),
        ]);

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        $this->assertSame('holiday photo.PNG', DB::table('sp_attachments')->value('filename'));
    }

    public function test_http_and_mcp_refusal_use_one_check(): void
    {
        $this->app->bind(AttachmentStorageService::class, OneRuleStorageService::class);

        $http = $this->send('create-upload-url', ['filename' => 'a.zzz', 'content_type' => 'text/plain']);
        $this->assertSame(422, $http->getStatusCode(), (string) $http->getContent());
        $this->assertContains('zzz', OneRuleStorageService::$asked);

        OneRuleStorageService::$asked = [];
        request()->attributes->set('resolved_tenant_id', self::TENANT);
        $mcp = (new McpServerService())->handleRequest(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'attachment_create_upload_url', 'arguments' => ['file_name' => 'a.zzz', 'content_type' => 'text/plain', 'size' => 5]]]);
        $this->assertTrue($mcp['result']['isError'] ?? false, json_encode($mcp, JSON_THROW_ON_ERROR));
        $this->assertSame($http->json('message'), $mcp['result']['content'][0]['text']);
        $this->assertContains('zzz', OneRuleStorageService::$asked);
    }
}
