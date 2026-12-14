<?php

declare(strict_types=1);

namespace Sopheak\Core\Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Schema;
use Sopheak\Core\Services\RecordConfigService;
use Sopheak\Core\Tests\TestCase;
use Sopheak\Core\Types\RecordTableType;
use Sopheak\Core\Utilities\SchemaRegistryUtils;

/**
 * SPAPI-149: `--force` decides whether sync-record-columns may touch a config that already has columns,
 * and generate-all-configs only syncs the files it just created.
 */
class SyncRecordColumnsForceTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        Config::set('record.table_config_path', 'records/tables-force-test');
        $this->dir = config_path(RecordConfigService::tableConfigPath());
        $this->cleanDir();
        @mkdir($this->dir, 0o755, true);

        Schema::create('widgets', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('status')->default('new');
        });
        SchemaRegistryUtils::refresh();
    }

    protected function tearDown(): void
    {
        $this->cleanDir();
        @rmdir($this->dir);
        parent::tearDown();
    }

    private function cleanDir(): void
    {
        foreach (glob($this->dir . DIRECTORY_SEPARATOR . '*.php') ?: [] as $file) {
            unlink($file);
        }
    }

    private function customisedConfig(string $table = 'widgets'): string
    {
        $path = $this->dir . DIRECTORY_SEPARATOR . $table . '.php';
        file_put_contents($path, <<<PHP
<?php

use Sopheak\\Core\\Enums\\RecordColumnTypeEnum;
use Sopheak\\Core\\Types\\RecordColumnType;
use Sopheak\\Core\\Types\\RecordTableType;

return new RecordTableType(
    table: '{$table}',
    pmsName: 'widget',
    columns: [
        'id' => new RecordColumnType(type: RecordColumnTypeEnum::BIGINT, nullable: false, primary: true),
        'name' => new RecordColumnType(type: RecordColumnTypeEnum::STRING, nullable: false, description: 'Hand written', meta: ['hidden' => true, 'readOnly' => true]),
    ],
);
PHP);

        return $path;
    }

    public function test_without_force_a_config_that_already_has_columns_is_left_alone(): void
    {
        $path = $this->customisedConfig();
        $before = (string) file_get_contents($path);

        $this->artisan('sp-api:sync-record-columns')->assertExitCode(0);

        $this->assertSame($before, (string) file_get_contents($path));
    }

    public function test_without_force_a_config_with_empty_columns_is_filled(): void
    {
        file_put_contents($this->dir . '/widgets.php', "<?php\n\nuse Sopheak\\Core\\Types\\RecordTableType;\n\nreturn new RecordTableType(\n    table: 'widgets',\n    pmsName: 'widget',\n);\n");

        $this->artisan('sp-api:sync-record-columns')->assertExitCode(0);

        $config = require $this->dir . '/widgets.php';
        $this->assertInstanceOf(RecordTableType::class, $config);
        $this->assertSame(['id', 'name', 'status'], array_keys($config->columns));
    }

    public function test_force_regenerates_but_keeps_hand_set_keys(): void
    {
        $path = $this->customisedConfig();

        $this->artisan('sp-api:sync-record-columns', ['--force' => true, '--no-enums' => true])->assertExitCode(0);

        $config = require $path;
        $this->assertSame(['id', 'name', 'status'], array_keys($config->columns));
        $this->assertSame('Hand written', $config->columns['name']['description']);
        $this->assertTrue($config->columns['name']['hidden']);
        $this->assertTrue($config->columns['name']['readOnly']);
    }

    public function test_generate_all_configs_never_rewrites_an_existing_customised_config(): void
    {
        Schema::create('gadgets', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
        });
        Schema::create('doodads', function (Blueprint $table): void {
            $table->id();
            $table->string('label');
        });
        SchemaRegistryUtils::refresh();

        $widgets = $this->customisedConfig();
        $before = (string) file_get_contents($widgets);

        $this->artisan('sp-api:generate-all-configs')->assertExitCode(0);

        $this->assertSame($before, (string) file_get_contents($widgets), 'existing customised config must not be rewritten');

        foreach (['gadgets' => ['id', 'name'], 'doodads' => ['id', 'label']] as $table => $columns) {
            $config = require $this->dir . '/' . $table . '.php';
            $this->assertSame($columns, array_keys($config->columns), $table . ' should have synced columns');
        }
    }
}
