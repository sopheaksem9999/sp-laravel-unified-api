<?php

declare(strict_types=1);

namespace Sopheak\Core\Tests\Feature;

use Illuminate\Auth\GenericUser;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Sopheak\Core\Services\McpServerService;
use Sopheak\Core\Tests\TestCase;
use Sopheak\Core\Types\RecordTableType;
use Sopheak\Core\Utilities\SchemaRegistryUtils;

/**
 * `sp_attachments` kept from MCP agents (`mcp` / `mcpActions` on the table) also keeps the attachment tools
 * from them: not listed, and a call is -32601, as for the generated tools of a hidden table.
 */
class McpAttachmentExposureTest extends TestCase
{
    private const array READ = ['attachment_list', 'attachment_get', 'attachment_read', 'attachment_folder_list'];

    private const array WRITE = ['attachment_upload', 'attachment_create_upload_url', 'attachment_complete_upload', 'attachment_folder_create'];

    private const array CHANGE = ['attachment_move', 'attachment_delete'];

    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);

        $app['config']->set('record.id_type', 'uuid');
        $attachments = require __DIR__ . '/../../config/sp-attachments.php';
        $app['config']->set('attachments.tables', $attachments['tables']);
        $app['config']->set('attachments.enabled', true);
        $app['config']->set('record.mcp.enabled', true);
        $app['config']->set('record.mcp.read_only', false);
        $app['config']->set('record.mcp.attachments.enabled', true);
    }

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Schema::dropIfExists('sp_attachments');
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
        SchemaRegistryUtils::refresh();
        auth('api')->setUser(new GenericUser(['id' => 7]));
        config(['record.authorization' => static fn (): bool => true]);
    }

    private function table(): RecordTableType
    {
        // The config object is the source the registry is rebuilt from (tools/list refreshes it), so change that one.
        $table = config('attachments.tables')['sp_attachments'];
        $this->assertInstanceOf(RecordTableType::class, $table);

        return $table;
    }

    /**
     * @return list<string>
     */
    private function listed(): array
    {
        SchemaRegistryUtils::refresh();
        $tools = (new McpServerService())->handleRequest(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])['result']['tools'];

        return array_values(array_filter(array_column($tools, 'name'), static fn (string $name): bool => str_starts_with($name, 'attachment_')));
    }

    /**
     * @return array<string, mixed>
     */
    private function callTool(string $tool): array
    {
        SchemaRegistryUtils::refresh();
        return (new McpServerService())->handleRequest(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => []]]);
    }

    /**
     * @param list<string> $names
     */
    private function assertRefused(array $names): void
    {
        foreach ($names as $name) {
            $this->assertSame(-32601, $this->callTool($name)['error']['code'] ?? null, $name);
        }
    }

    public function test_exposed_table_lists_all_tools_and_they_are_callable(): void
    {
        $listed = $this->listed();
        sort($listed);
        $expected = array_merge(self::READ, self::WRITE, self::CHANGE);
        sort($expected);
        $this->assertSame($expected, $listed);

        // Callable: past the exposure gate the tool answers its own argument error, not -32601.
        $this->assertSame(-32602, $this->callTool('attachment_get')['error']['code'] ?? null);
        $this->assertSame(-32602, $this->callTool('attachment_upload')['error']['code'] ?? null);
    }

    public function test_hidden_table_removes_every_tool_and_refuses_calls(): void
    {
        $this->table()->mcp = false;

        $this->assertSame([], $this->listed());
        $this->assertRefused(array_merge(self::READ, self::WRITE, self::CHANGE));
    }

    public function test_allowlist_mode_needs_the_opt_in(): void
    {
        config(['record.mcp.mode' => 'allowlist']);

        $this->assertSame([], $this->listed());
        $this->assertRefused(['attachment_get', 'attachment_upload']);

        $this->table()->mcp = true;
        $this->assertCount(10, $this->listed());
    }

    public function test_read_actions_expose_only_the_read_tools(): void
    {
        $this->table()->mcpActions = ['list', 'read'];

        $listed = $this->listed();
        sort($listed);
        $expected = self::READ;
        sort($expected);
        $this->assertSame($expected, $listed);
        $this->assertRefused(self::WRITE);
    }

    public function test_create_action_exposes_only_the_write_tools(): void
    {
        $this->table()->mcpActions = ['create'];

        $listed = $this->listed();
        sort($listed);
        $expected = self::WRITE;
        sort($expected);
        $this->assertSame($expected, $listed);
        $this->assertRefused(self::READ);
    }

    public function test_list_and_read_are_decided_separately(): void
    {
        $this->table()->mcpActions = ['read'];

        $listed = $this->listed();
        sort($listed);
        $this->assertSame(['attachment_get', 'attachment_read'], $listed);
        $this->assertRefused(['attachment_list']);
    }
}
