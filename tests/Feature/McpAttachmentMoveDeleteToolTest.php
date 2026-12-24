<?php

declare(strict_types=1);

namespace Sopheak\Core\Tests\Feature;

use Illuminate\Auth\GenericUser;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Sopheak\Core\Services\McpServerService;
use Sopheak\Core\Tests\TestCase;
use Sopheak\Core\Utilities\SchemaRegistryUtils;

class McpAttachmentMoveDeleteToolTest extends TestCase
{
    private const string TENANT_A = 'tenant-a';

    private const string FILE = '11111111-1111-4111-8111-111111111111';

    private const string OTHER_TENANT_FILE = '22222222-2222-4222-8222-222222222222';

    private const string FOLDER = '33333333-3333-4333-8333-333333333333';

    private const string OTHER_TENANT_FOLDER = '44444444-4444-4444-8444-444444444444';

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
    }

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        $this->createTables(false);

        $this->granted = ['view:attachment', 'update:attachment', 'delete:attachment'];
        config(['record.authorization' => fn (mixed $user, string $permission): bool => in_array($permission, $this->granted, true)]);
        auth('api')->setUser(new GenericUser(['id' => 7]));
        request()->attributes->set('resolved_tenant_id', self::TENANT_A);
    }

    private function createTables(bool $softDeletes): void
    {
        foreach (['sp_attachments', 'sp_attachment_links', 'sp_attachment_folders'] as $table) {
            Schema::dropIfExists($table);
        }

        Schema::create('sp_attachments', function (Blueprint $table) use ($softDeletes): void {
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
            if ($softDeletes) {
                $table->softDeletes();
            }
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
            $table->string('scope');
            $table->string('visibility');
            $table->timestamps();
        });
        SchemaRegistryUtils::refresh();

        $this->seedFile(self::FILE, self::TENANT_A, 'a.txt');
        $this->seedFile(self::OTHER_TENANT_FILE, 'tenant-b', 'b.txt');
        DB::table('sp_attachment_links')->insert(['tenant_id' => self::TENANT_A, 'attachment_id' => self::FILE, 'record_id' => '1', 'record_type' => 'orders', 'collection_name' => 'default']);
        DB::table('sp_attachment_folders')->insert([
            ['id' => self::FOLDER, 'tenant_id' => self::TENANT_A, 'name' => 'Spec', 'scope' => 'internal', 'visibility' => 'private'],
            ['id' => self::OTHER_TENANT_FOLDER, 'tenant_id' => 'tenant-b', 'name' => 'Theirs', 'scope' => 'internal', 'visibility' => 'private'],
        ]);
    }

    private function seedFile(string $id, string $tenant, string $path): void
    {
        Storage::disk('local')->put($path, 'x');
        DB::table('sp_attachments')->insert(['id' => $id, 'tenant_id' => $tenant, 'disk' => 'local', 'path' => $path, 'filename' => $path, 'mime_type' => 'text/plain', 'size' => 1, 'visibility' => 'private']);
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

    private function folderOf(string $id): ?string
    {
        return DB::table('sp_attachments')->where('id', $id)->value('folder_id');
    }

    public function test_moves_into_a_folder_and_back_to_the_root(): void
    {
        $moved = $this->ok('attachment_move', ['id' => self::FILE, 'folder_id' => self::FOLDER]);

        $this->assertSame(self::FOLDER, $moved['folder_id']);
        $this->assertSame('orders', $moved['record_type']);
        $this->assertSame(self::FOLDER, $this->folderOf(self::FILE));

        $back = $this->ok('attachment_move', ['id' => self::FILE, 'folder_id' => null]);

        $this->assertNull($back['folder_id']);
        $this->assertNull($this->folderOf(self::FILE));
    }

    public function test_move_without_folder_id_is_invalid_params(): void
    {
        DB::table('sp_attachments')->where('id', self::FILE)->update(['folder_id' => self::FOLDER]);

        foreach ([['id' => self::FILE], ['id' => self::FILE, 'folder_id' => ''], ['id' => self::FILE, 'folder_id' => 5]] as $arguments) {
            $response = $this->rpc('attachment_move', $arguments);
            $this->assertSame(-32602, $response['error']['code'] ?? null, json_encode($response, JSON_THROW_ON_ERROR));
            $this->assertStringContainsString('folder_id', (string) $response['error']['message']);
        }

        $this->assertSame(self::FOLDER, $this->folderOf(self::FILE));
    }

    public function test_move_to_an_unknown_or_foreign_folder_is_refused(): void
    {
        foreach (['99999999-9999-4999-8999-999999999999', self::OTHER_TENANT_FOLDER] as $folder) {
            $this->assertToolError('Folder not found', 'attachment_move', ['id' => self::FILE, 'folder_id' => $folder]);
        }

        $this->assertNull($this->folderOf(self::FILE));
    }

    public function test_another_tenants_file_is_not_found(): void
    {
        $this->assertToolError('Attachment not found', 'attachment_move', ['id' => self::OTHER_TENANT_FILE, 'folder_id' => self::FOLDER]);
        $this->assertToolError('Attachment not found', 'attachment_delete', ['id' => self::OTHER_TENANT_FILE]);

        $this->assertNull($this->folderOf(self::OTHER_TENANT_FILE));
        $this->assertTrue(DB::table('sp_attachments')->where('id', self::OTHER_TENANT_FILE)->exists());
    }

    public function test_delete_removes_the_row_the_file_and_the_links(): void
    {
        $this->assertSame(['id' => self::FILE, 'deleted' => true], $this->ok('attachment_delete', ['id' => self::FILE]));

        $this->assertFalse(DB::table('sp_attachments')->where('id', self::FILE)->exists());
        $this->assertSame(0, DB::table('sp_attachment_links')->count());
        Storage::disk('local')->assertMissing('a.txt');
    }

    public function test_delete_with_soft_deletes_trashes_and_keeps_the_file_and_links(): void
    {
        $this->createTables(true);

        $this->ok('attachment_delete', ['id' => self::FILE]);

        $this->assertNotNull(DB::table('sp_attachments')->where('id', self::FILE)->value('deleted_at'));
        $this->assertSame(1, DB::table('sp_attachment_links')->count());
        Storage::disk('local')->assertExists('a.txt');
        $this->assertToolError('Attachment not found', 'attachment_delete', ['id' => self::FILE]);
    }

    public function test_refusal_names_the_permission_and_changes_nothing(): void
    {
        $this->granted = ['view:attachment'];

        $move = $this->rpc('attachment_move', ['id' => self::FILE, 'folder_id' => self::FOLDER]);
        $delete = $this->rpc('attachment_delete', ['id' => self::FILE]);

        $this->assertSame('Forbidden: missing permission update:attachment', $move['error']['message'] ?? null);
        $this->assertSame('Forbidden: missing permission delete:attachment', $delete['error']['message'] ?? null);
        $this->assertNull($this->folderOf(self::FILE));
        $this->assertSame(1, DB::table('sp_attachment_links')->count());
        Storage::disk('local')->assertExists('a.txt');
    }

    public function test_without_view_permission_the_file_is_not_found(): void
    {
        $this->granted = ['delete:attachment'];

        $this->assertToolError('Attachment not found', 'attachment_delete', ['id' => self::FILE]);
        $this->assertSame(1, DB::table('sp_attachments')->where('id', self::FILE)->count());
    }

    public function test_tools_are_listed_as_destructive_writes(): void
    {
        $tools = array_column((new McpServerService())->handleRequest(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])['result']['tools'], null, 'name');

        $this->assertFalse($tools['attachment_move']['annotations']['readOnlyHint']);
        $this->assertTrue($tools['attachment_delete']['annotations']['destructiveHint']);
        $this->assertStringContainsString('permanent', $tools['attachment_delete']['description']);
    }

    public function test_delete_removes_every_link_beyond_one_page(): void
    {
        for ($n = 0; $n < 30; $n++) {
            DB::table('sp_attachment_links')->insert(['tenant_id' => self::TENANT_A, 'attachment_id' => self::FILE, 'record_type' => 'orders', 'record_id' => 'more-' . $n, 'collection_name' => 'default']);
        }

        $this->ok('attachment_delete', ['id' => self::FILE]);

        $this->assertSame(0, DB::table('sp_attachment_links')->where('attachment_id', self::FILE)->count());
    }

    public function test_replace_old_never_reads_the_folder_id_as_a_list(): void
    {
        $this->granted[] = 'create:attachment';
        DB::table('sp_attachments')->where('id', self::FILE)->update(['folder_id' => self::FOLDER, 'filename' => 'report.txt']);

        $this->assertToolError('Folder not found', 'attachment_upload', [
            'file_name' => 'report.txt', 'content_base64' => 'aGVsbG8=',
            'folder_id' => '(' . self::FOLDER . ',' . self::OTHER_TENANT_FOLDER . ')', 'replace_old' => true,
        ]);

        $this->assertTrue(DB::table('sp_attachments')->where('id', self::FILE)->exists());
    }

    public function test_replace_old_keeps_a_copy_stored_by_a_concurrent_upload(): void
    {
        $this->granted[] = 'create:attachment';
        $rival = '33333333-3333-4333-8333-333333333333';
        DB::table('sp_attachments')->where('id', self::FILE)->update(['folder_id' => self::FOLDER, 'filename' => 'report.txt']);
        DB::table('sp_attachment_links')->where('attachment_id', self::FILE)->delete();
        // Another upload of the same name lands while this one is storing.
        DB::unprepared("CREATE TRIGGER rival AFTER INSERT ON sp_attachments BEGIN
            INSERT INTO sp_attachments (id, tenant_id, folder_id, disk, path, filename, mime_type, size, visibility)
            VALUES ('{$rival}', NEW.tenant_id, NEW.folder_id, 'local', 'rival', NEW.filename, 'text/plain', 1, 'private');
        END");

        $this->ok('attachment_upload', ['file_name' => 'report.txt', 'content_base64' => 'aGVsbG8=', 'folder_id' => self::FOLDER, 'replace_old' => true]);

        $this->assertTrue(DB::table('sp_attachments')->where('id', $rival)->exists());
        $this->assertFalse(DB::table('sp_attachments')->where('id', self::FILE)->exists());
    }

    public function test_folder_name_is_matched_literally(): void
    {
        $this->granted[] = 'view:attachment';
        foreach (['(old)' => '1', 'old' => '2', '"q"' => '3', ' pad ' => '4'] as $name => $n) {
            DB::table('sp_attachment_folders')->insert(['id' => sprintf('7000000%s-0000-4000-8000-000000000009', $n), 'tenant_id' => self::TENANT_A, 'name' => $name, 'scope' => 'internal', 'visibility' => 'private']);
        }

        foreach (['(old)', 'old', '"q"'] as $name) {
            $data = $this->ok('attachment_folder_list', ['name' => $name])['data'];
            $this->assertSame([$name], array_column($data, 'name'), $name);
        }
    }

    public function test_delete_needs_unlink_access_to_every_linked_record(): void
    {
        DB::table('sp_attachment_links')->insert(['tenant_id' => self::TENANT_A, 'attachment_id' => self::FILE, 'record_type' => 'orders', 'record_id' => 'locked', 'collection_name' => 'default']);
        $asked = [];
        config(['attachments.access.record_authorizer' => function (mixed $request, string $action, ?string $table, mixed $recordId) use (&$asked): bool {
            $asked[] = $action . ' ' . $table . '/' . $recordId;

            return 'locked' !== (string) $recordId;
        }]);

        $response = $this->rpc('attachment_delete', ['id' => self::FILE]);

        $this->assertSame(-32002, $response['error']['code'] ?? null, json_encode($response, JSON_THROW_ON_ERROR));
        $this->assertSame('Forbidden: no unlink access to a linked record', $response['error']['message']);
        $this->assertContains('unlink orders/locked', $asked);
        $this->assertTrue(DB::table('sp_attachments')->where('id', self::FILE)->exists());
        $this->assertSame(2, DB::table('sp_attachment_links')->where('attachment_id', self::FILE)->count());

        config(['attachments.access.record_authorizer' => fn (): bool => true]);
        $this->assertTrue($this->ok('attachment_delete', ['id' => self::FILE])['deleted']);
    }

}
