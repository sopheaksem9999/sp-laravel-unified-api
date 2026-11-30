<?php

declare(strict_types=1);

namespace Sopheak\Core\Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Sopheak\Core\Services\McpServerService;
use Sopheak\Core\Tests\TestCase;
use Sopheak\Core\Types\RecordTablePublic;
use Sopheak\Core\Types\RecordTableType;
use Sopheak\Core\Utilities\SchemaRegistryUtils;

/**
 * A JSON or JSONB column takes the document as an array or as a JSON-encoded
 * string (web clients and older SDKs send strings); both store the same JSON.
 * A string that is not a JSON object or list is a 422 that names the column.
 */
class JsonStringColumnsTest extends TestCase
{
    use RefreshDatabase;

    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);

        $app['config']->set('record.mcp.enabled', true);
        $app['config']->set('record.mcp.read_only', false);
    }

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('js_docs', function (Blueprint $table): void {
            $table->id();
            $table->string('title')->nullable();
            $table->json('settings')->nullable();
            $table->timestamps();
        });

        Config::set('record.default_validation', ['enabled' => true]);
        Config::set('record.tables', [
            'js_docs' => new RecordTableType(
                table: 'js_docs',
                pmsName: 'js_docs',
                hasTenantId: false,
                public: new RecordTablePublic(read: true, write: true),
                columns: [
                    'id' => ['type' => 'integer', 'nullable' => false],
                    'title' => ['type' => 'string', 'nullable' => true],
                    'settings' => ['type' => 'json', 'nullable' => true],
                    'created_at' => ['type' => 'datetime', 'nullable' => true],
                    'updated_at' => ['type' => 'datetime', 'nullable' => true],
                ],
            ),
        ]);
        SchemaRegistryUtils::refresh();
    }

    private function stored(int $id = 1): mixed
    {
        return json_decode((string) DB::table('js_docs')->where('id', $id)->value('settings'), false);
    }

    public function test_create_with_an_array_and_with_a_json_string_store_the_same_document(): void
    {
        $this->postJson('/api/js_docs', ['title' => 'a', 'settings' => ['theme' => 'dark', 'tags' => ['x']]])->assertSuccessful();
        $this->postJson('/api/js_docs', ['title' => 'b', 'settings' => '{"theme":"dark","tags":["x"]}'])->assertSuccessful();

        $this->assertEquals($this->stored(1), $this->stored(2));
        $this->assertSame('dark', $this->stored(2)->theme);
    }

    public function test_update_and_patch_take_a_json_string(): void
    {
        DB::table('js_docs')->insert(['id' => 1, 'title' => 'a', 'settings' => '{"old":true}']);

        $this->putJson('/api/js_docs/1', ['settings' => '{"a":1}'])->assertOk();
        $this->assertEquals((object) ['a' => 1], $this->stored());

        $this->patchJson('/api/js_docs/1', ['settings' => '{"b":2}'])->assertOk();
        $this->assertEquals((object) ['b' => 2], $this->stored());
    }

    public function test_an_empty_object_string_stays_an_object_and_an_empty_list_stays_a_list(): void
    {
        $this->postJson('/api/js_docs', ['title' => 'obj', 'settings' => '{}'])->assertSuccessful();
        $this->postJson('/api/js_docs', ['title' => 'list', 'settings' => '[]'])->assertSuccessful();

        $this->assertSame('{}', trim((string) DB::table('js_docs')->where('id', 1)->value('settings')), 'an empty object is not turned into a list');
        $this->assertSame('[]', trim((string) DB::table('js_docs')->where('id', 2)->value('settings')));
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function notADocument(): array
    {
        return [
            'plain text' => ['not json'],
            'broken json' => ['{"a":'],
            'a number' => ['5'],
            'a json string' => ['"text"'],
            'true' => ['true'],
        ];
    }

    #[DataProvider('notADocument')]
    public function test_a_string_that_is_not_a_json_object_or_list_is_a_422_naming_the_column(string $value): void
    {
        $this->postJson('/api/js_docs', ['title' => 'x', 'settings' => $value])
            ->assertStatus(422)
            ->assertJsonValidationErrorFor('settings', 'errors');

        $this->assertSame(0, DB::table('js_docs')->count(), 'nothing was written');
    }

    public function test_bulk_create_and_bulk_update_take_json_strings(): void
    {
        $this->postJson('/api/js_docs/bulk/create', ['data' => [
            ['title' => 'a', 'settings' => '{"n":1}'],
            ['title' => 'b', 'settings' => ['n' => 2]],
        ]])->assertStatus(200);

        $this->postJson('/api/js_docs/bulk/update', ['data' => [['id' => 1, 'settings' => '{"n":10}']]])->assertStatus(200);

        $this->assertEquals((object) ['n' => 10], $this->stored(1));
        $this->assertEquals((object) ['n' => 2], $this->stored(2));
    }

    public function test_a_bad_string_in_a_bulk_item_is_refused(): void
    {
        $this->postJson('/api/js_docs/bulk/create', ['data' => [['title' => 'a', 'settings' => 'nope']]])
            ->assertStatus(422);

        $this->assertSame(0, DB::table('js_docs')->count());
    }

    public function test_the_mcp_create_and_update_tools_take_json_strings(): void
    {
        $call = static fn (string $tool, array $arguments): array => (new McpServerService())->handleRequest(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => $arguments]]);

        $created = $call('create_js_docs', ['payload' => ['title' => 'm', 'settings' => '{"via":"mcp"}']]);
        $this->assertArrayNotHasKey('error', $created);
        $this->assertEquals((object) ['via' => 'mcp'], $this->stored(1));

        $updated = $call('update_js_docs', ['id' => 1, 'payload' => ['settings' => '{"via":"mcp-update"}']]);
        $this->assertArrayNotHasKey('error', $updated);
        $this->assertEquals((object) ['via' => 'mcp-update'], $this->stored(1));
    }

    public function test_the_option_can_switch_the_string_form_off(): void
    {
        Config::set('record.json_columns', ['accept_strings' => false]);

        $this->postJson('/api/js_docs', ['title' => 'x', 'settings' => '{"a":1}'])->assertStatus(422);
        $this->postJson('/api/js_docs', ['title' => 'y', 'settings' => ['a' => 1]])->assertSuccessful();
    }
}
