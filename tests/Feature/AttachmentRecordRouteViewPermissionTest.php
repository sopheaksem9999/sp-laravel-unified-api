<?php

declare(strict_types=1);

namespace Sopheak\Core\Tests\Feature;

use Illuminate\Auth\GenericUser;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Sopheak\Core\Services\RecordConfigService;
use Sopheak\Core\Tests\TestCase;
use Sopheak\Core\Utilities\SchemaRegistryUtils;

/**
 * `GET sp_attachments/record/{table}/{id}` needs the same `view:attachment` decision as the generic
 * sp_attachments list/show (and the MCP attachment tools), before the record authorizer or any query.
 */
class AttachmentRecordRouteViewPermissionTest extends TestCase
{
    private const string TENANT_A = 'tenant-a';

    private const string TENANT_B = 'tenant-b';

    /** @var list<string> */
    private array $granted = ['view:attachment'];

    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);

        $app['config']->set('record.id_type', 'uuid');
        $attachments = require __DIR__ . '/../../config/sp-attachments.php';
        $app['config']->set('attachments.tables', $attachments['tables']);
        $app['config']->set('attachments.enabled', true);
        $app['config']->set('record.enable_tenant_id', true);
    }

    protected function setUp(): void
    {
        parent::setUp();

        Schema::dropIfExists('sp_attachments');
        Schema::dropIfExists('sp_attachment_links');
        Schema::create('sp_attachments', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('tenant_id')->nullable();
            $table->string('folder_id')->nullable();
            $table->string('title')->nullable();
            $table->text('caption')->nullable();
            $table->string('disk');
            $table->string('path');
            $table->string('filename');
            $table->string('mime_type');
            $table->unsignedBigInteger('size');
            $table->string('visibility')->default('private');
            $table->timestamp('temp_timeout')->nullable();
            $table->string('created_by')->nullable();
            $table->timestamps();
        });
        Schema::create('sp_attachment_links', function (Blueprint $table): void {
            $table->id();
            $table->string('tenant_id')->nullable();
            $table->string('attachment_id');
            $table->string('record_id');
            $table->string('record_type');
            $table->string('collection_name')->nullable();
            $table->timestamps();
        });
        SchemaRegistryUtils::refresh();

        $this->granted = ['view:attachment'];
        config(['record.authorization' => fn (mixed $user, string $permission): bool => in_array($permission, $this->granted, true)]);
        auth('api')->setUser(new GenericUser(['id' => 7]));
    }

    private function seedAttachment(string $tenant, string $filename): string
    {
        $id = (string) Str::uuid();
        DB::table('sp_attachments')->insert([
            'id' => $id, 'tenant_id' => $tenant, 'title' => $filename, 'disk' => 'local', 'path' => 'attachments/private/' . $id,
            'filename' => $filename, 'mime_type' => 'text/plain', 'size' => 5, 'visibility' => 'private',
            'created_at' => '2026-01-01 10:00:00', 'updated_at' => '2026-01-01 10:00:00',
        ]);
        DB::table('sp_attachment_links')->insert([
            'tenant_id' => $tenant, 'attachment_id' => $id, 'record_type' => 'users', 'record_id' => '1', 'collection_name' => 'docs',
        ]);

        return $id;
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    private function withoutRequestId(array $body): array
    {
        unset($body['meta']['request_id']);

        return $body;
    }

    private function recordUri(): string
    {
        $rpc = RecordConfigService::rpcPrefix();

        return '/' . RecordConfigService::apiPrefix() . '/sp_attachments/' . ('' !== $rpc ? $rpc . '/' : '') . 'record/users/1';
    }

    /**
     * @return array<string, string>
     */
    private function tenantHeader(string $tenant): array
    {
        return ['X-Tenant-ID' => $tenant];
    }

    public function test_record_route_refuses_user_without_view_attachment(): void
    {
        $this->seedAttachment(self::TENANT_A, 'secret.txt');
        $this->granted = [];

        $generic = $this->getJson('/api/sp_attachments', $this->tenantHeader(self::TENANT_A));
        $record = $this->getJson($this->recordUri(), $this->tenantHeader(self::TENANT_A));

        $this->assertSame($generic->getStatusCode(), $record->getStatusCode());
        $this->assertSame($this->withoutRequestId($generic->json()), $this->withoutRequestId($record->json()));
        $this->assertStringNotContainsString('secret.txt', (string) $record->getContent());
    }

    /** Pins the function dispatcher's own 401; it does not exercise the view:attachment guard (not a guard test). */
    public function test_dispatcher_answers_401_for_unauthenticated_record_route(): void
    {
        $this->seedAttachment(self::TENANT_A, 'secret.txt');
        auth('api')->forgetUser();

        $generic = $this->getJson('/api/sp_attachments', $this->tenantHeader(self::TENANT_A));
        $record = $this->getJson($this->recordUri(), $this->tenantHeader(self::TENANT_A));

        $this->assertSame(401, $generic->getStatusCode(), (string) $generic->getContent());
        $this->assertSame(401, $record->getStatusCode(), (string) $record->getContent());
        // The function dispatcher words its own 401 ("Authentication required"); status and error code match.
        $this->assertSame($generic->json('error_code'), $record->json('error_code'));
    }

    public function test_record_route_allows_user_with_view_attachment(): void
    {
        $this->seedAttachment(self::TENANT_A, 'visible.txt');

        $response = $this->getJson($this->recordUri(), $this->tenantHeader(self::TENANT_A));

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        $this->assertStringContainsString('visible.txt', (string) $response->getContent());
    }

    public function test_record_authorizer_denial_still_denies_a_viewer(): void
    {
        $this->seedAttachment(self::TENANT_A, 'visible.txt');
        config(['attachments.access.record_authorizer' => fn (): bool => false]);

        $response = $this->getJson($this->recordUri(), $this->tenantHeader(self::TENANT_A));

        $this->assertSame(403, $response->getStatusCode());
        $this->assertStringNotContainsString('visible.txt', (string) $response->getContent());
    }

    public function test_record_route_still_tenant_scoped(): void
    {
        $this->seedAttachment(self::TENANT_A, 'mine.txt');
        $this->seedAttachment(self::TENANT_B, 'theirs.txt');

        $response = $this->getJson($this->recordUri(), $this->tenantHeader(self::TENANT_A));

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        $this->assertStringContainsString('mine.txt', (string) $response->getContent());
        $this->assertStringNotContainsString('theirs.txt', (string) $response->getContent());
    }

    public function test_guard_runs_before_record_authorizer_and_any_query(): void
    {
        $this->seedAttachment(self::TENANT_A, 'visible.txt');
        $calls = 0;
        config(['attachments.access.record_authorizer' => function () use (&$calls): bool {
            ++$calls;

            return true;
        }]);
        $queries = [];
        DB::listen(function ($query) use (&$queries): void {
            $queries[] = $query->sql;
        });

        $this->granted = [];
        $this->getJson($this->recordUri(), $this->tenantHeader(self::TENANT_A))->assertStatus(403);
        $this->assertSame(0, $calls, 'record authorizer must not run for a user without view:attachment');
        $this->assertSame([], array_filter($queries, fn (string $sql): bool => str_contains($sql, 'sp_attachment') && !str_starts_with($sql, 'PRAGMA')), 'no attachment query before the guard');

        $this->granted = ['view:attachment'];
        $this->getJson($this->recordUri(), $this->tenantHeader(self::TENANT_A))->assertOk();
        $this->assertGreaterThan(0, $calls, 'record authorizer runs for an allowed user');
        $this->assertNotSame([], array_filter($queries, fn (string $sql): bool => str_contains($sql, 'sp_attachment')));
    }
}
