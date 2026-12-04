<?php

declare(strict_types=1);

namespace Sopheak\Core\Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use Sopheak\Core\Events\RecordMutated;
use Sopheak\Core\Services\RecordService;
use Sopheak\Core\Tests\TestCase;
use Sopheak\Core\Types\RecordTablePublic;
use Sopheak\Core\Types\RecordTableTriggerType;
use Sopheak\Core\Types\RecordTableType;
use Sopheak\Core\Utilities\SchemaRegistryUtils;

class AnnounceSpy
{
    /** @var list<array{table: string, context: array<string, mixed>}> */
    public static array $afterUpdate = [];

    /**
     * @param array<string, mixed> $context
     */
    public static function afterUpdate(Request $request, string $table, array $context): void
    {
        self::$afterUpdate[] = ['table' => $table, 'context' => $context];
    }
}

/**
 * A table RPC function that writes through DB::table() announces its change
 * with RecordService::announce(): the same after-write hooks and RecordMutated
 * broadcast a gateway write produces.
 */
class RecordAnnounceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        AnnounceSpy::$afterUpdate = [];

        Schema::create('ann_sprints', function (Blueprint $table): void {
            $table->id();
            $table->string('status')->nullable();
            $table->string('secret')->nullable();
            $table->timestamps();
        });

        Config::set('record.broadcast_events', true);
        Config::set('record.tables', [
            'ann_sprints' => new RecordTableType(
                table: 'ann_sprints',
                pmsName: 'ann_sprints',
                hasTenantId: false,
                public: new RecordTablePublic(read: true, write: true),
                columns: ['id' => ['type' => 'bigint', 'nullable' => false], 'status' => ['type' => 'string', 'nullable' => true], 'secret' => ['type' => 'string', 'nullable' => true]],
                columnHiddens: ['secret'],
                afterUpdate: new RecordTableTriggerType(AnnounceSpy::class, 'afterUpdate'),
            ),
        ]);
        SchemaRegistryUtils::refresh();
    }

    public function test_an_announced_write_broadcasts_and_runs_the_after_hooks(): void
    {
        Event::fake([RecordMutated::class]);

        app(RecordService::class)->announce(Request::create('/', 'POST'), 'ann_sprints', 'update', ['id' => 7, 'status' => 'active'], tenantId: 'acme');

        Event::assertDispatched(RecordMutated::class, static fn (RecordMutated $event): bool => 'ann_sprints' === $event->table
            && 'updated' === $event->action
            && 7 === $event->record['id']
            && 'active' === $event->record['status']
            && 'acme' === $event->tenantId);

        $this->assertCount(1, AnnounceSpy::$afterUpdate);
        $this->assertSame('ann_sprints', AnnounceSpy::$afterUpdate[0]['table']);
        $this->assertSame(7, AnnounceSpy::$afterUpdate[0]['context']['id']);
    }

    public function test_hidden_columns_never_reach_the_broadcast(): void
    {
        Event::fake([RecordMutated::class]);

        app(RecordService::class)->announce(Request::create('/', 'POST'), 'ann_sprints', 'update', ['id' => 1, 'status' => 'x', 'secret' => 'hunter2']);

        Event::assertDispatched(RecordMutated::class, static fn (RecordMutated $event): bool => !array_key_exists('secret', $event->record));
    }

    public function test_a_table_with_broadcast_disabled_is_not_broadcast_but_hooks_still_run(): void
    {
        Event::fake([RecordMutated::class]);
        $tables = Config::get('record.tables');
        $tables['ann_sprints']->disableBroadcast = true;
        Config::set('record.tables', $tables);
        SchemaRegistryUtils::refresh();

        app(RecordService::class)->announce(Request::create('/', 'POST'), 'ann_sprints', 'update', ['id' => 1]);

        Event::assertNotDispatched(RecordMutated::class);
        $this->assertCount(1, AnnounceSpy::$afterUpdate);
    }

    public function test_the_tenant_defaults_to_the_requests(): void
    {
        Event::fake([RecordMutated::class]);
        $request = Request::create('/', 'POST');
        $request->attributes->set('resolved_tenant_id', 'from-request');

        app(RecordService::class)->announce($request, 'ann_sprints', 'update', ['id' => 1]);

        Event::assertDispatched(RecordMutated::class, static fn (RecordMutated $event): bool => 'from-request' === $event->tenantId);
    }

    public function test_an_unknown_table_or_operation_is_refused(): void
    {
        $service = app(RecordService::class);

        try {
            $service->announce(Request::create('/', 'POST'), 'nope', 'update', ['id' => 1]);
            $this->fail('An unknown table was announced.');
        } catch (InvalidArgumentException $invalidArgumentException) {
            $this->assertStringContainsString('nope', $invalidArgumentException->getMessage());
        }

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('explode');
        $service->announce(Request::create('/', 'POST'), 'ann_sprints', 'explode', ['id' => 1]);
    }
}
