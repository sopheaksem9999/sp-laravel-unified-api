<?php

declare(strict_types=1);

namespace Sopheak\Core\Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Sopheak\Core\Constants\HttpErrorCodeConstant;
use Sopheak\Core\Services\McpServerService;
use Sopheak\Core\Tests\TestCase;
use Sopheak\Core\Types\RecordTablePublic;
use Sopheak\Core\Types\RecordTableType;
use Sopheak\Core\Utilities\SchemaRegistryUtils;

/**
 * `versionColumn` turns on optimistic concurrency for updates: a client that
 * sends `expected_version` is refused with 409 and the stored record when
 * someone else changed the row first, and every update bumps the version in
 * the same statement that checks it.
 */
class RecordVersionConcurrencyTest extends TestCase
{
    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);

        $app['config']->set('record.mcp.enabled', true);
        $app['config']->set('record.mcp.read_only', false);
        $app['config']->set('record.tables', [
            'vc_docs' => $this->table('vc_docs', versionColumn: 'version'),
            'vc_plain' => $this->table('vc_plain'),
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['vc_docs', 'vc_plain'] as $name) {
            Schema::create($name, function (Blueprint $table): void {
                $table->id();
                $table->string('title')->nullable();
                $table->string('secret')->nullable();
                $table->unsignedInteger('version')->default(1);
                $table->timestamps();
            });
            DB::table($name)->insert(['id' => 1, 'title' => 'first', 'secret' => 's3cret', 'version' => 1]);
        }

        SchemaRegistryUtils::refresh();
    }

    public function test_an_update_without_expected_version_still_bumps_the_version(): void
    {
        $this->putJson('/api/vc_docs/1', ['title' => 'second'])->assertOk()->assertJsonPath('data.version', 2);

        $this->assertSame(2, (int) DB::table('vc_docs')->value('version'));
    }

    public function test_a_single_read_sends_the_version_as_an_etag(): void
    {
        $this->getJson('/api/vc_docs/1')->assertOk()->assertHeader('ETag', '"1"');

        $this->assertNull($this->getJson('/api/vc_plain/1')->assertOk()->headers->get('ETag'), 'an unversioned table sends no ETag');
    }

    public function test_if_match_with_the_current_etag_updates_and_bumps(): void
    {
        $this->putJson('/api/vc_docs/1', ['title' => 'second'], ['If-Match' => '"1"'])
            ->assertOk()
            ->assertJsonPath('data.version', 2);
    }

    public function test_a_stale_if_match_answers_409_with_the_stored_record(): void
    {
        $this->putJson('/api/vc_docs/1', ['title' => 'mine'])->assertOk();

        $this->putJson('/api/vc_docs/1', ['title' => 'theirs'], ['If-Match' => '"1"'])
            ->assertStatus(409)
            ->assertJsonPath('error_code', HttpErrorCodeConstant::VERSION_CONFLICT)
            ->assertJsonPath('errors.current_record.title', 'mine');

        $this->assertSame('mine', DB::table('vc_docs')->value('title'));
    }

    public function test_a_body_expected_version_wins_over_if_match(): void
    {
        $this->putJson('/api/vc_docs/1', ['title' => 'second', 'expected_version' => 1], ['If-Match' => '"99"'])
            ->assertOk();
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function unusableIfMatch(): array
    {
        return [
            'weak etag' => ['W/"1"'],
            'not a number' => ['"abc"'],
            'unquoted' => ['1'],
            'a list' => ['"1", "2"'],
            'empty quotes' => ['""'],
            'negative' => ['"-1"'],
            'trailing junk' => ['"1"x'],
        ];
    }

    #[DataProvider('unusableIfMatch')]
    public function test_an_if_match_the_server_cannot_use_refuses_the_write_and_changes_nothing(string $header): void
    {
        $this->putJson('/api/vc_docs/1', ['title' => 'second'], ['If-Match' => $header])
            ->assertStatus(412)
            ->assertJsonPath('success', false);

        $this->assertSame('first', DB::table('vc_docs')->value('title'), 'the refused write changed nothing');
        $this->assertSame(1, (int) DB::table('vc_docs')->value('version'));
    }

    public function test_an_unusable_if_match_is_refused_even_when_the_body_has_expected_version(): void
    {
        $this->putJson('/api/vc_docs/1', ['title' => 'second', 'expected_version' => 1], ['If-Match' => 'W/"1"'])
            ->assertStatus(412);

        $this->assertSame('first', DB::table('vc_docs')->value('title'));
    }

    public function test_star_and_a_missing_or_empty_if_match_add_no_check(): void
    {
        $this->putJson('/api/vc_docs/1', ['title' => 'a'], ['If-Match' => '*'])->assertOk();
        $this->putJson('/api/vc_docs/1', ['title' => 'b'])->assertOk();
        $this->putJson('/api/vc_docs/1', ['title' => 'c'], ['If-Match' => ''])->assertOk();
    }

    public function test_if_match_means_nothing_on_a_table_without_a_version_column(): void
    {
        $this->putJson('/api/vc_plain/1', ['title' => 'a'], ['If-Match' => 'W/"1"'])->assertOk();
    }

    public function test_a_matching_expected_version_updates_and_bumps(): void
    {
        $this->putJson('/api/vc_docs/1', ['title' => 'second', 'expected_version' => 1])
            ->assertOk()
            ->assertJsonPath('data.title', 'second')
            ->assertJsonPath('data.version', 2);
    }

    public function test_a_stale_expected_version_answers_409_with_the_stored_record(): void
    {
        $this->putJson('/api/vc_docs/1', ['title' => 'mine', 'expected_version' => 1])->assertOk();

        $stale = $this->putJson('/api/vc_docs/1', ['title' => 'theirs', 'expected_version' => 1]);

        $stale->assertStatus(409)
            ->assertJsonPath('success', false)
            ->assertJsonPath('error_code', HttpErrorCodeConstant::VERSION_CONFLICT)
            ->assertJsonPath('errors.current_record.title', 'mine')
            ->assertJsonPath('errors.current_record.version', 2);

        $this->assertSame('mine', DB::table('vc_docs')->value('title'), 'the stale write changed nothing');
        $this->assertSame(2, (int) DB::table('vc_docs')->value('version'));
    }

    public function test_the_stored_record_in_a_conflict_does_not_leak_hidden_columns(): void
    {
        config(['record.tables.vc_docs' => $this->table('vc_docs', versionColumn: 'version', hidden: ['secret'])]);
        SchemaRegistryUtils::refresh();
        $this->putJson('/api/vc_docs/1', ['title' => 'mine'])->assertOk();

        $stale = $this->putJson('/api/vc_docs/1', ['title' => 'theirs', 'expected_version' => 1]);

        $stale->assertStatus(409);
        $this->assertArrayNotHasKey('secret', $stale->json('errors.current_record'));
    }

    public function test_expected_version_alone_is_still_checked(): void
    {
        // Only updated_at changes, but it is still a write, so it still bumps.
        $this->putJson('/api/vc_docs/1', ['expected_version' => 1])->assertOk();
        $this->assertSame(2, (int) DB::table('vc_docs')->value('version'));

        DB::table('vc_docs')->update(['version' => 5]);
        $this->putJson('/api/vc_docs/1', ['expected_version' => 1])->assertStatus(409)->assertJsonPath('errors.current_record.version', 5);
    }

    public function test_a_client_cannot_set_the_version_column(): void
    {
        $this->putJson('/api/vc_docs/1', ['title' => 'x', 'version' => 99])->assertOk()->assertJsonPath('data.version', 2);
    }

    public function test_expected_version_must_be_a_whole_number(): void
    {
        $this->putJson('/api/vc_docs/1', ['title' => 'x', 'expected_version' => 'abc'])->assertStatus(422);
        $this->putJson('/api/vc_docs/1', ['title' => 'x', 'expected_version' => ['1']])->assertStatus(422);

        $this->assertSame('first', DB::table('vc_docs')->value('title'));
    }

    public function test_an_upsert_cannot_reset_the_version_column(): void
    {
        DB::table('vc_docs')->update(['version' => 5]);

        $this->postJson('/api/vc_docs/upsert?match_on=id', ['id' => 1, 'title' => 'again', 'version' => 1]);

        $this->assertSame(5, (int) DB::table('vc_docs')->value('version'), 'a client must not be able to wind the version back');
    }

    public function test_a_table_without_a_version_column_still_rejects_expected_version(): void
    {
        $this->putJson('/api/vc_plain/1', ['title' => 'x', 'expected_version' => 1])->assertStatus(422);
    }

    public function test_a_stale_item_in_a_bulk_update_answers_409_and_changes_nothing(): void
    {
        DB::table('vc_docs')->insert(['id' => 2, 'title' => 'other', 'version' => 1]);

        $response = $this->postJson('/api/vc_docs/bulk/update', ['items' => [
            ['id' => 2, 'title' => 'fresh', 'expected_version' => 1],
            ['id' => 1, 'title' => 'stale', 'expected_version' => 0],
        ]]);

        $response->assertStatus(409);
        $this->assertSame('other', DB::table('vc_docs')->where('id', 2)->value('title'), 'the whole bulk request is rolled back');
    }

    public function test_an_mcp_update_with_a_stale_version_is_a_tool_error_that_shows_the_stored_record(): void
    {
        DB::table('vc_docs')->update(['version' => 3, 'title' => 'newest']);

        $result = (new McpServerService())->handleRequest([
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
            'params' => ['name' => 'update_vc_docs', 'arguments' => ['id' => 1, 'payload' => ['title' => 'mine', 'expected_version' => 1]]],
        ])['result'];

        $this->assertTrue($result['isError']);
        $this->assertStringContainsString('409', $result['content'][0]['text']);
        $this->assertStringContainsString('newest', $result['content'][0]['text']);
    }

    /**
     * @param list<string> $hidden
     */
    public function test_the_current_record_of_a_conflict_has_the_same_shape_as_a_get(): void
    {
        Schema::create('vc_json', function (Blueprint $table): void {
            $table->id();
            $table->string('title')->nullable();
            $table->json('meta')->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();
        });
        DB::table('vc_json')->insert(['id' => 1, 'title' => 'first', 'meta' => '{"a":1,"tags":["x"]}', 'version' => 1]);

        config(['record.tables.vc_json' => new RecordTableType(
            table: 'vc_json',
            pmsName: 'vc_json',
            hasTenantId: false,
            public: new RecordTablePublic(read: true, write: true),
            columns: [
                'id' => ['type' => 'bigint', 'nullable' => false],
                'title' => ['type' => 'string', 'nullable' => true],
                'meta' => ['type' => 'json', 'nullable' => true],
                'version' => ['type' => 'integer', 'nullable' => false],
                'created_at' => ['type' => 'datetime', 'nullable' => true],
                'updated_at' => ['type' => 'datetime', 'nullable' => true],
            ],
            versionColumn: 'version',
        )]);
        SchemaRegistryUtils::refresh();

        $this->putJson('/api/vc_json/1', ['title' => 'mine'])->assertOk();

        $get = $this->getJson('/api/vc_json/1')->assertOk()->json('data');
        $conflict = $this->putJson('/api/vc_json/1', ['title' => 'theirs', 'expected_version' => 1])->assertStatus(409);

        $this->assertSame($get, $conflict->json('errors.current_record'), 'a conflict shows the record the way GET does');
    }

    /**
     * @param string[] $hidden
     */
    private function table(string $name, ?string $versionColumn = null, array $hidden = []): RecordTableType
    {
        return new RecordTableType(
            table: $name,
            pmsName: $name,
            hasTenantId: false,
            public: new RecordTablePublic(read: true, write: true),
            columns: [
                'id' => ['type' => 'bigint', 'nullable' => false],
                'title' => ['type' => 'string', 'nullable' => true],
                'secret' => ['type' => 'string', 'nullable' => true],
                'version' => ['type' => 'integer', 'nullable' => false],
                'created_at' => ['type' => 'datetime', 'nullable' => true],
                'updated_at' => ['type' => 'datetime', 'nullable' => true],
            ],
            columnHiddens: $hidden,
            versionColumn: $versionColumn,
        );
    }
}
