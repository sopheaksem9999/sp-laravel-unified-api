<?php

declare(strict_types=1);

namespace Sopheak\Core\Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\AssertionFailedError;
use Sopheak\Core\Services\RecordApiResponseService;
use Sopheak\Core\Testing\AssertsTenantScopedFunctions;
use Sopheak\Core\Tests\TestCase;
use Sopheak\Core\Types\RecordFunctionType;
use Sopheak\Core\Types\RecordTablePublic;
use Sopheak\Core\Types\RecordTableType;
use Sopheak\Core\Utilities\SchemaRegistryUtils;

class ScopeNotesFunctions
{
    /** @var list<array{id: int, tenant: string}> */
    public const NOTES = [['id' => 1, 'tenant' => 'a'], ['id' => 2, 'tenant' => 'b']];

    /** Returns only rows of the caller's tenant. */
    public function scoped(Request $request): JsonResponse
    {
        return RecordApiResponseService::success($this->rows($request, true));
    }

    /** Forgets the tenant filter, so another tenant's id is answered. */
    public function leaky(Request $request): JsonResponse
    {
        return RecordApiResponseService::success($this->rows($request, false));
    }

    /**
     * @return list<array{id: int, tenant: string}>
     */
    private function rows(Request $request, bool $byTenant): array
    {
        $tenant = (string) $request->header('X-Tenant-ID');

        return array_values(array_filter(
            self::NOTES,
            fn (array $note): bool => $note['id'] === (int) $request->input('id') && (!$byTenant || $note['tenant'] === $tenant),
        ));
    }
}

class TenantScopedFunctionsTraitTest extends TestCase
{
    use AssertsTenantScopedFunctions;

    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);

        // Routes are built from the config at boot, so the functions go in here.
        $app['config']->set('record.tables', [
            'scope_notes' => new RecordTableType(
                table: 'scope_notes',
                pmsName: 'scope_notes',
                hasTenantId: false,
                public: new RecordTablePublic(read: true, write: true),
                columns: ['id' => ['type' => 'bigint', 'nullable' => false]],
                functions: [
                    'scoped' => new RecordFunctionType(httpMethod: 'POST', class: ScopeNotesFunctions::class, functionName: 'scoped', isPublic: true),
                    'leaky' => new RecordFunctionType(httpMethod: 'POST', class: ScopeNotesFunctions::class, functionName: 'leaky', isPublic: true),
                ],
            ),
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('scope_notes', function (Blueprint $table): void {
            $table->id();
        });
        SchemaRegistryUtils::refresh();
    }

    public function test_the_registered_functions_are_listed(): void
    {
        $names = array_column($this->registeredFunctionEndpoints(), 'name');

        $this->assertContains('scope_notes.scoped', $names);
        $this->assertContains('scope_notes.leaky', $names);
    }

    public function test_a_function_that_answers_only_its_own_tenant_passes(): void
    {
        $this->assertFunctionsAreTenantScoped(
            fn (array $endpoint): ?array => 'scope_notes.scoped' === $endpoint['name'] ? ['id' => 2] : null,
            ['X-Tenant-ID' => 'a'],
        );
    }

    public function test_a_function_that_answers_another_tenants_row_fails_and_is_named(): void
    {
        try {
            $this->assertFunctionsAreTenantScoped(
                fn (array $endpoint): ?array => 'scope_notes.leaky' === $endpoint['name'] ? ['id' => 2] : null,
                ['X-Tenant-ID' => 'a'],
            );
        } catch (AssertionFailedError $assertionFailedError) {
            $this->assertStringContainsString('scope_notes.leaky', $assertionFailedError->getMessage());

            return;
        }

        $this->fail('The leaking function was not caught.');
    }

    public function test_a_path_parameter_is_filled_from_the_payload_and_a_missing_one_is_a_failure(): void
    {
        $endpoint = ['name' => 'scope_notes.details', 'method' => 'GET', 'uri' => '/api/scope_notes/rpc/details/{id}', 'table' => 'scope_notes'];

        $this->assertSame('/api/scope_notes/rpc/details/2', $this->resolveFunctionUri($endpoint, ['id' => 2]));
        $this->assertSame('/api/scope_notes/rpc/details/a%2Fb', $this->resolveFunctionUri($endpoint, ['id' => 'a/b']), 'the value is encoded');
        $this->assertNull($this->resolveFunctionUri($endpoint, ['other' => 2]), 'no value for {id}');
    }

    public function test_skipping_every_function_is_a_failure_not_a_pass(): void
    {
        try {
            $this->assertFunctionsAreTenantScoped(fn (array $endpoint): ?array => null);
        } catch (AssertionFailedError $assertionFailedError) {
            $this->assertStringContainsString('no function was exercised', $assertionFailedError->getMessage());

            return;
        }

        $this->fail('A run that checked nothing passed.');
    }
}
