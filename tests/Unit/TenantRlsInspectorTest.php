<?php

declare(strict_types=1);

namespace Sopheak\Core\Tests\Unit;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Schema;
use Sopheak\Core\Tests\TestCase;
use Sopheak\Core\Types\RecordTablePublic;
use Sopheak\Core\Types\RecordTableType;
use Sopheak\Core\Utilities\TenantRlsInspector;

class TenantRlsInspectorTest extends TestCase
{
    public function test_uncovered_returns_tables_missing_from_covered(): void
    {
        $this->assertSame(['c'], TenantRlsInspector::uncovered(['a', 'b', 'c'], ['a', 'b']));
    }

    public function test_uncovered_is_empty_when_all_covered(): void
    {
        $this->assertSame([], TenantRlsInspector::uncovered(['a', 'b'], ['b', 'a']));
    }

    public function test_uncovered_is_sorted(): void
    {
        $this->assertSame(['a', 'z'], TenantRlsInspector::uncovered(['z', 'b', 'a'], ['b']));
    }

    public function test_resolve_skips_a_table_without_the_tenant_column(): void
    {
        Schema::create('rls_with_column', function (Blueprint $table): void {
            $table->id();
            $table->string('tenant_id');
        });
        Schema::create('rls_without_column', function (Blueprint $table): void {
            $table->id();
        });

        Config::set('record.tables', [
            'rls_with_column' => $this->tenantTable('rls_with_column'),
            'rls_without_column' => $this->tenantTable('rls_without_column'),
        ]);

        $resolved = (new TenantRlsInspector())->resolve();

        $this->assertContains('rls_with_column', $resolved['tables']);
        $this->assertNotContains('rls_without_column', $resolved['tables']);
        $this->assertContains('rls_without_column', $resolved['skipped']);
    }

    public function test_resolve_can_be_limited_to_named_tables(): void
    {
        Schema::create('rls_one', function (Blueprint $table): void {
            $table->id();
            $table->string('tenant_id');
        });
        Schema::create('rls_two', function (Blueprint $table): void {
            $table->id();
            $table->string('tenant_id');
        });

        Config::set('record.tables', [
            'rls_one' => $this->tenantTable('rls_one'),
            'rls_two' => $this->tenantTable('rls_two'),
        ]);

        $resolved = (new TenantRlsInspector())->resolve(['rls_two']);

        $this->assertSame(['rls_two'], $resolved['tables']);
    }

    private function tenantTable(string $name): RecordTableType
    {
        return new RecordTableType(
            table: $name,
            pmsName: $name,
            hasTenantId: true,
            softDeletes: false,
            public: new RecordTablePublic(read: true, write: true),
            relationships: [],
        );
    }
}
