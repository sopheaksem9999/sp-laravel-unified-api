<?php

declare(strict_types=1);

namespace Sopheak\Core\Tests\Feature;

use Illuminate\Auth\GenericUser;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Sopheak\Core\Mcp\McpPrincipal;
use Sopheak\Core\Services\McpServerService;
use Sopheak\Core\Tests\TestCase;
use Sopheak\Core\Utilities\SchemaRegistryUtils;

class McpAttachmentFolderToolsTest extends TestCase
{
    private const string TENANT_A = 'tenant-a';

    private const string OTHER_FOLDER = '99999999-9999-4999-8999-999999999999';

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

        Schema::dropIfExists('sp_attachment_folders');
        Schema::create('sp_attachment_folders', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('tenant_id')->nullable();
            $table->string('name');
            $table->string('parent_id')->nullable();
            $table->string('scope');
            $table->string('visibility');
            $table->string('owner_type')->nullable();
            $table->string('owner_id')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();
        });
        SchemaRegistryUtils::refresh();

        $this->granted = ['view:attachment', 'create:attachment'];
        config(['record.authorization' => fn (mixed $user, string $permission): bool => in_array($permission, $this->granted, true)]);
        auth('api')->setUser(new GenericUser(['id' => 7]));
        request()->attributes->set('resolved_tenant_id', self::TENANT_A);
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
     * @param array<string, mixed> $filter
     * @return list<string>
     */
    private function names(array $filter = []): array
    {
        $names = array_column($this->ok('attachment_folder_list', $filter)['data'], 'name');
        sort($names);

        return $names;
    }

    private function seedOtherTenantFolder(): void
    {
        DB::table('sp_attachment_folders')->insert(['id' => self::OTHER_FOLDER, 'tenant_id' => 'tenant-b', 'name' => 'Secret', 'scope' => 'internal', 'visibility' => 'private']);
    }

    public function test_creates_nested_folder(): void
    {
        $parent = $this->ok('attachment_folder_create', ['name' => 'Speedx']);
        $child = $this->ok('attachment_folder_create', ['name' => 'Spec', 'parent_id' => $parent['id']]);

        $this->assertSame(['id', 'name', 'parent_id', 'visibility', 'created_at'], array_keys($child));
        $this->assertSame($parent['id'], $child['parent_id']);
        $this->assertNull($parent['parent_id']);
        $this->assertSame('private', $child['visibility']);
        $row = (array) DB::table('sp_attachment_folders')->where('id', $child['id'])->first();
        $this->assertSame(self::TENANT_A, $row['tenant_id']);
        $this->assertSame('internal', $row['scope']);
    }

    public function test_list_filters_by_parent_and_name_within_the_tenant(): void
    {
        $this->seedOtherTenantFolder();
        $parent = $this->ok('attachment_folder_create', ['name' => 'Speedx']);
        $this->ok('attachment_folder_create', ['name' => 'Spec', 'parent_id' => $parent['id']]);

        $this->assertSame(['Spec', 'Speedx'], $this->names());
        $this->assertSame(['Spec'], $this->names(['parent_id' => $parent['id']]));
        $this->assertSame(['Speedx'], $this->names(['name' => 'Speedx']));
        $this->assertSame([], $this->names(['name' => 'Spee']));
        $this->assertSame([], $this->names(['name' => 'Secret']));
    }

    public function test_list_pages_by_cursor(): void
    {
        $this->ok('attachment_folder_create', ['name' => 'A']);
        $this->ok('attachment_folder_create', ['name' => 'B']);

        $first = $this->ok('attachment_folder_list', ['limit' => 1]);
        $second = $this->ok('attachment_folder_list', ['limit' => 1, 'cursor' => $first['next_cursor']]);

        $this->assertNotNull($first['next_cursor']);
        $this->assertNull($second['next_cursor']);
        $this->assertNotSame($first['data'][0]['id'], $second['data'][0]['id']);
    }

    public function test_parent_from_other_tenant_is_refused(): void
    {
        $this->seedOtherTenantFolder();

        $response = $this->rpc('attachment_folder_create', ['name' => 'X', 'parent_id' => self::OTHER_FOLDER]);

        $this->assertTrue($response['result']['isError'] ?? false, json_encode($response, JSON_THROW_ON_ERROR));
        $this->assertSame('Parent folder not found', $response['result']['content'][0]['text']);
        $this->assertSame(1, DB::table('sp_attachment_folders')->count());
    }

    public function test_bad_arguments_name_the_argument(): void
    {
        foreach ([[[], 'name'], [['name' => '  '], 'name'], [['name' => str_repeat('a', 256)], 'name'], [['name' => 'a', 'scope' => 'x'], 'scope']] as [$arguments, $named]) {
            $response = $this->rpc('attachment_folder_create', $arguments);
            $this->assertSame(-32602, $response['error']['code'] ?? null, json_encode($response, JSON_THROW_ON_ERROR));
            $this->assertStringContainsString($named, (string) $response['error']['message']);
        }
    }

    public function test_refusal_names_the_permission(): void
    {
        $this->granted = [];

        $create = $this->rpc('attachment_folder_create', ['name' => 'X']);
        $list = $this->rpc('attachment_folder_list', []);

        $this->assertSame([-32002, 'Forbidden: missing permission create:attachment'], [$create['error']['code'], $create['error']['message']]);
        $this->assertSame([-32002, 'Forbidden: missing permission view:attachment'], [$list['error']['code'], $list['error']['message']]);
        $this->assertSame(0, DB::table('sp_attachment_folders')->count());
    }

    public function test_refusal_names_the_scope(): void
    {
        $principal = new McpPrincipal(scopes: ['mcp:read', 'mcp:write', 'attachment:read']);

        request()->attributes->set(McpPrincipal::ATTRIBUTE, $principal);
        $response = $this->rpc('attachment_folder_create', ['name' => 'X']);

        $this->assertSame('Forbidden: missing scope attachment:write', $response['error']['message'] ?? null, json_encode($response, JSON_THROW_ON_ERROR));
    }
}
