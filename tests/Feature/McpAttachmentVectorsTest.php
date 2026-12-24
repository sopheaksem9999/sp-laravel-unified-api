<?php

declare(strict_types=1);

namespace Sopheak\Core\Tests\Feature;

use DateTimeInterface;
use Illuminate\Auth\GenericUser;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Sopheak\Core\Mcp\McpPrincipal;
use Sopheak\Core\Services\AttachmentPresignService;
use Sopheak\Core\Services\AttachmentStorageService;
use Sopheak\Core\Services\McpServerService;
use Sopheak\Core\Tests\TestCase;
use Sopheak\Core\Types\RecordTableType;
use Sopheak\Core\Utilities\SchemaRegistryUtils;

/** A presign service for a disk that can presign (the fake local disk cannot). */
class VectorsPresignService extends AttachmentPresignService
{
    public function supportsPresignedUploads(string $disk): bool
    {
        return true;
    }

    /**
     * @return array<string, string|array<string, string[]>>
     */
    public function presignedUploadUrl(string $disk, string $path, ?string $contentType, DateTimeInterface $expiresAt): array
    {
        return ['url' => 'https://bucket.example/' . $path . '?X-Amz-Signature=sig', 'headers' => ['Content-Type' => [(string) $contentType]]];
    }
}

/**
 * Replays tests/Fixtures/mcp-attachment-vectors.json through the MCP server.
 *
 * The fixture is language neutral and is copied byte for byte by the Rust crate: it holds symbolic setup steps
 * (documented in its `setup_vocabulary`) that each implementation turns into its own fixtures. This class is the
 * PHP interpreter of those steps.
 */
class McpAttachmentVectorsTest extends TestCase
{
    private const string FIXTURE = __DIR__ . '/../Fixtures/mcp-attachment-vectors.json';

    private const string CLOCK = '2026-06-01T12:00:00Z';

    private const string TENANT_A = 'tenant-a';

    /** @var list<string> */
    private array $granted = [];

    /** @var array<string, array<string, mixed>> */
    private array $refs = [];

    /** @var array<string, mixed> */
    private array $fixture = [];

    /**
     * @return array<string, mixed>
     */
    private static function load(): array
    {
        $fixture = json_decode((string) file_get_contents(self::FIXTURE), true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($fixture)) {
            throw new RuntimeException('Bad vectors fixture.');
        }

        return $fixture;
    }

    /**
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function vectors(): array
    {
        $cases = [];
        foreach (self::load()['vectors'] as $vector) {
            // A matrix vector expands to one case per entry of "cases": same tool and setup, the case's arguments
            // merged over base_arguments, the case's expectation.
            foreach ($vector['cases'] ?? [] as $case) {
                $expanded = ['name' => $vector['name'] . '/' . $case['label'], 'tool' => $vector['tool'], 'setup' => $vector['setup'] ?? [], 'arguments' => $case['arguments'] + $vector['base_arguments'], 'expect' => $case['expect']];
                $cases[$expanded['name']] = [$expanded];
            }

            if (!isset($vector['cases'])) {
                $cases[$vector['name']] = [$vector];
            }
        }

        return $cases;
    }

    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);

        $settings = self::load()['settings'];
        $app['config']->set('record.id_type', 'uuid');
        $attachments = require __DIR__ . '/../../config/sp-attachments.php';
        $app['config']->set('attachments.tables', $attachments['tables']);
        $app['config']->set('attachments.enabled', true);
        $app['config']->set('attachments.max_upload_size', $settings['max_upload_size_kb']);
        $app['config']->set('attachments.preview_url_enabled', $settings['preview_url_enabled']);
        $app['config']->set('attachments.direct_upload.enabled', $settings['direct_upload_enabled']);
        $app['config']->set('attachments.direct_upload.presign_ttl_seconds', $settings['direct_upload_presign_ttl_seconds']);
        $app['config']->set('record.enable_tenant_id', $settings['tenancy_enabled']);
        $app['config']->set('record.mcp.enabled', true);
        $app['config']->set('record.mcp.read_only', $settings['read_only']);
        $app['config']->set('record.mcp.attachments.enabled', $settings['attachments_mcp_enabled']);
        $app['config']->set('record.mcp.attachments.max_inline_read_bytes', $settings['max_inline_read_bytes']);
        $app['config']->set('record.mcp.attachments.max_inline_upload_bytes', $settings['max_inline_upload_bytes']);
        $app['config']->set('record.mcp.attachments.scopes', $settings['scopes']);
        $app['config']->set('audit.enabled', false);
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->fixture = self::load();
        $this->refs = [];
        Carbon::setTestNow(self::CLOCK);
        Storage::fake('local');
        Storage::fake('public');
        $this->app->bind(AttachmentPresignService::class, VectorsPresignService::class);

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
        Schema::dropIfExists('sp_attachment_folders');
        Schema::create('sp_attachment_folders', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('tenant_id')->nullable();
            $table->string('name');
            $table->string('parent_id')->nullable();
            $table->string('scope');
            $table->string('visibility');
            $table->timestamps();
        });
        SchemaRegistryUtils::refresh();

        $this->granted = ['view:attachment', 'create:attachment', 'delete:attachment'];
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
     * @param array<string, mixed> $vector
     */
    #[DataProvider('vectors')]
    public function test_vector(array $vector): void
    {
        foreach ($vector['setup'] ?? [] as $step) {
            $this->applyStep((string) $step);
        }

        $response = $this->callTool($vector['tool'], $this->resolve($vector['arguments']));
        $this->assertExpected($vector['name'], $this->resolve($vector['expect']), $response);
    }

