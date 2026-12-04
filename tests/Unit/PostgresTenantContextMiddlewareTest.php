<?php

declare(strict_types=1);

namespace Sopheak\Core\Tests\Unit;

use Illuminate\Contracts\Routing\ResponseFactory;
use Illuminate\Http\Response;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Sopheak\Core\Http\Middleware\SetPostgresTenantContext;
use Sopheak\Core\Tests\TestCase;

class PostgresTenantContextMiddlewareTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Config::set('record.tenant_header', 'X-Tenant-ID');
        Config::set('record.pgsql_tenant_context.mode', 'session');
    }

    public function test_session_mode_sets_the_tenant_with_a_bound_set_config(): void
    {
        // `SET ... = ?` is a syntax error under real prepared statements, so the value goes through set_config.
        DB::shouldReceive('getDriverName')->once()->andReturn('pgsql');
        DB::shouldReceive('select')
            ->once()
            ->with('SELECT set_config(?, ?, false)', ['app.tenant_id', 'acme']);
        DB::shouldReceive('statement')->never();

        $request = Request::create('/api/users', 'GET', [], [], [], ['HTTP_X_TENANT_ID' => 'acme']);

        $response = app(SetPostgresTenantContext::class)->handle($request, fn (): ResponseFactory|Response => response('ok'));

        $this->assertSame('ok', $response->getContent());
    }

    public function test_session_once_mode_skips_duplicate_context_for_same_request(): void
    {
        Config::set('record.pgsql_tenant_context.mode', 'session_once');

        DB::shouldReceive('getDriverName')->twice()->andReturn('pgsql');
        DB::shouldReceive('select')
            ->once()
            ->with('SELECT set_config(?, ?, false)', ['app.tenant_id', 'acme']);
        DB::shouldReceive('statement')->never();

        $middleware = app(SetPostgresTenantContext::class);
        $request = Request::create('/api/users', 'GET', [], [], [], ['HTTP_X_TENANT_ID' => 'acme']);

        $middleware->handle($request, fn (): ResponseFactory|Response => response('first'));
        $middleware->handle($request, fn (): ResponseFactory|Response => response('second'));

        $stats = $request->attributes->get('record_pgsql_tenant_context_stats');

        $this->assertIsArray($stats);
        $this->assertSame(1, $stats['set']);
        $this->assertSame(1, $stats['skipped_duplicate']);
    }

    public function test_off_mode_skips_tenant_context_sql(): void
    {
        Config::set('record.pgsql_tenant_context.mode', 'off');

        DB::shouldReceive('getDriverName')->never();
        DB::shouldReceive('select')->never();
        DB::shouldReceive('statement')->never();

        $request = Request::create('/api/users', 'GET', [], [], [], ['HTTP_X_TENANT_ID' => 'acme']);

        $response = app(SetPostgresTenantContext::class)->handle($request, fn (): ResponseFactory|Response => response('ok'));

        $this->assertSame('ok', $response->getContent());
    }

    public function test_transaction_local_mode_uses_request_scoped_set_config(): void
    {
        Config::set('record.pgsql_tenant_context.mode', 'transaction_local');

        DB::shouldReceive('getDriverName')->once()->andReturn('pgsql');
        DB::shouldReceive('select')
            ->once()
            ->with('SELECT set_config(?, ?, true)', ['app.tenant_id', 'acme']);

        $request = Request::create('/api/users', 'GET', [], [], [], ['HTTP_X_TENANT_ID' => 'acme']);

        $response = app(SetPostgresTenantContext::class)->handle($request, fn (): ResponseFactory|Response => response('ok'));

        $this->assertSame('ok', $response->getContent());
    }

    public function test_session_mode_without_a_tenant_clears_the_setting_with_an_empty_string(): void
    {
        // `SET ... = NULL` is a syntax error in every PDO mode; an empty string is "no tenant".
        DB::shouldReceive('getDriverName')->once()->andReturn('pgsql');
        DB::shouldReceive('select')
            ->once()
            ->with('SELECT set_config(?, ?, false)', ['app.tenant_id', '']);
        DB::shouldReceive('statement')->never();

        $request = Request::create('/api/users', 'GET');

        $response = app(SetPostgresTenantContext::class)->handle($request, fn (): ResponseFactory|Response => response('ok'));

        $this->assertSame('ok', $response->getContent());
    }

    public function test_transaction_local_mode_without_a_tenant_uses_an_empty_string_not_null(): void
    {
        Config::set('record.pgsql_tenant_context.mode', 'transaction_local');

        DB::shouldReceive('getDriverName')->once()->andReturn('pgsql');
        DB::shouldReceive('select')
            ->once()
            ->with('SELECT set_config(?, ?, true)', ['app.tenant_id', '']);

        $request = Request::create('/api/users', 'GET');

        $response = app(SetPostgresTenantContext::class)->handle($request, fn (): ResponseFactory|Response => response('ok'));

        $this->assertSame('ok', $response->getContent());
    }

    public function test_other_drivers_run_no_sql(): void
    {
        DB::shouldReceive('getDriverName')->once()->andReturn('sqlite');
        DB::shouldReceive('select')->never();
        DB::shouldReceive('statement')->never();

        $request = Request::create('/api/users', 'GET', [], [], [], ['HTTP_X_TENANT_ID' => 'acme']);

        $response = app(SetPostgresTenantContext::class)->handle($request, fn (): ResponseFactory|Response => response('ok'));

        $this->assertSame('ok', $response->getContent());
    }
}
