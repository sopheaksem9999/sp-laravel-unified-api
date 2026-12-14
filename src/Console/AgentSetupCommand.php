<?php

declare(strict_types=1);

namespace Sopheak\Core\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\File;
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

        $this->info('Configuring sp-laravel-api agent assets...');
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
        $this->line('  • Skill: `.agents/skills/sp-laravel-api-development/SKILL.md`');
        $this->line('  • Rules: `.agents/rules/sp-laravel-api.md`');
        $this->line('  • MCP server: `sp-laravel-api` in `.mcp.json`');

        return $success ? Command::SUCCESS : Command::FAILURE;
    }

    /**
     * Install the sp-laravel-api development skill into .agents/skills/.
     */
    private function installSkill(bool $force): void
    {
        $source = __DIR__ . '/../../resources/agent/skills/sp-laravel-api-development/SKILL.md';
        $destinationDir = base_path('.agents/skills/sp-laravel-api-development');
        $destination = $destinationDir . '/SKILL.md';

        if (! File::exists($source)) {
            $this->warn(sprintf('  ⚠ Agent skill template not found at [%s].', $source));

            return;
        }

        if (! File::isDirectory($destinationDir)) {
            File::makeDirectory($destinationDir, 0o755, true);
        }

        if (File::exists($destination) && ! $force) {
            $this->line('  → Agent skill already exists at [.agents/skills/sp-laravel-api-development/SKILL.md] (use --force to overwrite).');

            return;
        }

        File::copy($source, $destination);
        $this->info('  ✓ Installed agent skill to [.agents/skills/sp-laravel-api-development/SKILL.md].');
    }

    /**
     * Install sp-laravel-api guidelines/rules into .agents/rules/.
     */
    private function installRules(bool $force): void
    {
        $source = __DIR__ . '/../../resources/agent/guidelines/core.blade.php';
        $destinationDir = base_path('.agents/rules');
        $destination = $destinationDir . '/sp-laravel-api.md';

        if (! File::exists($source)) {
            $this->warn(sprintf('  ⚠ Agent guidelines template not found at [%s].', $source));

            return;
        }

        if (! File::isDirectory($destinationDir)) {
            File::makeDirectory($destinationDir, 0o755, true);
        }

        if (File::exists($destination) && ! $force) {
            $this->line('  → Agent rules already exist at [.agents/rules/sp-laravel-api.md] (use --force to overwrite).');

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
        $this->info('  ✓ Installed agent rules to [.agents/rules/sp-laravel-api.md].');
    }

    /**
     * Read-modify-write merge of the sp-laravel-api entry into .mcp.json.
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

        $existing = $config['mcpServers']['sp-laravel-api'] ?? null;

        if ($existing === self::MCP_SERVER_ENTRY) {
            $this->line('  → [sp-laravel-api] entry in .mcp.json already up to date.');

            return true;
        }

        $config['mcpServers']['sp-laravel-api'] = self::MCP_SERVER_ENTRY;

        try {
            $encoded = json_encode($config, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return false;
        }

        if (File::put($path, $encoded . PHP_EOL) === false) {
            return false;
        }

        $this->info('  ✓ Added [sp-laravel-api] MCP server entry to .mcp.json.');

        return true;
    }
}
