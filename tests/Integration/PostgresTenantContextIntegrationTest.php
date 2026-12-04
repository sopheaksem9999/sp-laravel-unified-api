<?php

declare(strict_types=1);

namespace Sopheak\Core\Tests\Integration;

use Illuminate\Contracts\Routing\ResponseFactory;
use Illuminate\Http\Response;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use Sopheak\Core\Console\EnablePgsqlRlsCommand;
use Sopheak\Core\Http\Middleware\SetPostgresTenantContext;
use Sopheak\Core\Tests\TestCase;
use Throwable;

/**
 * The `pgsql.tenant` middleware and the `tenant_isolation` policy against a real PostgreSQL.
 *
 * The SQLite suite cannot see these failures: the middleware does nothing on other drivers, and
 * mocked statements pass whatever PostgreSQL would say. The group is skipped unless a database is
 * configured; use a scratch cluster, never one with real data (the test creates and drops its own
 * tables and a role):
 *
 *   SP_TEST_PGSQL_HOST            host, or the directory of a unix socket (required)
 *   SP_TEST_PGSQL_PORT            default 5432
 *   SP_TEST_PGSQL_DATABASE        default postgres
 *   SP_TEST_PGSQL_ADMIN_USER      superuser that creates the tables and the role, default postgres
 *   SP_TEST_PGSQL_ADMIN_PASSWORD  default empty
 *
 * The queries run as a plain role that owns nothing: a superuser or a table owner bypasses row-level
 * security, which would make every test pass for the wrong reason.
 */
class PostgresTenantContextIntegrationTest extends TestCase
{
    private const ADMIN = 'sp_pg_admin';

    private const APP = 'sp_pg_app';

    private const ROLE = 'sp_rls_test_role';

    private const UUID_A = '11111111-1111-1111-1111-111111111111';

    private const UUID_B = '22222222-2222-2222-2222-222222222222';

    private string $previousDefault = 'sqlite';

    private bool $ready = false;

    protected function setUp(): void
    {
        parent::setUp();

        $host = (string) getenv('SP_TEST_PGSQL_HOST');
        if ('' === $host || !extension_loaded('pdo_pgsql')) {
            $this->markTestSkipped('Set SP_TEST_PGSQL_HOST (and have pdo_pgsql) to run the PostgreSQL tenant tests.');
        }

        $base = [
            'driver' => 'pgsql',
            'host' => $host,
            'port' => (string) (getenv('SP_TEST_PGSQL_PORT') ?: '5432'),
            'database' => (string) (getenv('SP_TEST_PGSQL_DATABASE') ?: 'postgres'),
            'charset' => 'utf8',
            'prefix' => '',
            'search_path' => 'public',
            'sslmode' => 'prefer',
        ];
        $rolePassword = bin2hex(random_bytes(8));

        Config::set('database.connections.' . self::ADMIN, $base + [
            'username' => (string) (getenv('SP_TEST_PGSQL_ADMIN_USER') ?: 'postgres'),
            'password' => (string) getenv('SP_TEST_PGSQL_ADMIN_PASSWORD'),
        ]);
        Config::set('database.connections.' . self::APP, $base + [
            'username' => self::ROLE,
            'password' => $rolePassword,
        ]);
        Config::set('record.tenant_header', 'X-Tenant-ID');

        $admin = DB::connection(self::ADMIN);
        $this->dropFixtures();
        $admin->statement(sprintf("CREATE ROLE %s LOGIN PASSWORD '%s'", self::ROLE, $rolePassword));
        $admin->statement('CREATE TABLE sp_rls_big (id serial PRIMARY KEY, company_id bigint, v text)');
        $admin->statement('CREATE TABLE sp_rls_uuid (id serial PRIMARY KEY, company_id uuid, v text)');
        $admin->statement('CREATE TABLE sp_rls_text (id serial PRIMARY KEY, company_id text, v text)');
        $admin->statement("INSERT INTO sp_rls_big (company_id, v) VALUES (1, 'a'), (2, 'b')");
        $admin->statement("INSERT INTO sp_rls_uuid (company_id, v) VALUES ('" . self::UUID_A . "', 'a'), ('" . self::UUID_B . "', 'b')");
        $admin->statement("INSERT INTO sp_rls_text (company_id, v) VALUES ('acme', 'a'), ('beta', 'b')");
        $admin->statement(sprintf('GRANT SELECT ON sp_rls_big, sp_rls_uuid, sp_rls_text TO %s', self::ROLE));

        // The statements the command generates, run by the owner, one cast per tenant column type.
        foreach (['sp_rls_big' => 'bigint', 'sp_rls_uuid' => 'uuid', 'sp_rls_text' => 'text'] as $table => $cast) {
            $method = new ReflectionMethod(EnablePgsqlRlsCommand::class, 'buildStatements');
            foreach ($method->invoke(new EnablePgsqlRlsCommand(), $table, 'company_id', $cast) as $sql) {
                $admin->statement($sql);
            }
        }

        // From here the app runs as the plain role, on one connection reused by every request.
        $this->previousDefault = (string) Config::get('database.default');
        Config::set('database.default', self::APP);
        $this->ready = true;
    }

