<?php

declare(strict_types=1);

namespace Sopheak\Core\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\File;
use Sopheak\Core\Support\LegacyNames;
use Sopheak\Core\Support\McpJsonMigrator;
use JsonException;
use Throwable;

class AgentSetupCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'sp-api:agent
                            {--force : Overwrite existing agent files}
                            {--skill : Install agent skill only}
                            {--rules : Install agent rules/guidelines only}
                            {--mcp : Configure MCP entry only}
                            {--all : Install skill, rules, and MCP entry (default)}';

    /**
     * The deprecated old-prefix names stay registered as aliases (SPAPI-145). Declared here, not as
     * `name|alias` in the signature: Laravel up to at least 12.74 (Symfony Console 7.2) would register the whole
     * string as one unusable command name.
     *
     * @var list<string>
     */
    protected $aliases = ['sp-laravel-api:agent', 'sp-laravel-api:agent-init', 'sp-api:agent-init'];

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Set up AI agent skills, rules, and MCP configuration on demand';


    /**
     * The MCP server entry written into .mcp.json.
     *
     * @var array<string, mixed>
     */
    private const MCP_SERVER_ENTRY = [
        'command' => 'php',
        'args' => ['artisan', 'sp-api:mcp'],
    ];

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $force = (bool) $this->option('force');
        $onlySkill = (bool) $this->option('skill');
        $onlyRules = (bool) $this->option('rules');
        $onlyMcp = (bool) $this->option('mcp');

        // If no specific flag is given, run all actions
        $runAll = (bool) $this->option('all') || (! $onlySkill && ! $onlyRules && ! $onlyMcp);

        $this->info('Configuring sp-api agent assets...');
        $this->newLine();

        $success = true;

        if ($runAll || $onlySkill) {
            $this->installSkill($force);
        }

        if ($runAll || $onlyRules) {
            $this->installRules($force);
        }

        if ($runAll || $onlyMcp) {
            $mcpResult = $this->mergeMcpConfig();
            if (! $mcpResult) {
                $this->error('Could not update .mcp.json (unparseable JSON or write failure).');
                $success = false;
            }
        }

        $this->newLine();
        $this->info('Running setup validation...');
        $this->call('sp-api:validate');
        $this->newLine();

        $this->line('Agent setup complete.');
        $this->line('  • Skill: `.agents/skills/sp-api-development/SKILL.md`');
        $this->line('  • Rules: `.agents/rules/sp-api.md`');
        $this->line('  • MCP server: `sp-api` in `.mcp.json`');

        return $success ? Command::SUCCESS : Command::FAILURE;
    }

    /**
     * Install the sp-api development skill into .agents/skills/.
     */
    private function installSkill(bool $force): void
    {
        $source = __DIR__ . '/../../resources/agent/skills/sp-api-development/SKILL.md';
        $destinationDir = base_path('.agents/skills/sp-api-development');
        $destination = $destinationDir . '/SKILL.md';

        if (! File::exists($source)) {
            $this->warn(sprintf('  ⚠ Agent skill template not found at [%s].', $source));

            return;
        }

        if (! File::isDirectory($destinationDir)) {
            File::makeDirectory($destinationDir, 0o755, true);
        }

        $legacyDir = base_path('.agents/skills/' . LegacyNames::SKILL_DIR);
        $legacy = $legacyDir . '/SKILL.md';

        if (File::exists($legacy) && ! File::exists($destination)) {
            // Installed by an earlier version under the old name: move it (local edits kept, no duplicate).
            File::move($legacy, $destination);
            $this->removeDirectoryIfEmpty($legacyDir);
            $this->info('  ✓ Migrated agent skill from [.agents/skills/' . LegacyNames::SKILL_DIR . '] to [.agents/skills/sp-api-development].');

            if (! $force) {
                return;
            }
        }

        if (File::exists($destination) && ! $force) {
            $this->line('  → Agent skill already exists at [.agents/skills/sp-api-development/SKILL.md] (use --force to overwrite).');

            if (File::exists($legacy)) {
                $this->warn('  ⚠ Old skill [.agents/skills/' . LegacyNames::SKILL_DIR . '] is still present; remove it or re-run with --force.');
            }

            return;
        }

        File::copy($source, $destination);
        File::delete($legacy);
        $this->removeDirectoryIfEmpty($legacyDir);
        $this->info('  ✓ Installed agent skill to [.agents/skills/sp-api-development/SKILL.md].');
    }

    /**
     * Install sp-api guidelines/rules into .agents/rules/.
     */
    private function installRules(bool $force): void
    {
        $source = __DIR__ . '/../../resources/agent/guidelines/core.blade.php';
        $destinationDir = base_path('.agents/rules');
        $destination = $destinationDir . '/sp-api.md';

        if (! File::exists($source)) {
            $this->warn(sprintf('  ⚠ Agent guidelines template not found at [%s].', $source));

            return;
        }

        if (! File::isDirectory($destinationDir)) {
            File::makeDirectory($destinationDir, 0o755, true);
        }

        $legacy = $destinationDir . '/' . LegacyNames::RULES_FILE;

        if (File::exists($legacy) && ! File::exists($destination)) {
            File::move($legacy, $destination);
            $this->info('  ✓ Migrated agent rules from [.agents/rules/' . LegacyNames::RULES_FILE . '] to [.agents/rules/sp-api.md].');

            if (! $force) {
                return;
            }
        }

        if (File::exists($destination) && ! $force) {
            $this->line('  → Agent rules already exist at [.agents/rules/sp-api.md] (use --force to overwrite).');

            if (File::exists($legacy)) {
                $this->warn('  ⚠ Old rules [.agents/rules/' . LegacyNames::RULES_FILE . '] are still present; remove them or re-run with --force.');
            }

            return;
        }

        // The guidelines ship as a Blade template. Copying it verbatim leaves
        // directives such as @verbatim in the installed .md, where an agent reads
        // them as content, so it is compiled the same way Laravel Boost compiled it.
        $contents = (string) File::get($source);

        try {
            $contents = Blade::render($contents);
        } catch (Throwable $throwable) {
            $this->warn('  ⚠ Could not render the guidelines template (' . $throwable->getMessage() . ').');
            $this->warn('    Installing it unrendered — Blade directives may appear in the output.');
        }

        File::put($destination, rtrim($contents) . PHP_EOL);
        File::delete($legacy);
        $this->info('  ✓ Installed agent rules to [.agents/rules/sp-api.md].');
    }

    /**
     * Read-modify-write merge of the sp-api entry into .mcp.json.
     */
    private function mergeMcpConfig(): bool
    {
        $path = base_path('.mcp.json');
        $config = ['mcpServers' => []];

        if (File::exists($path)) {
            try {
                $decoded = json_decode((string) File::get($path), true, 512, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                return false;
            }

            if (! is_array($decoded)) {
                return false;
            }

            $config = $decoded;

            if (! isset($config['mcpServers']) || ! is_array($config['mcpServers'])) {
                $config['mcpServers'] = [];
            }
        }

        $hadLegacy = array_key_exists(LegacyNames::MCP_SERVER_KEY, $config['mcpServers']);
        $existing = $config['mcpServers']['sp-api'] ?? null;

        if ($existing === self::MCP_SERVER_ENTRY && ! $hadLegacy) {
            $this->line('  → [sp-api] entry in .mcp.json already up to date.');

            return true;
        }

        $config['mcpServers'] = McpJsonMigrator::upsert($config['mcpServers'], self::MCP_SERVER_ENTRY);

        try {
            $encoded = json_encode($config, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return false;
        }

        if (File::put($path, $encoded . PHP_EOL) === false) {
            return false;
        }

        $this->info($hadLegacy
            ? '  ✓ Migrated the [' . LegacyNames::MCP_SERVER_KEY . '] MCP server entry in .mcp.json to [sp-api].'
            : '  ✓ Added [sp-api] MCP server entry to .mcp.json.');

        return true;
    }

    private function removeDirectoryIfEmpty(string $directory): void
    {
        if (File::isDirectory($directory) && count(File::allFiles($directory, true)) === 0 && count(File::directories($directory)) === 0) {
            File::deleteDirectory($directory);
        }
    }
}