    public function test_fixture_is_well_formed_and_covers_every_tool_and_the_spec_list(): void
    {
        $names = array_column($this->fixture['vectors'], 'name');
        $this->assertSame($names, array_values(array_unique($names)), 'vector names must be unique');
        $expanded = array_keys(self::vectors());
        $this->assertSame($expanded, array_values(array_unique($expanded)), 'case names must be unique');
        $this->assertGreaterThanOrEqual(31 + 10 + 5, count(array_filter($expanded, static fn (string $n): bool => str_starts_with($n, 'block_list_'))));
        $this->assertSame(1, $this->fixture['version']);

        $tools = array_values(array_unique(array_column($this->fixture['vectors'], 'tool')));
        sort($tools);
        $this->assertSame(['attachment_complete_upload', 'attachment_create_upload_url', 'attachment_delete', 'attachment_folder_create', 'attachment_folder_list', 'attachment_get', 'attachment_list', 'attachment_move', 'attachment_read', 'attachment_upload'], $tools);

        foreach ([
            'get_unknown_argument', 'get_bad_uuid', 'list_record_type_without_record_id', 'read_offset_beyond_size', 'read_length_above_cap',
            'upload_invalid_base64', 'upload_oversize_base64_rejected', 'upload_blocked_extension', 'upload_declared_type_lying_about_content_is_blocked',
            'get_flag_off', 'get_no_attachment_scope', 'get_other_tenants_id', 'get_without_view_permission', 'list_limit_0', 'list_limit_101',
            'list_limit_100_ok', 'read_size_equal_to_cap_is_inline', 'read_size_cap_plus_one_is_url', 'upload_empty_base64',
            'complete_upload_expired_token', 'complete_upload_tampered_token', 'complete_upload_replayed_token',
            'create_upload_url_direct_upload_disabled', 'upload_read_only_mode', 'read_offset_equal_to_size',
        ] as $required) {
            $this->assertContains($required, $names);
        }

        foreach (self::vectors() as [$vector]) {
            $expect = array_keys($vector['expect']);
            $this->assertNotSame([], array_intersect($expect, ['error_code', 'is_error', 'result_keys']), $vector['name']);
        }
    }

    // --- setup steps -------------------------------------------------------

    private function applyStep(string $step): void
    {
        $parts = explode(':', $step);
        match (true) {
            'attachment' === $parts[0] => $this->createAttachment($parts[1]),
            'folder' === $parts[0] => $this->createFolder($parts[1]),
            'permissions:grant:update' === $step => $this->granted[] = 'update:attachment',
            'config:flag_off' === $step => config(['record.mcp.attachments.enabled' => false]),
            'config:read_only' === $step => config(['record.mcp.read_only' => true]),
            'config:direct_upload_off' === $step => config(['attachments.direct_upload.enabled' => false]),
            'config:preview_url_off' === $step => config(['attachments.preview_url_enabled' => false]),
            'permissions' === $parts[0] && 'revoke' === $parts[1] => $this->granted = array_values(array_diff($this->granted, [$parts[2] . ':attachment'])),
            'principal' === $parts[0] => request()->attributes->set(McpPrincipal::ATTRIBUTE, new McpPrincipal(scopes: explode(',', substr($step, strlen('principal:scopes='))), rateLimitKey: 'key-1')),
            'caller:none' === $step => auth('api')->forgetUser(),
            'caller' === $parts[0] && 'user' === $parts[1] => auth('api')->setUser(new GenericUser(['id' => (int) $parts[2], 'name' => 'Agent'])),
            'tenant' === $parts[0] => request()->attributes->set('resolved_tenant_id', $parts[1]),
            'clock' === $parts[0] && 'advance_seconds' === $parts[1] => Carbon::setTestNow(Carbon::now()->addSeconds((int) $parts[2])),
            'upload' === $parts[0] => $this->upload($parts),
            'exposure' === $parts[0] => $this->exposure($parts[1]),
            'storage:private_disk_unavailable' === $step => $this->unavailableDisk(),
            default => throw new RuntimeException('Unknown setup step: ' . $step),
        };
    }

