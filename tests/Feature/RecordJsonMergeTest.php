<?php

declare(strict_types=1);

namespace Sopheak\Core\Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use Sopheak\Core\Services\McpServerService;
use Sopheak\Core\Tests\TestCase;
use Sopheak\Core\Types\RecordColumnType;
use Sopheak\Core\Types\RecordTablePublic;
use Sopheak\Core\Types\RecordTableType;
use Sopheak\Core\Utilities\RecordUtils;
use Sopheak\Core\Utilities\SchemaRegistryUtils;

/**
 * A JSON column with `writeMode: 'merge'` takes an update as a JSON Merge Patch
 * (RFC 7386): objects merge key by key, `null` removes a key, anything else
 * replaces. The read, merge and write happen in one transaction under a row lock.
 */
class RecordJsonMergeTest extends TestCase
{
    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);

        $app['config']->set('record.mcp.enabled', true);
        $app['config']->set('record.mcp.read_only', false);
        $app['config']->set('record.tables', [
            'jm_docs' => new RecordTableType(
                table: 'jm_docs',
                pmsName: 'jm_docs',
                hasTenantId: false,
                public: new RecordTablePublic(read: true, write: true),
                columns: [
                    'id' => ['type' => 'bigint', 'nullable' => false],
                    'title' => ['type' => 'string', 'nullable' => true],
                    'settings' => new RecordColumnType(type: 'jsonb', writeMode: 'merge'),
                    'prefs' => ['type' => 'json', 'writeMode' => 'merge', 'nullable' => true],
                    'plain' => ['type' => 'jsonb', 'nullable' => true],
                    'created_at' => ['type' => 'datetime', 'nullable' => true],
                    'updated_at' => ['type' => 'datetime', 'nullable' => true],
                ],
            ),
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('jm_docs', function (Blueprint $table): void {
            $table->id();
            $table->string('title')->nullable();
            $table->text('settings')->nullable();
            $table->text('prefs')->nullable();
            $table->text('plain')->nullable();
            $table->timestamps();
        });
        DB::table('jm_docs')->insert(['id' => 1, 'title' => 't', 'settings' => '{"theme":"light","lang":"en","ui":{"a":1,"b":2},"tags":["x","y"]}', 'prefs' => null, 'plain' => '{"keep":"me"}']);

        SchemaRegistryUtils::refresh();
    }

    public function test_an_update_merges_into_the_stored_object_instead_of_replacing_it(): void
    {
        $this->putJson('/api/jm_docs/1', ['settings' => ['theme' => 'dark']])->assertOk();

        $stored = $this->stored('settings');
        $this->assertSame('dark', $stored['theme']);
        $this->assertSame('en', $stored['lang'], 'the keys the patch did not name are kept');
        $this->assertSame(['a' => 1, 'b' => 2], $stored['ui']);
    }

    public function test_nested_objects_merge_recursively(): void
    {
        $this->putJson('/api/jm_docs/1', ['settings' => ['ui' => ['b' => 3, 'c' => 4]]])->assertOk();

        $this->assertSame(['a' => 1, 'b' => 3, 'c' => 4], $this->stored('settings')['ui']);
    }

    public function test_null_removes_a_key(): void
    {
        $this->putJson('/api/jm_docs/1', ['settings' => ['lang' => null, 'ui' => ['a' => null]]])->assertOk();

        $stored = $this->stored('settings');
        $this->assertArrayNotHasKey('lang', $stored);
        $this->assertSame(['b' => 2], $stored['ui']);
    }

    public function test_a_list_replaces_the_stored_list(): void
    {
        $this->putJson('/api/jm_docs/1', ['settings' => ['tags' => ['z']]])->assertOk();

        $this->assertSame(['z'], $this->stored('settings')['tags']);
    }

    public function test_a_json_string_is_merged_the_same_way(): void
    {
        $this->putJson('/api/jm_docs/1', ['settings' => '{"theme":"dark"}'])->assertOk();

        $stored = $this->stored('settings');
        $this->assertSame('dark', $stored['theme']);
        $this->assertSame('en', $stored['lang']);
    }

    public function test_an_empty_object_changes_nothing(): void
    {
        $before = DB::table('jm_docs')->value('settings');

        $this->putJson('/api/jm_docs/1', ['settings' => '{}'])->assertOk();

        $this->assertSame(json_decode((string) $before, true), $this->stored('settings'));
    }

    public function test_an_empty_list_over_a_list_stays_a_list(): void
    {
        $this->putJson('/api/jm_docs/1', ['settings' => ['tags' => []]])->assertOk();

        $this->assertStringContainsString('"tags":[]', (string) DB::table('jm_docs')->value('settings'), 'clearing a list must not turn it into an object');
        $this->assertSame('en', $this->stored('settings')['lang']);
    }

    public function test_a_string_that_is_not_json_is_refused_for_a_merge_column(): void
    {
        $before = DB::table('jm_docs')->value('settings');

        $this->putJson('/api/jm_docs/1', ['settings' => 'not json at all'])->assertStatus(422);

        $this->assertSame($before, DB::table('jm_docs')->value('settings'), 'the document was not wiped');
    }

    public function test_the_array_form_of_a_column_is_validated_too(): void
    {
        foreach ([['type' => 'text', 'writeMode' => 'merge'], ['type' => 'jsonb', 'writeMode' => 'merg']] as $column) {
            try {
                new RecordTableType(table: 'x', columns: ['c' => $column]);
                $this->fail('An invalid writeMode was accepted: ' . json_encode($column));
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString('writeMode', $e->getMessage());
            }
        }
    }

    public function test_an_empty_stored_value_takes_the_patch(): void
    {
        $this->putJson('/api/jm_docs/1', ['prefs' => ['font' => 'mono', 'size' => null]])->assertOk();

        $this->assertSame(['font' => 'mono'], $this->stored('prefs'));
    }

    public function test_an_empty_nested_object_survives_a_merge(): void
    {
        DB::table('jm_docs')->update(['settings' => '{"keep":{},"theme":"light"}']);

        $this->putJson('/api/jm_docs/1', ['settings' => '{"theme":"dark"}'])->assertOk();

        $this->assertStringContainsString('"keep":{}', (string) DB::table('jm_docs')->value('settings'), 'an empty object must not turn into an empty list');
    }

    public function test_a_column_without_write_mode_is_replaced(): void
    {
        $this->putJson('/api/jm_docs/1', ['plain' => '{"other":1}'])->assertOk();

        $this->assertSame(['other' => 1], $this->stored('plain'));
    }

    public function test_the_response_shows_the_merged_value(): void
    {
        $response = $this->putJson('/api/jm_docs/1', ['settings' => ['theme' => 'dark']]);

        $settings = $response->json('data.settings');
        $settings = is_string($settings) ? json_decode($settings, true) : $settings;
        $this->assertSame('dark', $settings['theme']);
        $this->assertSame('en', $settings['lang']);
    }

    public function test_the_mcp_update_tool_merges_too(): void
    {
        $result = (new McpServerService())->handleRequest([
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
            'params' => ['name' => 'update_jm_docs', 'arguments' => ['id' => 1, 'payload' => ['settings' => ['theme' => 'dark']]]],
        ])['result'];

        $this->assertArrayNotHasKey('isError', $result);
        $this->assertSame('en', $this->stored('settings')['lang']);
    }

    public function test_write_mode_only_fits_a_json_column(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('JSON');
        new RecordColumnType(type: 'string', writeMode: 'merge');
    }

    public function test_an_unknown_write_mode_is_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('upsert');
        new RecordColumnType(type: 'jsonb', writeMode: 'upsert');
    }

    public function test_the_merge_patch_rules_on_their_own(): void
    {
        $merge = static fn (string $stored, string $patch): string => json_encode(RecordUtils::jsonMergePatch(json_decode($stored), json_decode($patch)));

        // The examples of RFC 7386, appendix A.
        $this->assertSame('{"a":"z"}', $merge('{"a":"b"}', '{"a":"z"}'));
        $this->assertSame('{"a":{"b":"d"}}', $merge('{"a":{"b":"c"}}', '{"a":{"b":"d"}}'));
        $this->assertSame('{"a":{"b":"c","d":"e"}}', $merge('{"a":{"b":"c"}}', '{"a":{"d":"e"}}'));
        $this->assertSame('{"b":"c"}', $merge('{"a":"b","b":"c"}', '{"a":null}'));
        $this->assertSame('{"a":[1]}', $merge('{"a":["b"]}', '{"a":[1]}'));
        $this->assertSame('["c"]', $merge('["a","b"]', '["c"]'));
        $this->assertSame('{"a":"foo"}', $merge('{"a":"foo"}', '{"e":null}'));
        $this->assertSame('{"a":{"bb":{}}}', $merge('{}', '{"a":{"bb":{"ccc":null}}}'));
        $this->assertSame('"x"', $merge('{"a":1}', '"x"'));
    }

    /**
     * @return array<string, mixed>
     */
    private function stored(string $column): array
    {
        return json_decode((string) DB::table('jm_docs')->value($column), true, 512, JSON_THROW_ON_ERROR);
    }
}
