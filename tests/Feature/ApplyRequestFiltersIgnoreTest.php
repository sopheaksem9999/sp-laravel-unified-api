<?php

declare(strict_types=1);

namespace Sopheak\Core\Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Request as SymfonyRequest;
use Sopheak\Core\Tests\TestCase;
use Sopheak\Core\Types\RecordTablePublic;
use Sopheak\Core\Types\RecordTableType;
use Sopheak\Core\Utilities\QueryBuilderFiltersUtils;
use Sopheak\Core\Utilities\SchemaRegistryUtils;

class ApplyRequestFiltersIgnoreTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('ignore_items', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('category');
            $table->timestamps();
        });

        DB::table('ignore_items')->insert([
            ['name' => 'Item A', 'category' => 'cat1'],
            ['name' => 'Item B', 'category' => 'cat2'],
            ['name' => 'Item C', 'category' => 'cat1'],
        ]);

        // Filters only apply to columns the registry knows, so register the table.
        Config::set('record.tables', [
            'ignore_items' => new RecordTableType(
                table: 'ignore_items',
                pmsName: 'ignore_items',
                hasTenantId: false,
                softDeletes: false,
                public: new RecordTablePublic(read: true, write: true),
                columns: [
                    'id' => ['type' => 'integer', 'nullable' => false],
                    'name' => ['type' => 'string', 'nullable' => false],
                    'category' => ['type' => 'string', 'nullable' => false],
                    'created_at' => ['type' => 'datetime', 'nullable' => true],
                    'updated_at' => ['type' => 'datetime', 'nullable' => true],
                ],
                relationships: [],
            ),
        ]);

        SchemaRegistryUtils::refresh();
        QueryBuilderFiltersUtils::clearColumnCache();
    }

    public function test_ignored_key_is_not_applied_as_a_filter(): void
    {
        $request = Request::create('/api/ignore_items', 'GET', [
            'category' => 'eq.cat1',
            'workspace_code' => 'x',
        ]);

        $result = DB::table('ignore_items')->applyRequestFilters($request, ignore: ['workspace_code']);

        $this->assertCount(2, $result['data']);
    }

    public function test_empty_ignore_matches_default_behaviour(): void
    {
        $request = Request::create('/api/ignore_items', 'GET', ['category' => 'eq.cat1']);

        $withEmpty = DB::table('ignore_items')->applyRequestFilters($request, ignore: []);
        $withDefault = DB::table('ignore_items')->applyRequestFilters($request);

        $this->assertEquals($withDefault['data'], $withEmpty['data']);
    }

    public function test_ignoring_a_real_column_skips_that_filter(): void
    {
        $request = Request::create('/api/ignore_items', 'GET', ['category' => 'eq.cat1']);

        $result = DB::table('ignore_items')->applyRequestFilters($request, ignore: ['category']);

        $this->assertCount(3, $result['data']);
    }

    public function test_callers_json_request_keeps_the_ignored_key(): void
    {
        // A captured request shares one bag between `request` and its JSON body,
        // so removing a key from the copy's JSON body must not touch the original.
        $symfony = SymfonyRequest::create(
            '/api/ignore_items',
            'POST',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'application/json'],
            json_encode(['category' => 'eq.cat1', 'workspace_code' => 'x'], JSON_THROW_ON_ERROR),
        );
        $request = Request::createFromBase($symfony);

        DB::table('ignore_items')->applyRequestFilters($request, ignore: ['workspace_code']);

        $this->assertSame('x', $request->input('workspace_code'));
        $this->assertSame('eq.cat1', $request->input('category'));
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function awkwardIgnoredKeys(): array
    {
        return [
            'dotted' => ['linked.name=1', 'linked.name'],
            'bracketed' => ['filter%5Bx%5D=1', 'filter'],
            'url encoded space' => ['work%20space=1', 'work space'],
        ];
    }

    #[DataProvider('awkwardIgnoredKeys')]
    public function test_ignored_key_with_dots_brackets_or_spaces_never_reaches_the_filters(string $pair, string $key): void
    {
        $request = Request::create('/api/ignore_items?category=eq.cat1&' . $pair, 'GET');

        $result = DB::table('ignore_items')->applyRequestFilters($request, ignore: [$key]);

        $this->assertCount(2, $result['data']);
    }

    public function test_requests_differing_only_in_an_ignored_key_return_the_same_data(): void
    {
        $first = DB::table('ignore_items')->applyRequestFilters(
            Request::create('/api/ignore_items?category=eq.cat1&workspace_code=a', 'GET'),
            ignore: ['workspace_code'],
        );
        $second = DB::table('ignore_items')->applyRequestFilters(
            Request::create('/api/ignore_items?category=eq.cat1&workspace_code=b', 'GET'),
            ignore: ['workspace_code'],
        );

        $this->assertEquals($first['data'], $second['data']);
    }

    public function test_pagination_keys_still_work_with_ignore(): void
    {
        $request = Request::create('/api/ignore_items', 'GET', [
            'category' => 'eq.cat1',
            'workspace_code' => 'x',
            'limit' => 1,
        ]);

        $result = DB::table('ignore_items')->applyRequestFilters($request, ignore: ['workspace_code']);

        $this->assertCount(1, $result['data']);
    }
}
