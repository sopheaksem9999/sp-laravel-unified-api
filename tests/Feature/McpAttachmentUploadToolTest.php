<?php

declare(strict_types=1);

namespace Sopheak\Core\Tests\Feature;

use Illuminate\Auth\GenericUser;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Mockery;
use RuntimeException;
use Sopheak\Core\Mcp\McpPrincipal;
use Sopheak\Core\Services\McpServerService;
use Sopheak\Core\Tests\TestCase;
use Sopheak\Core\Types\RecordTableTriggerType;
use Sopheak\Core\Utilities\SchemaRegistryUtils;

class UploadHookSpy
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

class McpAttachmentUploadToolTest extends TestCase
{
    private const string TENANT_A = 'tenant-a';

    private const int CAP = 1024;

    /** @var list<string> */
    private array $granted = [];

    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);

        $app['config']->set('record.id_type', 'uuid');
        $attachments = require __DIR__ . '/../../config/sp-attachments.php';
        $app['config']->set('attachments.tables', $attachments['tables']);
        $app['config']->set('attachments.enabled', true);
        $app['config']->set('record.enable_tenant_id', true);
        $app['config']->set('record.mcp.enabled', true);
        $app['config']->set('record.mcp.read_only', false);
        $app['config']->set('record.mcp.attachments.enabled', true);
        $app['config']->set('record.mcp.attachments.max_inline_upload_bytes', self::CAP);
        $app['config']->set('audit.enabled', true);
        $app['config']->set('audit.queue_enabled', false);
    }

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Storage::fake('public');
        UploadHookSpy::$created = [];
        UploadHookSpy::$fail = false;

        Schema::dropIfExists('sp_attachments');
        Schema::dropIfExists('sp_attachment_links');
        // The audit table is created by the package migration with an integer key; ids are uuids here.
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

        $this->granted = ['view:attachment', 'create:attachment', 'delete:attachment'];
        config(['record.authorization' => fn (mixed $user, string $permission): bool => in_array($permission, $this->granted, true)]);
        auth('api')->setUser(new GenericUser(['id' => 7, 'name' => 'Agent']));
        request()->attributes->set('resolved_tenant_id', self::TENANT_A);
    }

    /**
     * @param array<string, mixed> $arguments
     * @return array<string, mixed>
     */
    private function rpc(array $arguments, string $tool = 'attachment_upload'): array
    {
        return (new McpServerService())->handleRequest(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => $arguments]]);
    }

    /**
     * @param array<string, mixed> $arguments
     * @return array<string, mixed>
     */
    private function ok(array $arguments): array
    {
        $response = $this->rpc($arguments);
        $this->assertArrayNotHasKey('error', $response, json_encode($response, JSON_THROW_ON_ERROR));
        $this->assertFalse($response['result']['isError'] ?? false, json_encode($response, JSON_THROW_ON_ERROR));

        return $response['result']['structuredContent'];
    }

    /**
     * @param array<string, mixed> $arguments
     */
    private function assertToolError(string $text, array $arguments): void
    {
        $response = $this->rpc($arguments);
        $this->assertTrue($response['result']['isError'] ?? false, json_encode($response, JSON_THROW_ON_ERROR));
        $this->assertSame($text, $response['result']['content'][0]['text']);
    }

    /**
     * @param array<string, mixed> $arguments
     */
    private function assertRpcError(int $code, string $contains, array $arguments): void
    {
        $response = $this->rpc($arguments);
        $this->assertSame($code, $response['error']['code'] ?? null, json_encode($response, JSON_THROW_ON_ERROR));
        $this->assertStringContainsString($contains, (string) $response['error']['message']);
    }

    private function assertNothingStored(): void
    {
        $this->assertSame(0, DB::table('sp_attachments')->count());
        $this->assertSame([], Storage::disk('local')->allFiles());
        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    /**
     * @param array<string, mixed> $extra
     * @return array<string, mixed>
     */
    private function args(string $bytes, string $name = 'note.txt', array $extra = []): array
    {
        return ['file_name' => $name, 'content_base64' => base64_encode($bytes)] + $extra;
    }

    /**
     * @return array<string, mixed>
     */
    private function row(string $id): array
    {
        return (array) DB::table('sp_attachments')->where('id', $id)->first();
    }

    // --- replace_old in a folder -------------------------------------------

    private const string FOLDER = '33333333-3333-4333-8333-333333333333';

    /** A folder replace needs the folder to exist. */
    private function seedFolder(): void
    {
        Schema::dropIfExists('sp_attachment_folders');
        Schema::create('sp_attachment_folders', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('tenant_id')->nullable();
            $table->string('name')->nullable();
            $table->timestamps();
        });
        SchemaRegistryUtils::refresh();
        DB::table('sp_attachment_folders')->insert(['id' => self::FOLDER, 'tenant_id' => self::TENANT_A, 'name' => 'Spec']);
    }

    private function uploadTo(string $name, ?string $folder, bool $replace = false): string
    {
        $extra = array_filter(['folder_id' => $folder, 'replace_old' => $replace]);

        return $this->ok($this->args('hello ' . $name, $name, $extra))['id'];
    }

    /**
     * @return list<string>
     */
    private function ids(): array
    {
        return DB::table('sp_attachments')->orderBy('id')->pluck('id')->all();
    }

    public function test_replace_old_in_a_folder_leaves_one_copy(): void
    {
        $this->seedFolder();
        $this->uploadTo('spec, v1.txt', self::FOLDER);
        $this->uploadTo('spec, v1.txt', self::FOLDER);

        $new = $this->uploadTo('spec, v1.txt', self::FOLDER, true);

        $this->assertSame([$new], $this->ids());
        $this->assertCount(1, Storage::disk('local')->allFiles());
    }

    public function test_replace_old_keeps_other_folders_names_tenants_and_linked_files(): void
    {
        $this->seedFolder();
        $elsewhere = $this->uploadTo('a.txt', 'another-folder');
        $atRoot = $this->uploadTo('a.txt', null);
        $otherName = $this->uploadTo('b.txt', self::FOLDER);
        $otherCase = $this->uploadTo('A.txt', self::FOLDER);
        $linked = $this->uploadTo('a.txt', self::FOLDER);
        DB::table('sp_attachment_links')->insert(['tenant_id' => self::TENANT_A, 'attachment_id' => $linked, 'record_id' => '1', 'record_type' => 'orders']);
        $theirs = $this->uploadTo('a.txt', self::FOLDER);
        DB::table('sp_attachments')->where('id', $theirs)->update(['tenant_id' => 'tenant-b']);

        $new = $this->uploadTo('a.txt', self::FOLDER, true);

        $expected = [$elsewhere, $atRoot, $otherName, $otherCase, $linked, $theirs, $new];
        sort($expected);
        $this->assertSame($expected, $this->ids());
    }

    public function test_replace_old_without_delete_permission_stores_nothing(): void
    {
        $old = $this->uploadTo('a.txt', self::FOLDER);
        $this->granted = ['view:attachment', 'create:attachment'];

        $this->assertRpcError(-32002, 'Forbidden', $this->args('new', 'a.txt', ['folder_id' => self::FOLDER, 'replace_old' => true]));

        $this->assertSame([$old], $this->ids());
        $this->assertCount(1, Storage::disk('local')->allFiles());
    }

    public function test_replace_old_needs_a_record_or_a_folder(): void
    {
        $this->assertRpcError(-32602, 'folder_id', $this->args('new', 'a.txt', ['replace_old' => true]));

        $this->assertNothingStored();
    }

    public function test_a_refused_upload_removes_nothing(): void
    {
        $old = $this->uploadTo('a.txt', self::FOLDER);

        $this->assertRpcError(-32602, 'base64', ['file_name' => 'a.txt', 'content_base64' => '***', 'folder_id' => self::FOLDER, 'replace_old' => true]);

        $this->assertSame([$old], $this->ids());
    }

    // --- the upload itself -------------------------------------------------

    public function test_tool_is_listed_as_a_write_tool_and_requires_its_arguments(): void
    {
        $tools = (new McpServerService())->handleRequest(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])['result']['tools'];
        $byName = array_column($tools, null, 'name');

        $this->assertFalse($byName['attachment_upload']['annotations']['readOnlyHint']);
        $this->assertSame(['file_name', 'content_base64'], $byName['attachment_upload']['inputSchema']['required']);
        $this->assertFalse($byName['attachment_upload']['inputSchema']['additionalProperties']);
    }

    public function test_uploads_small_file_and_links_to_record(): void
    {
        $out = $this->ok($this->args('hello world', 'note.txt', ['record_type' => 'users', 'record_id' => '42', 'collection_name' => 'docs', 'title' => 'Hello']));

        $this->assertSame('note.txt', $out['file_name']);
        $this->assertSame('text/plain', $out['mime_type']);
        $this->assertSame(11, $out['size']);
        $this->assertSame('private', $out['visibility']);
        $this->assertSame('Hello', $out['title']);
        $this->assertSame('users', $out['record_type']);
        $this->assertSame('42', $out['record_id']);
        $this->assertSame('docs', $out['collection_name']);
        $this->assertNotEmpty($out['created_at']);

        $row = $this->row($out['id']);
        $this->assertSame(self::TENANT_A, $row['tenant_id']);
        $this->assertSame('local', $row['disk']);
        $this->assertSame('hello world', Storage::disk('local')->get($row['path']));
        $this->assertMatchesRegularExpression('#^attachments/private/\d{4}/\d{2}/\d{2}/[0-9a-f-]{36}\.txt$#', $row['path']);
        $this->assertDatabaseHas('sp_attachment_links', ['attachment_id' => $out['id'], 'record_type' => 'users', 'record_id' => '42', 'collection_name' => 'docs', 'tenant_id' => self::TENANT_A]);
    }

    public function test_upload_without_record_has_no_link_and_default_collection_is_not_invented(): void
    {
        $out = $this->ok($this->args('abc'));

        $this->assertArrayNotHasKey('record_type', $out);
        $this->assertSame(0, DB::table('sp_attachment_links')->count());
    }

    public function test_link_without_collection_uses_default(): void
    {
        $out = $this->ok($this->args('abc', 'a.txt', ['record_type' => 'users', 'record_id' => '1']));

        $this->assertSame('default', $out['collection_name']);
        $this->assertDatabaseHas('sp_attachment_links', ['attachment_id' => $out['id'], 'collection_name' => 'default']);
    }

    public function test_result_has_no_path_disk_or_url(): void
    {
        $response = $this->rpc($this->args('secret', 'a.txt', ['record_type' => 'users', 'record_id' => '1']));
        $out = $response['result']['structuredContent'];
        $row = $this->row($out['id']);

        foreach (['path', 'disk', 'url', 'download_url', 'thumbnail_url', 'caption', 'temp_timeout', 'tenant_id'] as $key) {
            $this->assertArrayNotHasKey($key, $out);
        }

        $json = json_encode($response, JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString((string) $row['path'], $json);
        $this->assertStringNotContainsString('attachments/private', $json);
    }

    public function test_visibility_public_uses_public_disk_and_temp_gets_a_timeout(): void
    {
        $public = $this->ok($this->args('abc', 'a.txt', ['visibility' => 'public']));
        $this->assertSame('public', $this->row($public['id'])['disk']);
        $this->assertStringStartsWith('attachments/public/', (string) $this->row($public['id'])['path']);

        $temp = $this->ok($this->args('abc', 'a.txt', ['visibility' => 'temp_private']));
        $this->assertSame('temp_private', $temp['visibility']);
        $this->assertNotNull($this->row($temp['id'])['temp_timeout']);
        $this->assertNull($this->row($public['id'])['temp_timeout']);
    }

    public function test_invalid_visibility_is_invalid_params(): void
    {
        $this->assertRpcError(-32602, 'visibility', $this->args('abc', 'a.txt', ['visibility' => 'world']));
        $this->assertNothingStored();
    }

    // --- argument checks ---------------------------------------------------

    public function test_unknown_argument_names_it(): void
    {
        $this->assertRpcError(-32602, 'path', $this->args('abc', 'a.txt', ['path' => '/etc/passwd']));
        $this->assertRpcError(-32602, 'url', $this->args('abc', 'a.txt', ['url' => 'http://x']));
        $this->assertNothingStored();
    }

    public function test_missing_required_arguments_are_invalid_params(): void
    {
        $this->assertRpcError(-32602, 'file_name', ['content_base64' => base64_encode('abc')]);
        $this->assertRpcError(-32602, 'content_base64', ['file_name' => 'a.txt']);
        $this->assertRpcError(-32602, 'file_name', ['file_name' => 5, 'content_base64' => base64_encode('abc')]);
        $this->assertRpcError(-32602, 'content_base64', ['file_name' => 'a.txt', 'content_base64' => 123]);
    }

    public function test_record_type_and_record_id_go_together(): void
    {
        $this->assertRpcError(-32602, 'record_id', $this->args('abc', 'a.txt', ['record_type' => 'users']));
        $this->assertRpcError(-32602, 'record_type', $this->args('abc', 'a.txt', ['record_id' => '1']));
        $this->assertNothingStored();
    }

    public function test_replace_old_without_a_record_is_invalid_params(): void
    {
        $this->assertRpcError(-32602, 'replace_old', $this->args('abc', 'a.txt', ['replace_old' => true]));
    }

    public function test_optional_argument_types_are_checked(): void
    {
        $this->assertRpcError(-32602, 'title', $this->args('abc', 'a.txt', ['title' => str_repeat('t', 256)]));
        $this->assertRpcError(-32602, 'title', $this->args('abc', 'a.txt', ['title' => 5]));
        $this->assertRpcError(-32602, 'folder_id', $this->args('abc', 'a.txt', ['folder_id' => []]));
        $this->assertRpcError(-32602, 'collection_name', $this->args('abc', 'a.txt', ['record_type' => 'users', 'record_id' => '1', 'collection_name' => 7]));
        $this->assertRpcError(-32602, 'replace_old', $this->args('abc', 'a.txt', ['record_type' => 'users', 'record_id' => '1', 'replace_old' => 'yes']));
        $this->assertNothingStored();

        $this->ok($this->args('abc', 'a.txt', ['title' => str_repeat('t', 255)]));
    }

    public function test_file_name_is_sanitised_and_never_used_as_a_path(): void
    {
        $out = $this->ok($this->args('abc', "../../etc/\x01evil.txt"));
        $this->assertSame('evil.txt', $out['file_name']);
        $this->assertStringNotContainsString('etc', (string) $this->row($out['id'])['path']);

        $out = $this->ok($this->args('abc', 'C:\\temp\\win.txt'));
        $this->assertSame('win.txt', $out['file_name']);

        // An extension that is not plain alphanumerics never reaches the storage key.
        $out = $this->ok($this->args('abc', 'a.we ird'));
        $this->assertMatchesRegularExpression('#/[0-9a-f-]{36}$#', (string) $this->row($out['id'])['path']);
    }

    public function test_bad_file_names_are_invalid_params(): void
    {
        foreach (['', '   ', '..', '.', '/', "\x00\x01", str_repeat('a', 256) . '.txt', "bad\xFF.txt"] as $name) {
            $this->assertRpcError(-32602, 'file_name', $this->args('abc', $name));
        }

        $this->assertNothingStored();
        $this->ok($this->args('abc', str_repeat('a', 251) . '.txt'));
    }

    // --- base64 and size ---------------------------------------------------

    public function test_invalid_base64_is_invalid_params(): void
    {
        foreach (['not base64!!', 'QQ=', 'QQ===', 'Q=Q=', 'abc$'] as $bad) {
            $this->assertRpcError(-32602, 'content_base64', ['file_name' => 'a.txt', 'content_base64' => $bad]);
        }

        $this->assertNothingStored();
    }

    public function test_strict_base64_accepts_wrapped_lines_and_missing_padding(): void
    {
        // Strict mode skips whitespace and tolerates absent padding; the decoded size is what is limited.
        $wrapped = chunk_split(base64_encode('hello world, this is a wrapped payload'), 8, "\n");
        $out = $this->ok(['file_name' => 'a.txt', 'content_base64' => $wrapped]);
        $this->assertSame(38, $out['size']);

        $out = $this->ok(['file_name' => 'b.txt', 'content_base64' => 'QQ']);
        $this->assertSame(1, $out['size']);
    }

    public function test_empty_content_is_refused(): void
    {
        $this->assertRpcError(-32602, 'content_base64 must not be empty', ['file_name' => 'a.txt', 'content_base64' => '']);
        $this->assertRpcError(-32602, 'content_base64 must not be empty', ['file_name' => 'a.txt', 'content_base64' => "\n\n"]);
        $this->assertNothingStored();
    }

    public function test_oversize_base64_rejected_before_decode(): void
    {
        $payload = str_repeat('A', 64 * 1024 * 1024);
        $arguments = ['file_name' => 'a.txt', 'content_base64' => $payload];

        gc_collect_cycles();
        memory_reset_peak_usage();
        $before = memory_get_peak_usage();

        $response = $this->rpc($arguments);

        $growth = memory_get_peak_usage() - $before;
        $this->assertSame(-32602, $response['error']['code'] ?? null);
        $this->assertStringContainsString('content_base64 is too large', (string) $response['error']['message']);
        // Decoding would allocate ~48 MB more; rejecting by length allocates almost nothing.
        $this->assertLessThan(8 * 1024 * 1024, $growth, 'the payload was decoded before its length was checked');
        $this->assertStringNotContainsString('AAAAAAAA', json_encode($response, JSON_THROW_ON_ERROR));
        $this->assertNothingStored();
    }

    public function test_base64_length_boundary(): void
    {
        // cap 1024 -> ceil(1024 * 4 / 3) + 4 = 1370 characters.
        $limit = (int) ceil(self::CAP * 4 / 3) + 4;
        $this->assertSame(1370, $limit);

        // At the limit the length check passes (the decoded size, 1027 bytes, is what refuses it).
        $this->assertRpcError(-32602, 'decoded content is larger', ['file_name' => 'a.txt', 'content_base64' => str_repeat('A', $limit)]);
        // One character over is refused on length alone.
        $this->assertRpcError(-32602, 'content_base64 is too large', ['file_name' => 'a.txt', 'content_base64' => str_repeat('A', $limit + 1)]);
        $this->assertNothingStored();
    }

    public function test_decoded_size_boundary(): void
    {
        $out = $this->ok($this->args(str_repeat('a', self::CAP)));
        $this->assertSame(self::CAP, $out['size']);

        // 1025 bytes is 1368 characters of base64 (under the length limit) but over the decoded cap.
        $over = base64_encode(str_repeat('a', self::CAP + 1));
        $this->assertLessThanOrEqual(1370, strlen($over));
        $this->assertRpcError(-32602, 'decoded content is larger', ['file_name' => 'a.txt', 'content_base64' => $over]);
        $this->assertSame(1, DB::table('sp_attachments')->count());
    }

    // --- the HTTP pipeline's file rules ------------------------------------

    public function test_blocked_extension_refused(): void
    {
        foreach (['x.php', 'x.PHP', 'run.sh', 'x.php.', 'x.phtml'] as $name) {
            $this->assertToolError('File type not allowed for upload', $this->args('plain text', $name));
        }

        $this->assertNothingStored();
    }

    public function test_allowed_extensions_list_is_honoured(): void
    {
        config(['attachments.allowed_extensions' => ['txt']]);

        $this->assertToolError('File type not allowed for upload', $this->args('abc', 'a.png'));
        $this->ok($this->args('abc', 'a.txt'));
    }

    public function test_blocked_type_by_content_is_refused_even_with_a_harmless_name(): void
    {
        $this->assertToolError('File type not allowed for upload', $this->args('<?php echo 1;', 'harmless.txt'));
        $this->assertNothingStored();
    }

    public function test_declared_type_lying_is_overridden_by_sniff(): void
    {
        $out = $this->ok($this->args('<html><script>alert(1)</script></html>', 'pic.png'));

        $this->assertSame('text/html', $out['mime_type']);
        $this->assertSame('pic.png', $out['file_name']);
        $this->assertSame('text/html', $this->row($out['id'])['mime_type']);

        $out = $this->ok($this->args('just text', 'photo.jpg'));
        $this->assertSame('text/plain', $out['mime_type']);
    }

    // --- access decisions --------------------------------------------------

    public function test_create_permission_absent_is_refused(): void
    {
        $this->granted = ['view:attachment', 'delete:attachment'];

        $this->assertRpcError(-32002, 'Forbidden', $this->args('abc'));
        $this->assertNothingStored();
    }

    public function test_unauthenticated_is_refused(): void
    {
        auth('api')->forgetUser();

        $this->assertRpcError(-32001, 'Unauthenticated', $this->args('abc'));
        $this->assertNothingStored();
    }

    public function test_missing_tenant_is_refused(): void
    {
        request()->attributes->remove('resolved_tenant_id');

        $response = $this->rpc($this->args('abc'));

        $this->assertSame(-32001, $response['error']['code'] ?? null, json_encode($response, JSON_THROW_ON_ERROR));
        $this->assertNothingStored();
    }

    public function test_replace_old_requires_delete_permission(): void
    {
        $old = $this->ok($this->args('old', 'old.txt', ['record_type' => 'users', 'record_id' => '1', 'collection_name' => 'avatar']));
        $oldPath = (string) $this->row($old['id'])['path'];

        $this->granted = ['view:attachment', 'create:attachment'];
        $this->assertRpcError(-32002, 'Forbidden', $this->args('new', 'new.txt', ['record_type' => 'users', 'record_id' => '1', 'collection_name' => 'avatar', 'replace_old' => true]));

        $this->assertSame(1, DB::table('sp_attachments')->count());
        $this->assertTrue(Storage::disk('local')->exists($oldPath));
        $this->assertSame(1, DB::table('sp_attachment_links')->count());

        // Without replace_old the delete permission is not needed.
        $this->ok($this->args('new', 'new.txt', ['record_type' => 'users', 'record_id' => '1', 'collection_name' => 'avatar']));
    }

    public function test_replace_old_replaces_the_previous_attachment_of_the_collection(): void
    {
        $old = $this->ok($this->args('old', 'old.txt', ['record_type' => 'users', 'record_id' => '1', 'collection_name' => 'avatar']));
        $other = $this->ok($this->args('other', 'other.txt', ['record_type' => 'users', 'record_id' => '1', 'collection_name' => 'cover']));
        $oldPath = (string) $this->row($old['id'])['path'];

        $new = $this->ok($this->args('new', 'new.txt', ['record_type' => 'users', 'record_id' => '1', 'collection_name' => 'avatar', 'replace_old' => true]));

        $this->assertSame(0, DB::table('sp_attachments')->where('id', $old['id'])->count());
        $this->assertFalse(Storage::disk('local')->exists($oldPath));
        $this->assertSame(0, DB::table('sp_attachment_links')->where('attachment_id', $old['id'])->count());
        $this->assertSame(1, DB::table('sp_attachment_links')->where('attachment_id', $new['id'])->count());
        $this->assertSame(1, DB::table('sp_attachments')->where('id', $other['id'])->count());
    }

    public function test_replace_old_keeps_an_attachment_that_another_record_still_uses(): void
    {
        $old = $this->ok($this->args('old', 'old.txt', ['record_type' => 'users', 'record_id' => '1', 'collection_name' => 'avatar']));
        DB::table('sp_attachment_links')->insert(['tenant_id' => self::TENANT_A, 'attachment_id' => $old['id'], 'record_type' => 'users', 'record_id' => '2', 'collection_name' => 'avatar']);
        $oldPath = (string) $this->row($old['id'])['path'];

        $this->ok($this->args('new', 'new.txt', ['record_type' => 'users', 'record_id' => '1', 'collection_name' => 'avatar', 'replace_old' => true]));

        $this->assertSame(1, DB::table('sp_attachments')->where('id', $old['id'])->count());
        $this->assertTrue(Storage::disk('local')->exists($oldPath));
        $this->assertSame(1, DB::table('sp_attachment_links')->where(['attachment_id' => $old['id'], 'record_id' => '2'])->count());
        $this->assertSame(0, DB::table('sp_attachment_links')->where(['attachment_id' => $old['id'], 'record_id' => '1'])->count());
    }

    public function test_replace_old_never_touches_another_tenants_links_rows_or_files(): void
    {
        $idB = '9b1f0c52-0000-4000-8000-00000000000b';
        $pathB = 'attachments/private/tenant-b-file.txt';
        Storage::disk('local')->put($pathB, 'b-content');
        DB::table('sp_attachments')->insert(['id' => $idB, 'tenant_id' => 'tenant-b', 'disk' => 'local', 'path' => $pathB, 'filename' => 'b.txt', 'mime_type' => 'text/plain', 'size' => 9, 'visibility' => 'private', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('sp_attachment_links')->insert(['tenant_id' => 'tenant-b', 'attachment_id' => $idB, 'record_type' => 'users', 'record_id' => '1', 'collection_name' => 'avatar']);

        $new = $this->ok($this->args('new', 'new.txt', ['record_type' => 'users', 'record_id' => '1', 'collection_name' => 'avatar', 'replace_old' => true]));

        $this->assertSame(1, DB::table('sp_attachments')->where('id', $idB)->count());
        $this->assertTrue(Storage::disk('local')->exists($pathB));
        $this->assertSame(1, DB::table('sp_attachment_links')->where(['attachment_id' => $idB, 'tenant_id' => 'tenant-b'])->count());
        $this->assertSame(1, DB::table('sp_attachment_links')->where('attachment_id', $new['id'])->count());
    }

    public function test_unauthorized_record_link_refused(): void
    {
        $seen = [];
        config(['attachments.access.record_authorizer' => static function (Request $request, string $action, ?string $table, mixed $id, mixed $tenant) use (&$seen): bool {
            $seen = [$action, $table, $id, $tenant];

            return false;
        }]);

        $this->assertRpcError(-32002, 'Forbidden', $this->args('abc', 'a.txt', ['record_type' => 'users', 'record_id' => '9']));

        $this->assertSame(['link', 'users', '9', self::TENANT_A], $seen);
        $this->assertNothingStored();
        $this->assertSame(0, DB::table('sp_attachment_links')->count());
    }

    public function test_authorizer_is_not_consulted_without_a_link(): void
    {
        $calls = 0;
        config(['attachments.access.record_authorizer' => static function () use (&$calls): bool {
            ++$calls;

            return false;
        }]);

        $this->ok($this->args('abc'));
        $this->assertSame(0, $calls);
    }

    public function test_missing_record_refused_when_existence_is_validated(): void
    {
        config(['attachments.access.validate_record_exists' => true, 'attachments.access.fail_unknown_record_tables' => true]);

        $this->assertToolError('Target record not found', $this->args('abc', 'a.txt', ['record_type' => 'ghosts', 'record_id' => '1']));
        $this->assertNothingStored();
    }

    public function test_missing_folder_refused_when_folder_validation_is_on(): void
    {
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

        $this->assertToolError('Folder not found', $this->args('abc', 'a.txt', ['folder_id' => '8a1c1f40-0000-4000-8000-000000000001']));
        $this->assertNothingStored();
    }

    // --- scope and read-only mode ------------------------------------------

    public function test_principal_without_write_scope_gets_32002(): void
    {
        foreach ([['mcp:write'], ['mcp:read', 'attachment:read'], ['mcp:write', 'attachment:read']] as $scopes) {
            request()->attributes->set(McpPrincipal::ATTRIBUTE, new McpPrincipal(scopes: $scopes, rateLimitKey: 'key-1'));
            $this->assertRpcError(-32002, 'Forbidden', $this->args('abc'));
        }

        $this->assertNothingStored();

        request()->attributes->set(McpPrincipal::ATTRIBUTE, new McpPrincipal(scopes: ['mcp:write', 'attachment:write'], rateLimitKey: 'key-1'));
        $this->ok($this->args('abc'));
    }

    public function test_write_tools_hidden_in_read_only_mode(): void
    {
        config(['record.mcp.read_only' => true]);

        $tools = (new McpServerService())->handleRequest(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])['result']['tools'];
        $names = array_column($tools, 'name');

        $this->assertNotContains('attachment_upload', $names);
        $this->assertContains('attachment_get', $names);
        $this->assertContains('attachment_list', $names);
        $this->assertContains('attachment_read', $names);
    }

    public function test_read_only_mode_refuses(): void
    {
        config(['record.mcp.read_only' => true]);

        $this->assertRpcError(-32601, 'attachment_upload', $this->args('abc'));
        $this->assertNothingStored();
    }

    // --- events ------------------------------------------------------------

    public function test_audit_row_names_the_mcp_principal(): void
    {
        request()->attributes->set(McpPrincipal::ATTRIBUTE, new McpPrincipal(scopes: ['mcp:write', 'attachment:write'], rateLimitKey: 'key-1'));
        request()->attributes->set('request_id', 'req-42');

        $out = $this->ok($this->args('abc', 'a.txt', ['record_type' => 'users', 'record_id' => '1']));

        $audit = (array) DB::table('sp_audit_logs')->where('entity_type', 'sp_attachments')->where('entity_id', $out['id'])->first();
        $this->assertNotSame([], $audit, 'no audit row for the upload');
        $this->assertSame('created', $audit['event']);
        $this->assertSame('7', (string) $audit['user_id']);
        $this->assertSame('req-42', $audit['request_id']);
        $this->assertStringNotContainsString('attachments/private', (string) ($audit['old_data'] ?? ''));
        $this->assertSame(1, DB::table('sp_audit_logs')->where('entity_type', 'sp_attachment_links')->count());
    }

    public function test_webhook_event_dispatched(): void
    {
        config(['record.global_triggers' => ['afterCreate' => new RecordTableTriggerType(UploadHookSpy::class, 'afterCreate')]]);

        $out = $this->ok($this->args('abc', 'a.txt'));

        $attachmentEvents = array_values(array_filter(UploadHookSpy::$created, static fn (array $e): bool => 'sp_attachments' === $e['table']));
        $this->assertCount(1, $attachmentEvents);
        $this->assertSame($out['id'], $attachmentEvents[0]['context']['id']);
        $this->assertSame(self::TENANT_A, $attachmentEvents[0]['context']['tenant_id']);
    }

    public function test_hook_context_carries_no_storage_location(): void
    {
        config(['record.global_triggers' => ['afterCreate' => new RecordTableTriggerType(UploadHookSpy::class, 'afterCreate')]]);

        $out = $this->ok($this->args('abc', 'a.txt', ['record_type' => 'users', 'record_id' => '1']));
        $path = (string) $this->row($out['id'])['path'];

        $this->assertNotSame([], UploadHookSpy::$created);
        foreach (UploadHookSpy::$created as $event) {
            if ('sp_attachments' !== $event['table']) {
                continue;
            }

            $keys = [];
            array_walk_recursive($event['context'], static function (mixed $value, mixed $key) use (&$keys): void {
                $keys[] = (string) $key;
            });
            $this->assertNotContains('path', $keys);
            $this->assertNotContains('disk', $keys);
            // The response is a JsonResponse: look inside it too.
            $json = json_encode($event['context'], JSON_THROW_ON_ERROR | JSON_PARTIAL_OUTPUT_ON_ERROR);
            $this->assertStringNotContainsString($path, $json);
            $response = $event['context']['response'];
            $this->assertStringNotContainsString($path, (string) $response->getContent());
            $this->assertStringNotContainsString('"disk"', (string) $response->getContent());
            $this->assertStringNotContainsString('"path"', (string) $response->getContent());
        }
    }

    public function test_a_failing_after_hook_does_not_undo_the_upload_or_leak(): void
    {
        UploadHookSpy::$fail = true;
        config(['record.global_triggers' => ['afterCreate' => new RecordTableTriggerType(UploadHookSpy::class, 'afterCreate')]]);
        Log::spy();

        $response = $this->rpc($this->args('abc', 'a.txt'));

        $this->assertArrayNotHasKey('error', $response);
        $this->assertFalse($response['result']['isError'] ?? false);
        $this->assertSame(1, DB::table('sp_attachments')->count());
        $this->assertStringNotContainsString('secret-token-123', json_encode($response, JSON_THROW_ON_ERROR));
        Log::shouldHaveReceived('warning')->withArgs(static fn (string $message, array $context = []): bool => !str_contains(json_encode($context) ?: '', 'secret-token-123'))->atLeast()->once();
    }

    // --- failures ----------------------------------------------------------

    public function test_database_failure_gives_fixed_text_and_leaves_no_file(): void
    {
        Schema::drop('sp_attachments');
        Log::spy();

        $response = $this->rpc($this->args('abc', 'a.txt'));

        $this->assertTrue($response['result']['isError'] ?? false, json_encode($response, JSON_THROW_ON_ERROR));
        $this->assertSame('Upload failed.', $response['result']['content'][0]['text']);
        $json = json_encode($response, JSON_THROW_ON_ERROR);
        foreach (['sp_attachments', 'SQLSTATE', 'attachments/private', 'local'] as $leak) {
            $this->assertStringNotContainsString($leak, $json);
        }

        $this->assertSame([], Storage::disk('local')->allFiles());
        Log::shouldHaveReceived('warning')->withArgs(static fn (string $message, array $context = []): bool => !str_contains(json_encode($context) ?: '', 'SQLSTATE'))->atLeast()->once();
    }

    public function test_link_failure_rolls_back_the_row_and_the_file(): void
    {
        Schema::drop('sp_attachment_links');

        $this->assertToolError('Upload failed.', $this->args('abc', 'a.txt', ['record_type' => 'users', 'record_id' => '1']));

        $this->assertNothingStored();
    }

    public function test_replace_old_failure_keeps_the_old_file(): void
    {
        $old = $this->ok($this->args('old', 'old.txt', ['record_type' => 'users', 'record_id' => '1', 'collection_name' => 'avatar']));
        $oldPath = (string) $this->row($old['id'])['path'];
        Schema::drop('sp_attachment_links');
        Schema::create('sp_attachment_links', function (Blueprint $table): void {
            $table->id();
        });

        $this->assertToolError('Upload failed.', $this->args('new', 'new.txt', ['record_type' => 'users', 'record_id' => '1', 'collection_name' => 'avatar', 'replace_old' => true]));

        $this->assertTrue(Storage::disk('local')->exists($oldPath));
        $this->assertSame(1, DB::table('sp_attachments')->count());
        $this->assertCount(1, Storage::disk('local')->allFiles());
    }

    public function test_unconfigured_disk_gives_fixed_text_without_naming_it(): void
    {
        config(['attachments.disk_private' => 'vault-of-secrets']);
        Log::spy();

        $response = $this->rpc($this->args('abc', 'a.txt'));

        $this->assertTrue($response['result']['isError'] ?? false);
        $this->assertSame('Upload failed.', $response['result']['content'][0]['text']);
        $this->assertStringNotContainsString('vault-of-secrets', json_encode($response, JSON_THROW_ON_ERROR));
        Log::shouldHaveReceived('warning')->withArgs(static fn (string $message, array $context = []): bool => !str_contains(json_encode($context) ?: '', 'vault-of-secrets'))->atLeast()->once();
        $this->assertSame(0, DB::table('sp_attachments')->count());
    }

    public function test_storage_write_failure_gives_fixed_text_without_the_driver_message(): void
    {
        $disk = Mockery::mock(Filesystem::class);
        $disk->shouldReceive('put')->andThrow(new RuntimeException('Unable to write /var/www/secret/dir/file'));
        Storage::set('local', $disk);
        Log::spy();

        $response = $this->rpc($this->args('abc', 'a.txt'));

        $this->assertSame('Upload failed.', $response['result']['content'][0]['text']);
        $this->assertStringNotContainsString('/var/www', json_encode($response, JSON_THROW_ON_ERROR));
        Log::shouldHaveReceived('warning')->withArgs(static fn (string $message, array $context = []): bool => !str_contains(json_encode($context) ?: '', '/var/www'))->atLeast()->once();
        $this->assertSame(0, DB::table('sp_attachments')->count());
    }

    public function test_storage_write_returning_false_is_a_failure(): void
    {
        $disk = Mockery::mock(Filesystem::class);
        $disk->shouldReceive('put')->andReturn(false);
        Storage::set('local', $disk);

        $this->assertToolError('Upload failed.', $this->args('abc', 'a.txt'));
        $this->assertSame(0, DB::table('sp_attachments')->count());
    }

    public function test_cleanup_failure_after_a_database_failure_still_gives_the_fixed_text(): void
    {
        Schema::drop('sp_attachments');
        $disk = Mockery::mock(Filesystem::class);
        $disk->shouldReceive('put')->andReturn(true);
        $disk->shouldReceive('delete')->andThrow(new RuntimeException('cannot delete /var/www/secret'));
        Storage::set('local', $disk);

        $response = $this->rpc($this->args('abc', 'a.txt'));

        $this->assertSame('Upload failed.', $response['result']['content'][0]['text']);
        $this->assertStringNotContainsString('/var/www', json_encode($response, JSON_THROW_ON_ERROR));
    }
}
