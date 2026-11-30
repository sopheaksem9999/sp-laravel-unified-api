<?php

declare(strict_types=1);

namespace Sopheak\Core\Tests\Feature;

use Illuminate\Support\Facades\Config;
use PHPUnit\Framework\Attributes\Test;
use Sopheak\Core\Constants\HttpErrorCodeConstant;
use Sopheak\Core\Services\OpenApiService;
use Sopheak\Core\Tests\TestCase;
use Sopheak\Core\Types\RecordTablePublic;
use Sopheak\Core\Types\RecordTableType;
use Sopheak\Core\Utilities\SchemaRegistryUtils;

/**
 * A table with `versionColumn` can answer 409 on update, so the spec has to say so.
 *
 * @internal
 */
class OpenApiVersionConflictTest extends TestCase
{
    private function spec(?string $versionColumn): array
    {
        Config::set('record.tables', ['tasks' => new RecordTableType(
            table: 'tasks',
            pmsName: 'task',
            hasTenantId: false,
            public: new RecordTablePublic(read: true, write: true),
            columns: [
                'id' => ['type' => 'integer', 'nullable' => false],
                'title' => ['type' => 'string', 'nullable' => false],
                'version' => ['type' => 'integer', 'nullable' => false],
            ],
            versionColumn: $versionColumn,
        )]);
        SchemaRegistryUtils::refresh();

        return OpenApiService::generateInternal();
    }

    #[Test]
    public function a_versioned_table_documents_the_409_on_put_and_patch(): void
    {
        $paths = $this->spec('version')['paths'];

        foreach (['put', 'patch'] as $verb) {
            $conflict = $paths['/api/tasks/{id}'][$verb]['responses']['409'] ?? null;

            $this->assertNotNull($conflict, sprintf('%s must document 409', $verb));
            $this->assertSame(
                HttpErrorCodeConstant::VERSION_CONFLICT,
                $conflict['content']['application/json']['schema']['properties']['error_code']['example'],
            );
            $this->assertArrayHasKey('current_record', $conflict['content']['application/json']['schema']['properties']['errors']['properties']);
            $this->assertArrayHasKey('412', $paths['/api/tasks/{id}'][$verb]['responses'], sprintf('%s must document 412', $verb));
        }
    }

    #[Test]
    public function a_table_without_versioning_does_not_document_a_409(): void
    {
        $paths = $this->spec(null)['paths'];

        $this->assertArrayNotHasKey('409', $paths['/api/tasks/{id}']['put']['responses']);
        $this->assertArrayNotHasKey('412', $paths['/api/tasks/{id}']['put']['responses']);
    }
}
