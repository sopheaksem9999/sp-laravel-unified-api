<?php

declare(strict_types=1);

namespace Sopheak\Core\Tests\Feature;

use Illuminate\Support\Facades\File;
use Sopheak\Core\Tests\TestCase;

/**
 * SPAPI-147: agent/Boost assets and the .mcp.json key use the sp-api name; an
 * install made under the old sp-laravel-api name is migrated, never duplicated.
 */
class AgentAssetsLegacyMigrationTest extends TestCase
{
    private string $oldSkillDir;

    private string $newSkillDir;

    private string $oldRules;

    private string $newRules;

    private string $mcp;

    protected function setUp(): void
    {
        parent::setUp();

        $this->oldSkillDir = base_path('.agents/skills/sp-laravel-api-development');
        $this->newSkillDir = base_path('.agents/skills/sp-api-development');
        $this->oldRules = base_path('.agents/rules/sp-laravel-api.md');
        $this->newRules = base_path('.agents/rules/sp-api.md');
        $this->mcp = base_path('.mcp.json');
        $this->cleanUp();
    }

    protected function tearDown(): void
    {
        $this->cleanUp();
        parent::tearDown();
    }

    private function cleanUp(): void
    {
        File::deleteDirectory($this->oldSkillDir);
        File::deleteDirectory($this->newSkillDir);
        File::delete([$this->oldRules, $this->newRules, $this->mcp]);
    }

    /** @return array<string, mixed> */
    private function mcp(): array
    {
        return json_decode((string) File::get($this->mcp), true);
    }

    private function seedOld(string $path, string $contents): void
    {
        File::ensureDirectoryExists(dirname($path));
        File::put($path, $contents);
    }

    public function test_the_skill_installs_under_the_sp_api_name(): void
    {
        $this->artisan('sp-api:agent --skill')->assertSuccessful();

        $this->assertFileExists($this->newSkillDir . '/SKILL.md');
        $this->assertDirectoryDoesNotExist($this->oldSkillDir);
        $this->assertStringContainsString('name: sp-api-development', (string) File::get($this->newSkillDir . '/SKILL.md'));
    }

    public function test_the_rules_install_as_sp_api_md(): void
    {
        $this->artisan('sp-api:agent --rules')->assertSuccessful();

        $this->assertFileExists($this->newRules);
        $this->assertFileDoesNotExist($this->oldRules);
    }

    public function test_an_old_skill_is_moved_to_the_new_name_keeping_local_edits(): void
    {
        $this->seedOld($this->oldSkillDir . '/SKILL.md', 'LOCALLY EDITED');

        $this->artisan('sp-api:agent --skill')->assertSuccessful();

        $this->assertSame('LOCALLY EDITED', File::get($this->newSkillDir . '/SKILL.md'));
        $this->assertDirectoryDoesNotExist($this->oldSkillDir);
    }

    public function test_an_old_skill_is_replaced_with_the_packaged_one_under_force(): void
    {
        $this->seedOld($this->oldSkillDir . '/SKILL.md', 'LOCALLY EDITED');

        $this->artisan('sp-api:agent --skill --force')->assertSuccessful();

        $this->assertNotSame('LOCALLY EDITED', File::get($this->newSkillDir . '/SKILL.md'));
        $this->assertStringContainsString('name: sp-api-development', (string) File::get($this->newSkillDir . '/SKILL.md'));
        $this->assertDirectoryDoesNotExist($this->oldSkillDir);
    }

    public function test_with_both_skills_present_the_new_one_wins_and_the_old_is_removed_only_under_force(): void
    {
        $this->seedOld($this->oldSkillDir . '/SKILL.md', 'OLD');
        $this->seedOld($this->newSkillDir . '/SKILL.md', 'NEW');

        $this->artisan('sp-api:agent --skill')->assertSuccessful();
        $this->assertSame('NEW', File::get($this->newSkillDir . '/SKILL.md'));
        $this->assertFileExists($this->oldSkillDir . '/SKILL.md');

        $this->artisan('sp-api:agent --skill --force')->assertSuccessful();
        $this->assertDirectoryDoesNotExist($this->oldSkillDir);
    }

    public function test_old_rules_are_moved_to_the_new_name_keeping_local_edits(): void
    {
        $this->seedOld($this->oldRules, 'LOCAL RULES');

        $this->artisan('sp-api:agent --rules')->assertSuccessful();

        $this->assertSame('LOCAL RULES', File::get($this->newRules));
        $this->assertFileDoesNotExist($this->oldRules);
    }

    public function test_old_rules_are_replaced_under_force(): void
    {
        $this->seedOld($this->oldRules, 'LOCAL RULES');

        $this->artisan('sp-api:agent --rules --force')->assertSuccessful();

        $this->assertNotSame('LOCAL RULES', File::get($this->newRules));
        $this->assertFileDoesNotExist($this->oldRules);
    }

    public function test_the_mcp_entry_is_written_under_sp_api(): void
    {
        $this->artisan('sp-api:agent --mcp')->assertSuccessful();

        $servers = $this->mcp()['mcpServers'];
        $this->assertArrayHasKey('sp-api', $servers);
        $this->assertArrayNotHasKey('sp-laravel-api', $servers);
    }

    public function test_an_old_mcp_entry_is_migrated_in_place_and_other_servers_are_kept(): void
    {
        File::put($this->mcp, json_encode(['mcpServers' => [
            'a' => ['command' => 'x'],
            'sp-laravel-api' => ['command' => 'php', 'args' => ['artisan', 'sp-laravel-api:mcp']],
            'z' => ['command' => 'y'],
        ]]));

        $this->artisan('sp-api:agent --mcp')->assertSuccessful();

        $servers = $this->mcp()['mcpServers'];
        $this->assertSame(['a', 'sp-api', 'z'], array_keys($servers));
        $this->assertSame(['command' => 'php', 'args' => ['artisan', 'sp-api:mcp']], $servers['sp-api']);
    }

    public function test_never_both_mcp_entries_when_both_exist(): void
    {
        File::put($this->mcp, json_encode(['mcpServers' => [
            'sp-laravel-api' => ['command' => 'old'],
            'sp-api' => ['command' => 'php', 'args' => ['artisan', 'sp-api:mcp']],
        ]]));

        $this->artisan('sp-api:agent --mcp')->assertSuccessful();

        $servers = $this->mcp()['mcpServers'];
        $this->assertSame(['sp-api'], array_keys($servers));
    }

    public function test_boost_migrates_an_old_mcp_entry_too(): void
    {
        File::put($this->mcp, json_encode(['mcpServers' => [
            'sp-laravel-api' => ['command' => 'php', 'args' => ['artisan', 'sp-laravel-api:mcp']],
        ]]));

        $this->artisan('sp-api:boost')->assertSuccessful();

        $servers = $this->mcp()['mcpServers'];
        $this->assertSame(['sp-api'], array_keys($servers));
        $this->assertSame(['artisan', 'sp-api:mcp'], $servers['sp-api']['args']);
    }

    public function test_the_boost_and_agent_resource_directories_use_the_new_names(): void
    {
        foreach (['agent', 'boost'] as $dir) {
            $this->assertFileExists(__DIR__ . sprintf('/../../resources/%s/skills/sp-api-development/SKILL.md', $dir));
            $this->assertDirectoryDoesNotExist(__DIR__ . sprintf('/../../resources/%s/skills/sp-laravel-api-development', $dir));
        }
    }
}