    private function createFolder(string $name): void
    {
        $spec = $this->fixture['setup_vocabulary']['folders'][$name] ?? throw new RuntimeException('Unknown folder: ' . $name);
        DB::table('sp_attachment_folders')->insert(['id' => $spec['id'], 'tenant_id' => $spec['tenant'], 'name' => $spec['name'], 'scope' => 'internal', 'visibility' => 'private']);
    }

    private function exposure(string $how): void
    {
        // The config object is the source the schema registry is rebuilt from.
        $table = config('attachments.tables')['sp_attachments'];
        $this->assertInstanceOf(RecordTableType::class, $table);

        match (true) {
            'hidden' === $how => $table->mcp = false,
            'allowlist' === $how => config(['record.mcp.mode' => 'allowlist']),
            'allowlist_opt_in' === $how => $this->optIn($table),
            str_starts_with($how, 'actions=') => $table->mcpActions = explode(',', substr($how, strlen('actions='))),
            default => throw new RuntimeException('Unknown exposure step: ' . $how),
        };

        SchemaRegistryUtils::refresh();
    }

    private function optIn(RecordTableType $table): void
    {
        config(['record.mcp.mode' => 'allowlist']);
        $table->mcp = true;
    }

    private function unavailableDisk(): void
    {
        config(['attachments.disk_private' => 'unconfigured-disk']);
        $this->app->bind(AttachmentPresignService::class, AttachmentPresignService::class);
    }

    private function createAttachment(string $name): void
    {
        $spec = $this->fixture['setup_vocabulary']['attachments'][$name] ?? throw new RuntimeException('Unknown attachment: ' . $name);
        $bytes = $this->bytes($spec['content']);
        $path = 'attachments/private/' . $spec['id'] . '.bin';
        Storage::disk('local')->put($path, $bytes);

        $timeout = isset($spec['temp_timeout_seconds_from_clock']) ? Carbon::now()->addSeconds((int) $spec['temp_timeout_seconds_from_clock'])->toDateTimeString() : null;
        DB::table('sp_attachments')->insert([
            'id' => $spec['id'],
            'tenant_id' => $spec['tenant'],
            'title' => $spec['title'],
            'disk' => 'local',
            'path' => $path,
            'filename' => $spec['file_name'],
            'mime_type' => $spec['mime_type'],
            'size' => strlen($bytes),
            'visibility' => $spec['visibility'],
            'temp_timeout' => $timeout,
            'created_at' => '2026-01-01 10:00:00',
            'updated_at' => '2026-01-01 10:00:00',
        ]);

        if (isset($spec['link'])) {
            DB::table('sp_attachment_links')->insert($spec['link'] + ['tenant_id' => $spec['tenant'], 'attachment_id' => $spec['id']]);
        }
    }

    /**
     * @param list<string> $parts
     */
    private function upload(array $parts): void
    {
        [, $kind, $ref] = $parts;
        if ('into_folder' === $kind) {
            $folder = $this->fixture['setup_vocabulary']['folders'][$ref]['id'];
            $response = $this->callTool('attachment_upload', ['file_name' => $parts[3], 'content_base64' => base64_encode('hello'), 'folder_id' => $folder, 'replace_old' => 'replace_old' === ($parts[4] ?? '')]);
            $this->assertSame(false, $response['result']['isError'] ?? (isset($response['result']) ? false : null), 'setup upload failed: ' . json_encode($response, JSON_THROW_ON_ERROR));

            return;
        }

        $bytes = isset($parts[3]) && 'into_folder' !== $parts[1] ? $this->bytes($this->fixture['setup_vocabulary']['upload_contents'][$parts[3]]) : null;

        if ('put_again' === $kind) {
            Storage::disk('local')->put($this->refs[$ref]['key'], (string) $bytes);

            return;
        }

        if ('complete_attempt' === $kind) {
            $issued = $this->refs[$ref];
            $this->callTool('attachment_complete_upload', ['key' => $issued['key'], 'upload_token' => $issued['upload_token'], 'expires_at' => $issued['expires_at']]);

            return;
        }

        if ('completed' === $kind) {
            $issued = $this->refs[$ref];
            $response = $this->callTool('attachment_complete_upload', ['key' => $issued['key'], 'upload_token' => $issued['upload_token'], 'expires_at' => $issued['expires_at']]);
            $this->assertFalse($response['result']['isError'] ?? false, 'setup completion failed: ' . json_encode($response, JSON_THROW_ON_ERROR));

            return;
        }

        if ('issued_http' === $kind) {
            $key = app(AttachmentStorageService::class)->generateStoragePath('private', 'txt');
            $expires = Carbon::now()->addMinutes(30)->getTimestamp();
            $issued = ['key' => $key, 'expires_at' => $expires, 'upload_token' => app(AttachmentPresignService::class)->issueUploadToken($key, 'local', self::TENANT_A, '', $expires)];
        } else {
            $response = $this->callTool('attachment_create_upload_url', ['file_name' => 'upload.txt', 'content_type' => 'text/plain', 'size' => 1]);
            $this->assertArrayHasKey('result', $response, json_encode($response, JSON_THROW_ON_ERROR));
            $issued = $response['result']['structuredContent'];
        }

        if ('issued_without_put' !== $kind) {
            Storage::disk('local')->put($issued['key'], (string) $bytes);
        }

        $token = (string) $issued['upload_token'];
        $issued['upload_token_tampered'] = substr($token, 0, -1) . (str_ends_with($token, 'A') ? 'B' : 'A');
        $issued['expires_at_plus_1'] = (int) $issued['expires_at'] + 1;
        $this->refs[$ref] = $issued;
    }

