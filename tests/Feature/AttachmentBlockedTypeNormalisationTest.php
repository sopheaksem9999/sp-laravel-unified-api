<?php

declare(strict_types=1);

namespace Sopheak\Core\Tests\Feature;

use Illuminate\Auth\GenericUser;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Sopheak\Core\Services\AttachmentStorageService;
use Sopheak\Core\Services\McpServerService;
use Sopheak\Core\Tests\TestCase;
use Sopheak\Core\Utilities\SchemaRegistryUtils;

/**
 * The declared content type is normalised (cut at the first `;`, ASCII whitespace trimmed, lowercased)
 * before the blocked-type comparison, so a parameterised, padded or upper-case spelling of a blocked
 * type is refused. The block lists themselves are unchanged and the comparison stays exact.
 */
class AttachmentBlockedTypeNormalisationTest extends TestCase
{
    private const string TENANT_A = 'tenant-a';

    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);

        $app['config']->set('record.id_type', 'uuid');
        $attachments = require __DIR__ . '/../../config/sp-attachments.php';
        $app['config']->set('attachments.tables', $attachments['tables']);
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

        Storage::fake('local');
        Storage::fake('public');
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
        request()->attributes->set('resolved_tenant_id', self::TENANT_A);
    }

    private function storage(): AttachmentStorageService
    {
        return app(AttachmentStorageService::class);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function blockedSpellings(): array
    {
        return [
            'parameter' => ['text/x-php; charset=utf-8'],
            'parameter without space' => ['text/x-php;charset=utf-8'],
            'bare semicolon' => ['text/x-php;'],
            'padded' => [' text/x-php'],
            'padded both sides' => ["\t text/x-php \r\n"],
            'upper case padded' => [' TEXT/X-PHP '],
            'sh with parameter' => ['application/x-sh;x=y'],
            'csh space before semicolon' => ['application/x-csh ; q=1'],
            'sniffed shape with parameter' => ['text/x-php; charset=us-ascii'],
        ];
    }

    #[DataProvider('blockedSpellings')]
    public function test_parameterised_blocked_type_is_blocked(string $type): void
    {
        $this->assertTrue($this->storage()->isBlockedUpload('txt', $type));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function nearMisses(): array
    {
        return [
            'text/x-phpx' => ['text/x-phpx'],
            'application/x-cshz' => ['application/x-cshz'],
            'text/plain with parameter' => ['text/plain; charset=utf-8'],
            'application/x-phps' => ['application/x-phps'],
            'parameter only' => ['; text/x-php'],
            'interior space' => ['text/x -php'],
        ];
    }

    #[DataProvider('nearMisses')]
    public function test_near_misses_stay_allowed(string $type): void
    {
        $this->assertFalse($this->storage()->isBlockedUpload('txt', $type));
    }

    public function test_empty_type_behaves_as_before(): void
    {
        $this->assertFalse($this->storage()->isBlockedUpload('txt', ''));
        $this->assertFalse($this->storage()->isBlockedUpload('txt', '   '));
        $this->assertFalse($this->storage()->isBlockedUpload('txt', ';'));
        $this->assertTrue($this->storage()->isBlockedUpload('php', ''));
        $this->assertTrue($this->storage()->isBlockedUpload('php', 'text/plain; charset=utf-8'));
    }

    public function test_extension_handling_is_unchanged(): void
    {
        $this->assertFalse($this->storage()->isBlockedUpload('txt', 'text/plain'));
        $this->assertTrue($this->storage()->isBlockedUpload('sh', 'text/plain'));
    }

    public function test_allowed_extensions_list_still_applies_with_a_parameterised_type(): void
    {
        config(['attachments.allowed_extensions' => ['txt']]);

        $this->assertFalse($this->storage()->isBlockedUpload('txt', 'text/plain; charset=utf-8'));
        $this->assertTrue($this->storage()->isBlockedUpload('png', 'text/plain; charset=utf-8'));
    }

    /**
     * @param array<string, mixed> $arguments
     * @return array<string, mixed>
     */
    private function rpc(string $tool, array $arguments): array
    {
        return (new McpServerService())->handleRequest(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => $arguments]]);
    }

    public function test_mcp_create_upload_url_refuses_parameterised_blocked_type(): void
    {
        foreach (['text/x-php; charset=utf-8', ' text/x-php', 'application/x-sh;x=y'] as $type) {
            $response = $this->rpc('attachment_create_upload_url', ['file_name' => 'note.txt', 'content_type' => $type, 'size' => 5]);

            $this->assertTrue($response['result']['isError'] ?? false, json_encode($response, JSON_THROW_ON_ERROR));
            $this->assertSame('File type not allowed for upload', $response['result']['content'][0]['text']);
        }
    }

    public function test_mcp_upload_refuses_php_bytes_under_a_harmless_name(): void
    {
        $response = $this->rpc('attachment_upload', ['file_name' => 'harmless.txt', 'content_base64' => base64_encode('<?php echo 1;')]);

        $this->assertTrue($response['result']['isError'] ?? false, json_encode($response, JSON_THROW_ON_ERROR));
        $this->assertSame('File type not allowed for upload', $response['result']['content'][0]['text']);
    }
}