    protected function tearDown(): void
    {
        if ($this->ready) {
            Config::set('database.default', $this->previousDefault);
            DB::purge(self::APP);
            $this->dropFixtures();
            DB::purge(self::ADMIN);
        }

        parent::tearDown();
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public static function tenantTables(): array
    {
        return [
            'bigint' => ['sp_rls_big', '1', '2'],
            'uuid' => ['sp_rls_uuid', self::UUID_A, self::UUID_B],
            'text' => ['sp_rls_text', 'acme', 'beta'],
        ];
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string, 3: string}>
     */
    public static function sessionModesAndTables(): array
    {
        $cases = [];
        foreach (['session', 'session_once'] as $mode) {
            foreach (self::tenantTables() as $type => [$table, $a, $b]) {
                $cases[$mode . ' / ' . $type] = [$mode, $table, $a, $b];
            }
        }

        return $cases;
    }

    public function test_the_queries_run_as_a_role_that_row_level_security_applies_to(): void
    {
        $role = DB::selectOne('select rolsuper, (select count(*) from pg_class where relowner = r.oid) as owned from pg_roles r where rolname = current_user');

        $this->assertFalse((bool) $role->rolsuper);
        $this->assertSame(0, (int) $role->owned);
    }

    #[DataProvider('sessionModesAndTables')]
    public function test_the_middleware_sets_the_tenant_and_the_policy_filters(string $mode, string $table, string $a, string $b): void
    {
        $this->useMode($mode);

        $this->handle($a);

        $this->assertSame(['a'], $this->rows($table));
    }

    #[DataProvider('sessionModesAndTables')]
    public function test_a_request_with_no_tenant_after_a_tenant_shows_every_row_without_an_error(string $mode, string $table, string $a, string $b): void
    {
        $this->useMode($mode);

        $this->handle($a);
        $this->handle(null);

        $this->assertSame(['a', 'b'], $this->rows($table));
    }

    #[DataProvider('sessionModesAndTables')]
    public function test_two_tenants_on_one_connection_each_see_only_their_rows(string $mode, string $table, string $a, string $b): void
    {
        $this->useMode($mode);

        $this->handle($a);
        $this->assertSame(['a'], $this->rows($table));

        $this->handle($b);
        $this->assertSame(['b'], $this->rows($table));

        $this->handle($a);
        $this->assertSame(['a'], $this->rows($table));
    }

    public function test_a_request_that_never_ran_the_middleware_on_a_fresh_connection_sees_every_row(): void
    {
        $this->assertSame(['a', 'b'], $this->rows('sp_rls_big'));
        $this->assertSame(['a', 'b'], $this->rows('sp_rls_text'));
    }

    #[DataProvider('tenantTables')]
    public function test_transaction_local_filters_inside_the_transaction_and_shows_every_row_after_it(string $table, string $a, string $b): void
    {
        $this->useMode('transaction_local');

        DB::transaction(function () use ($table, $a): void {
            $this->handle($a);
            $this->assertSame(['a'], $this->rows($table));
        });

        // The local setting is gone with the transaction; it reads back as '' on a reused connection.
        $this->assertSame(['a', 'b'], $this->rows($table));
    }

    #[DataProvider('tenantTables')]
    public function test_transaction_local_with_no_tenant_shows_every_row(string $table, string $a, string $b): void
    {
        $this->useMode('transaction_local');

        DB::transaction(function () use ($table, $a): void {
            $this->handle($a);
            $this->handle(null, 'second');
            $this->assertSame(['a', 'b'], $this->rows($table));
        });
    }

    private function useMode(string $mode): void
    {
        Config::set('record.pgsql_tenant_context.mode', $mode);
    }

    private function handle(?string $tenant, string $uri = 'first'): void
    {
        $server = null === $tenant ? [] : ['HTTP_X_TENANT_ID' => $tenant];
        $request = Request::create('/api/' . $uri, 'GET', [], [], [], $server);

        app(SetPostgresTenantContext::class)->handle($request, fn (): ResponseFactory|Response => response('ok'));
    }

    /**
     * @return array<int, string>
     */
    private function rows(string $table): array
    {
        return DB::table($table)->orderBy('id')->pluck('v')->map(fn ($v): string => (string) $v)->all();
    }

    private function dropFixtures(): void
    {
        $admin = DB::connection(self::ADMIN);
        try {
            $admin->statement('DROP TABLE IF EXISTS sp_rls_big, sp_rls_uuid, sp_rls_text');
            $admin->statement(sprintf('DROP ROLE IF EXISTS %s', self::ROLE));
        } catch (Throwable) {
            // Best effort: a failed cleanup must not hide the test result.
        }
    }
}