    /**
     * @param array<string, mixed> $content
     */
    private function bytes(array $content): string
    {
        if (isset($content['utf8'])) {
            return (string) $content['utf8'];
        }

        if (isset($content['base64'])) {
            return (string) base64_decode((string) $content['base64'], true);
        }

        return str_repeat((string) $content['repeat'], (int) $content['times']);
    }

    // --- running and comparing ---------------------------------------------

    /**
     * @param array<string, mixed> $arguments
     * @return array<string, mixed>
     */
    private function callTool(string $tool, array $arguments): array
    {
        return (new McpServerService())->handleRequest(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => $arguments]]);
    }

    /**
     * Replaces '$name', '$ref.field' and {"$repeat": ...} in a decoded fixture value.
     */
    private function resolve(mixed $value): mixed
    {
        if (is_array($value) && array_key_exists('$repeat', $value)) {
            return str_repeat((string) $value['$repeat'], (int) $value['times']) . ($value['suffix'] ?? '');
        }

        if (is_array($value)) {
            return array_map($this->resolve(...), $value);
        }

        if (is_string($value) && 1 === preg_match('/^\$([a-z0-9_]+)(?:\.([a-z0-9_]+))?$/', $value, $m)) {
            if (isset($m[2])) {
                return $this->refs[$m[1]][$m[2]] ?? throw new RuntimeException('Unknown reference: ' . $value);
            }

            return $this->fixture['setup_vocabulary']['attachments'][$m[1]]['id']
                ?? $this->fixture['setup_vocabulary']['folders'][$m[1]]['id']
                ?? throw new RuntimeException('Unknown reference: ' . $value);
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $expect
     * @param array<string, mixed> $response
     */
    private function assertExpected(string $name, array $expect, array $response): void
    {
        $dump = $name . ': ' . json_encode($response, JSON_THROW_ON_ERROR);

        if (isset($expect['error_code'])) {
            $this->assertArrayNotHasKey('result', $response, $dump);
            $this->assertSame($expect['error_code'], $response['error']['code'] ?? null, $dump);
            if (isset($expect['error_message_contains'])) {
                $this->assertStringContainsString($expect['error_message_contains'], (string) $response['error']['message'], $dump);
            }

            return;
        }

        $this->assertArrayNotHasKey('error', $response, $dump);

        if (isset($expect['is_error'])) {
            $this->assertTrue($response['result']['isError'] ?? false, $dump);
            $this->assertSame($expect['error_text'], $response['result']['content'][0]['text'] ?? null, $dump);

            return;
        }

        $this->assertFalse($response['result']['isError'] ?? false, $dump);
        $result = $response['result']['structuredContent'];
        $keys = array_keys($result);
        sort($keys);
        $this->assertSame($expect['result_keys'], $keys, $dump);

        foreach ($expect['result_values'] ?? [] as $path => $want) {
            $this->assertSame($want, $this->at($result, (string) $path), $name . ' at ' . $path . ' in ' . json_encode($result, JSON_THROW_ON_ERROR));
        }

        foreach ($expect['result_lengths'] ?? [] as $path => $want) {
            $list = $this->at($result, (string) $path);
            $this->assertIsArray($list, $dump);
            $this->assertCount($want, $list, $dump);
        }
    }

    /**
     * @param array<string, mixed> $data
     */
    private function at(array $data, string $path): mixed
    {
        $node = $data;
        foreach (explode('.', $path) as $part) {
            if (!is_array($node) || !array_key_exists(ctype_digit($part) ? (int) $part : $part, $node)) {
                $this->fail('Missing path ' . $path . ' in ' . json_encode($data, JSON_THROW_ON_ERROR));
            }

            $node = $node[ctype_digit($part) ? (int) $part : $part];
        }

        return $node;
    }
}
