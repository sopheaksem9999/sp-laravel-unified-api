<?php

declare(strict_types=1);

namespace Sopheak\Core\Tests\Feature;

use TypeError;
use Illuminate\Auth\GenericUser;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Sopheak\Core\Mcp\Attachments\AttachmentToolSupport;
use Sopheak\Core\Mcp\McpPrincipal;
use Sopheak\Core\Services\McpServerService;
use Sopheak\Core\Tests\TestCase;
use Sopheak\Core\Utilities\SchemaRegistryUtils;

class McpAttachmentMetaToolsTest extends TestCase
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
        $app['config']->set('record.mcp.enabled', true);
        $app['config']->set('record.mcp.read_only', true);
        $app['config']->set('record.mcp.attachments.enabled', true);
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
        request()->attributes->set('resolved_tenant_id', self::TENANT_A);
    }

    /**
     * @param array<string, mixed> $overrides
     */
    private function row(array $overrides = []): string
    {
        $id = (string) ($overrides['id'] ?? Str::uuid());
        DB::table('sp_attachments')->insert(array_merge([
            'id' => $id,
            'tenant_id' => self::TENANT_A,
            'title' => 'Report',
            'disk' => 'secret-disk',
            'path' => 'attachments/private/secret-path.pdf',
            'filename' => 'report.pdf',
            'mime_type' => 'application/pdf',
            'size' => 1234,
            'visibility' => 'private',
            'created_by' => '99',
            'created_at' => '2026-01-01 10:00:00',
            'updated_at' => '2026-01-01 10:00:00',
        ], $overrides, ['id' => $id]));

        return $id;
    }

    private function link(string $attachmentId, string $type, string $recordId, ?string $collection = null, string $tenant = self::TENANT_A): void
    {
        DB::table('sp_attachment_links')->insert([
            'tenant_id' => $tenant,
            'attachment_id' => $attachmentId,
            'record_type' => $type,
            'record_id' => $recordId,
            'collection_name' => $collection,
        ]);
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

    public function test_tools_are_listed_as_read_only(): void
    {
        $tools = (new McpServerService())->handleRequest(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])['result']['tools'];
        $byName = array_column($tools, null, 'name');

        $this->assertArrayHasKey('attachment_get', $byName);
        $this->assertArrayHasKey('attachment_list', $byName);
        $this->assertTrue($byName['attachment_get']['annotations']['readOnlyHint']);
        $this->assertTrue($byName['attachment_list']['annotations']['readOnlyHint']);
    }

    public function test_get_returns_meta_without_path_or_url(): void
    {
        $id = $this->row(['folder_id' => 'f-1']);
        $this->link($id, 'invoices', 'inv-1', 'scans');

        $meta = $this->ok('attachment_get', ['id' => $id]);

        $this->assertSame([
            'id' => $id,
            'title' => 'Report',
            'file_name' => 'report.pdf',
            'mime_type' => 'application/pdf',
            'size' => 1234,
            'visibility' => 'private',
            'folder_id' => 'f-1',
            'collection_name' => 'scans',
            'record_type' => 'invoices',
            'record_id' => 'inv-1',
            'created_at' => $meta['created_at'],
            'created_by' => '99',
        ], $meta);
        $this->assertNotEmpty($meta['created_at']);
        $encoded = json_encode($meta, JSON_THROW_ON_ERROR);
        foreach (['secret-disk', 'secret-path', 'path', 'disk', 'url'] as $leak) {
            $this->assertStringNotContainsString($leak, $encoded);
        }
    }

    public function test_get_omits_link_fields_when_unlinked(): void
    {
        $meta = $this->ok('attachment_get', ['id' => $this->row()]);

        $this->assertArrayNotHasKey('record_type', $meta);
        $this->assertArrayNotHasKey('record_id', $meta);
        $this->assertArrayNotHasKey('collection_name', $meta);
    }

    public function test_get_other_tenants_id_is_not_found(): void
    {
        $foreign = $this->row(['tenant_id' => self::TENANT_B]);
        $missing = (string) Str::uuid();

        $other = $this->rpc('attachment_get', ['id' => $foreign]);
        $absent = $this->rpc('attachment_get', ['id' => $missing]);

        $this->assertTrue($other['result']['isError']);
        $this->assertSame('Attachment not found', $other['result']['content'][0]['text']);
        $this->assertSame($absent['result']['content'][0]['text'], $other['result']['content'][0]['text']);
        $this->assertSame($absent, $this->normalize($other, $foreign, $missing));
    }

    /**
     * @param array<string, mixed> $response
     * @return array<string, mixed>
     */
    private function normalize(array $response, string $from, string $to): array
    {
        return json_decode(str_replace($from, $to, json_encode($response, JSON_THROW_ON_ERROR)), true, 512, JSON_THROW_ON_ERROR);
    }

    public function test_get_bad_uuid_is_invalid_params(): void
    {
        foreach (['not-a-uuid', '123', '', 'zzzzzzzz-zzzz-zzzz-zzzz-zzzzzzzzzzzz'] as $bad) {
            $this->assertSame(-32602, $this->rpc('attachment_get', ['id' => $bad])['error']['code'], $bad);
        }

        $this->assertSame(-32602, $this->rpc('attachment_get', ['id' => 5])['error']['code']);
        $this->assertSame(-32602, $this->rpc('attachment_get', [])['error']['code']);
    }

    public function test_unknown_argument_names_it(): void
    {
        $get = $this->rpc('attachment_get', ['id' => (string) Str::uuid(), 'path' => '/etc/passwd']);
        $list = $this->rpc('attachment_list', ['tenant_id' => 'x']);

        $this->assertSame(-32602, $get['error']['code']);
        $this->assertStringContainsString('path', $get['error']['message']);
        $this->assertSame(-32602, $list['error']['code']);
        $this->assertStringContainsString('tenant_id', $list['error']['message']);
    }

    public function test_list_filters_by_record_and_paginates(): void
    {
        $ids = [];
        for ($i = 1; $i <= 3; $i++) {
            $ids[$i] = $this->row(['title' => 'Doc ' . $i, 'created_at' => sprintf('2026-01-0%d 10:00:00', $i)]);
            $this->link($ids[$i], 'invoices', 'inv-1', 'scans');
        }

        $other = $this->row(['title' => 'Elsewhere']);
        $this->link($other, 'invoices', 'inv-2', 'scans');
        $this->row(['title' => 'Unlinked']);

        $first = $this->ok('attachment_list', ['record_type' => 'invoices', 'record_id' => 'inv-1', 'limit' => 2]);
        $this->assertCount(2, $first['data']);
        $this->assertIsString($first['next_cursor']);
        $this->assertNotSame('', $first['next_cursor']);

        $second = $this->ok('attachment_list', ['record_type' => 'invoices', 'record_id' => 'inv-1', 'limit' => 2, 'cursor' => $first['next_cursor']]);
        $this->assertCount(1, $second['data']);
        $this->assertNull($second['next_cursor']);

        $seen = array_merge(array_column($first['data'], 'id'), array_column($second['data'], 'id'));
        sort($seen);
        $expected = array_values($ids);
        sort($expected);
        $this->assertSame($expected, $seen);
        $this->assertSame('invoices', $first['data'][0]['record_type']);
        $this->assertSame('inv-1', $first['data'][0]['record_id']);
        $this->assertSame('scans', $first['data'][0]['collection_name']);
    }

    public function test_list_without_filters_is_tenant_scoped_and_ends_with_null_cursor(): void
    {
        $mine = $this->row();
        $this->row(['tenant_id' => self::TENANT_B]);

        $result = $this->ok('attachment_list', []);

        $this->assertSame([$mine], array_column($result['data'], 'id'));
        $this->assertNull($result['next_cursor']);
    }

    public function test_list_empty_result(): void
    {
        $this->assertSame(['data' => [], 'next_cursor' => null], $this->ok('attachment_list', ['record_type' => 'invoices', 'record_id' => 'none']));
    }

    public function test_list_filters_by_folder_and_collection(): void
    {
        $inFolder = $this->row(['folder_id' => 'f-9']);
        $this->row(['folder_id' => 'f-8']);
        $scan = $this->row();
        $this->link($scan, 'invoices', 'inv-1', 'scans');
        $other = $this->row();
        $this->link($other, 'invoices', 'inv-1', 'misc');

        $this->assertSame([$inFolder], array_column($this->ok('attachment_list', ['folder_id' => 'f-9'])['data'], 'id'));
        $this->assertSame([$scan], array_column($this->ok('attachment_list', ['collection_name' => 'scans'])['data'], 'id'));
        $this->assertSame([$other], array_column($this->ok('attachment_list', ['record_type' => 'invoices', 'record_id' => 'inv-1', 'collection_name' => 'misc'])['data'], 'id'));
    }

    public function test_list_record_type_without_record_id_is_invalid_params(): void
    {
        $typeOnly = $this->rpc('attachment_list', ['record_type' => 'invoices']);
        $idOnly = $this->rpc('attachment_list', ['record_id' => 'inv-1']);

        $this->assertSame(-32602, $typeOnly['error']['code']);
        $this->assertStringContainsString('record_id', $typeOnly['error']['message']);
        $this->assertSame(-32602, $idOnly['error']['code']);
        $this->assertStringContainsString('record_type', $idOnly['error']['message']);
    }

    public function test_list_limit_over_100_is_invalid_params(): void
    {
        foreach ([101, 0, -1, '5', 2.5, true] as $bad) {
            $response = $this->rpc('attachment_list', ['limit' => $bad]);
            $this->assertSame(-32602, $response['error']['code'], var_export($bad, true));
            $this->assertStringContainsString('limit', $response['error']['message']);
        }
    }

    public function test_list_limit_bounds_are_accepted(): void
    {
        for ($i = 0; $i < 3; $i++) {
            $this->row();
        }

        $one = $this->ok('attachment_list', ['limit' => 1]);
        $this->assertCount(1, $one['data']);
        $this->assertNotNull($one['next_cursor']);

        $this->assertCount(3, $this->ok('attachment_list', ['limit' => 100])['data']);
    }

    public function test_list_default_limit_is_25(): void
    {
        for ($i = 0; $i < 26; $i++) {
            $this->row();
        }

        $page = $this->ok('attachment_list', []);

        $this->assertCount(25, $page['data']);
        $this->assertNotNull($page['next_cursor']);
    }

    public function test_list_bad_cursor_is_invalid_params(): void
    {
        $this->assertSame(-32602, $this->rpc('attachment_list', ['cursor' => 5])['error']['code']);
    }

    public function test_row_hidden_without_view_permission_even_for_the_uploader(): void
    {
        $this->granted = [];
        $secret = $this->row(['created_by' => '99']);
        $own = $this->row(['created_by' => '7']);

        foreach ([$secret, $own] as $id) {
            $get = $this->rpc('attachment_get', ['id' => $id]);
            $this->assertTrue($get['result']['isError']);
            $this->assertSame('Attachment not found', $get['result']['content'][0]['text']);
        }

        $this->assertSame(-32002, $this->rpc('attachment_list', [])['error']['code']);
    }

    public function test_unauthenticated_caller_gets_32001(): void
    {
        auth('api')->forgetUser();

        $this->assertSame(-32001, $this->rpc('attachment_get', ['id' => (string) Str::uuid()])['error']['code']);
        $this->assertSame(-32001, $this->rpc('attachment_list', [])['error']['code']);
    }

    public function test_principal_without_read_scope_gets_32002(): void
    {
        $id = $this->row();
        request()->attributes->set(McpPrincipal::ATTRIBUTE, new McpPrincipal(scopes: ['mcp:read']));

        $this->assertSame(-32002, $this->rpc('attachment_get', ['id' => $id])['error']['code']);
        $this->assertSame(-32002, $this->rpc('attachment_list', [])['error']['code']);
    }

    public function test_principal_with_attachment_read_or_write_scope_passes(): void
    {
        $id = $this->row();

        foreach (['attachment:read', 'attachment:write'] as $scope) {
            request()->attributes->set(McpPrincipal::ATTRIBUTE, new McpPrincipal(scopes: ['mcp:read', $scope]));
            $this->assertSame($id, $this->ok('attachment_get', ['id' => $id])['id'], $scope);
        }
    }

    public function test_custom_scope_names_are_honoured(): void
    {
        config(['record.mcp.attachments.scopes.read' => 'files:see']);
        $id = $this->row();

        request()->attributes->set(McpPrincipal::ATTRIBUTE, new McpPrincipal(scopes: ['mcp:read', 'attachment:read']));
        $this->assertSame(-32002, $this->rpc('attachment_get', ['id' => $id])['error']['code']);

        request()->attributes->set(McpPrincipal::ATTRIBUTE, new McpPrincipal(scopes: ['mcp:read', 'files:see']));
        $this->assertSame($id, $this->ok('attachment_get', ['id' => $id])['id']);
    }

    public function test_no_principal_passes_scope_check(): void
    {
        $id = $this->row();

        $this->assertSame($id, $this->ok('attachment_get', ['id' => $id])['id']);
    }

    public function test_created_by_shown_to_view_permission_holder(): void
    {
        $theirs = $this->row(['created_by' => '99']);

        $this->assertSame('99', $this->ok('attachment_get', ['id' => $theirs])['created_by']);
    }

    public function test_created_by_shown_only_to_a_view_permission_holder(): void
    {
        $base = ['id' => 'x', 'filename' => 'a.txt', 'mime_type' => 'text/plain', 'size' => 1, 'visibility' => 'private', 'created_at' => 'now'];

        $this->granted = ['view:attachment'];
        $this->assertSame('7', AttachmentToolSupport::meta($base + ['created_by' => 7])['created_by']);

        $this->granted = [];
        $this->assertArrayNotHasKey('created_by', AttachmentToolSupport::meta($base + ['created_by' => '7']));
    }

    public function test_created_by_omitted_when_the_row_has_none(): void
    {
        $id = $this->row(['created_by' => null]);

        $this->assertArrayNotHasKey('created_by', $this->ok('attachment_get', ['id' => $id]));
    }

    public function test_list_next_cursor_is_null_when_the_page_is_exactly_full(): void
    {
        $this->row();
        $this->row();

        $page = $this->ok('attachment_list', ['limit' => 2]);

        $this->assertCount(2, $page['data']);
        $this->assertNull($page['next_cursor']);
    }

    public function test_list_pages_cover_every_row_once(): void
    {
        $expected = [];
        for ($i = 0; $i < 5; $i++) {
            $expected[] = $this->row();
        }

        $seen = [];
        $cursor = null;
        for ($guard = 0; $guard < 10; ++$guard) {
            $page = $this->ok('attachment_list', array_filter(['limit' => 2, 'cursor' => $cursor]));
            $seen = array_merge($seen, array_column($page['data'], 'id'));
            $cursor = $page['next_cursor'];
            if (null === $cursor) {
                break;
            }
        }

        sort($expected);
        sort($seen);
        $this->assertSame($expected, $seen);
    }

    public function test_list_for_a_record_honours_the_record_authorizer(): void
    {
        $id = $this->row();
        $this->link($id, 'invoices', 'inv-1');
        $calls = [];

        config(['attachments.access.record_authorizer' => static function (mixed $request, string $action, ?string $table, mixed $recordId) use (&$calls): bool {
            $calls[] = [$action, $table, $recordId];

            return false;
        }]);
        $denied = $this->rpc('attachment_list', ['record_type' => 'invoices', 'record_id' => 'inv-1']);
        $this->assertTrue($denied['result']['isError']);
        $this->assertSame('Attachment not found', $denied['result']['content'][0]['text']);
        $this->assertSame([['read', 'invoices', 'inv-1']], $calls);

        config(['attachments.access.record_authorizer' => static fn (): bool => true]);
        $this->assertSame([$id], array_column($this->ok('attachment_list', ['record_type' => 'invoices', 'record_id' => 'inv-1'])['data'], 'id'));
    }

    public function test_list_for_a_record_that_does_not_exist_is_not_found_when_validation_is_on(): void
    {
        config(['attachments.access.validate_record_exists' => true]);

        $response = $this->rpc('attachment_list', ['record_type' => 'sp_attachments', 'record_id' => (string) Str::uuid()]);

        $this->assertTrue($response['result']['isError']);
        $this->assertSame('Attachment not found', $response['result']['content'][0]['text']);
    }

    public function test_a_database_error_in_the_lookup_gives_the_fixed_not_found_and_logs_without_the_message(): void
    {
        Log::spy();
        Schema::drop('sp_attachments');

        $response = $this->rpc('attachment_get', ['id' => (string) Str::uuid()]);

        $this->assertTrue($response['result']['isError']);
        $this->assertSame('Attachment not found', $response['result']['content'][0]['text']);
        Log::shouldHaveReceived('warning')->once()->withArgs(static fn (string $message, array $context): bool => 'MCP attachment lookup failed.' === $message
            && [] !== $context
            && ['exception'] === array_keys($context)
            && !str_contains(json_encode($context, JSON_THROW_ON_ERROR), 'sp_attachments'));
    }

    public function test_an_error_that_is_not_an_exception_gives_the_fixed_not_found_and_logs_the_class_only(): void
    {
        Log::spy();
        DB::listen(static function (): void {
            throw new TypeError('secret internal detail');
        });

        $response = $this->rpc('attachment_get', ['id' => (string) Str::uuid()]);

        $this->assertTrue($response['result']['isError']);
        $this->assertSame('Attachment not found', $response['result']['content'][0]['text']);
        Log::shouldHaveReceived('warning')->once()->with('MCP attachment lookup failed.', ['exception' => TypeError::class]);
    }

    public function test_links_of_another_tenant_never_show_in_the_metadata(): void
    {
        $id = $this->row();
        // The other tenant's link comes first, so an unscoped lookup would pick it.
        $this->link($id, 'secrets', 'other-1', 'private-box', self::TENANT_B);

        $get = $this->ok('attachment_get', ['id' => $id]);
        $this->assertArrayNotHasKey('record_type', $get);
        $this->assertArrayNotHasKey('record_id', $get);
        $this->assertArrayNotHasKey('collection_name', $get);
        $this->assertArrayNotHasKey('record_type', $this->ok('attachment_list', [])['data'][0]);

        $this->link($id, 'invoices', 'inv-1', 'scans');

        $this->assertSame('invoices', $this->ok('attachment_get', ['id' => $id])['record_type']);
        $this->assertSame('invoices', $this->ok('attachment_list', [])['data'][0]['record_type']);
    }
}
