<?php

declare(strict_types=1);

namespace Sopheak\Core\Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Sopheak\Core\Services\McpServerService;
use Sopheak\Core\Tests\TestCase;
use Sopheak\Core\Types\RecordTablePublic;
use Sopheak\Core\Types\RecordTableType;
use Sopheak\Core\Utilities\SchemaRegistryUtils;

/**
 * A JSON column holding an empty object is read back as `{}`, and an empty list as `[]`:
 * PHP's assoc decode turns both into an empty array, so a client could not tell them apart.
 * The tests look at the raw response text, because decoding it in PHP would hide the difference.
 */
class JsonEmptyObjectReadTest extends TestCase
{
    use RefreshDatabase;

    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);

        $app['config']->set('record.mcp.enabled', true);
        $app['config']->set('cache.default', 'array');
        $app['config']->set('cache.stores.array.serialize', true);
        $app['config']->set('cache.serializable_classes', false);
    }

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('jr_docs', function (Blueprint $table): void {
            $table->id();
            $table->string('title')->nullable();
            $table->json('settings')->nullable();
            $table->json('tags')->nullable();
            $table->timestamps();
        });

        DB::table('jr_docs')->insert([
            ['id' => 1, 'title' => 'empty', 'settings' => '{}', 'tags' => '[]'],
            ['id' => 2, 'title' => 'full', 'settings' => '{"a":1}', 'tags' => '["x"]'],
        ]);

        Config::set('record.tables', [
            'jr_docs' => new RecordTableType(
                table: 'jr_docs',
                pmsName: 'jr_docs',
                hasTenantId: false,
                disableCache: false,
                public: new RecordTablePublic(read: true, write: true),
                columns: [
                    'id' => ['type' => 'integer', 'nullable' => false],
                    'title' => ['type' => 'string', 'nullable' => true],
                    'settings' => ['type' => 'json', 'nullable' => true],
                    'tags' => ['type' => 'json', 'nullable' => true],
                    'created_at' => ['type' => 'datetime', 'nullable' => true],
                    'updated_at' => ['type' => 'datetime', 'nullable' => true],
                ],
            ),
        ]);
        SchemaRegistryUtils::refresh();
    }

    public function test_a_single_read_keeps_an_empty_object_an_object_and_an_empty_list_a_list(): void
    {
        $raw = (string) $this->getJson('/api/jr_docs/1')->assertOk()->getContent();

        $this->assertStringContainsString('"settings":{}', $raw);
        $this->assertStringContainsString('"tags":[]', $raw);
    }

    public function test_a_list_read_keeps_them_apart_too(): void
    {
        $raw = (string) $this->getJson('/api/jr_docs')->assertOk()->getContent();

        $this->assertStringContainsString('"settings":{}', $raw);
        $this->assertStringContainsString('"tags":[]', $raw);
        $this->assertStringContainsString('"settings":{"a":1}', $raw, 'a full object is unchanged');
        $this->assertStringContainsString('"tags":["x"]', $raw);
    }

    public function test_the_second_read_from_the_cache_is_the_same(): void
    {
        $routes = ['/api/jr_docs/1', '/api/jr_docs'];
        foreach ($routes as $route) {
            $this->getJson($route)->assertOk();
        }

        DB::table('jr_docs')->where('id', 1)->update(['title' => 'changed in database']);

        foreach ($routes as $route) {
            $body = (string) $this->getJson($route)->assertOk()->getContent();

            $this->assertStringContainsString('"title":"empty"', $body);
            $this->assertStringContainsString('"settings":{}', $body);
            $this->assertStringContainsString('"tags":[]', $body);
        }
    }

    public function test_the_mcp_read_tool_keeps_them_apart(): void
    {
        $result = (new McpServerService())->handleRequest(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => [
            'name' => 'read_jr_docs',
            'arguments' => ['id' => 1],
        ]]);

        $raw = (string) json_encode($result['result']['structuredContent']);

        $this->assertStringContainsString('"settings":{}', $raw);
        $this->assertStringContainsString('"tags":[]', $raw);
    }

    public function test_an_explicit_json_cast_keeps_them_apart_too(): void
    {
        Config::set('record.tables', [
            'jr_docs' => new RecordTableType(
                table: 'jr_docs',
                pmsName: 'jr_docs',
                hasTenantId: false,
                disableCache: false,
                public: new RecordTablePublic(read: true, write: true),
                columns: [
                    'id' => ['type' => 'integer', 'nullable' => false],
                    'title' => ['type' => 'string', 'nullable' => true],
                    'settings' => ['type' => 'text', 'nullable' => true],
                    'tags' => ['type' => 'text', 'nullable' => true],
                ],
                casting: ['settings' => 'json', 'tags' => 'array'],
            ),
        ]);
        SchemaRegistryUtils::refresh();

        $raw = (string) $this->getJson('/api/jr_docs/1')->assertOk()->getContent();

        $this->assertStringContainsString('"settings":{}', $raw);
        $this->assertStringContainsString('"tags":[]', $raw);
    }
}
