<?php

declare(strict_types=1);

namespace Sopheak\Core\Mcp;

use Sopheak\Core\Mcp\Contracts\DestructiveMcpTool;
use stdClass;
use Illuminate\Support\Str;
use Sopheak\Core\Types\RecordTableType;
use Sopheak\Core\Utilities\SchemaRegistryUtils;

/**
 * Which MCP tools exist, independent of any transport. The `legacy` JSON-RPC
 * server and the `laravel` driver publish the same definitions. Descriptions
 * and schemas are moved verbatim from McpServerService::handleToolsList();
 * titles and annotations are the additive part (spec §6.1).
 */
final class ToolCatalog
{
    /**
     * @return array<int, ToolDefinition>
     */
    public function tools(bool $schemaOnly): array
    {
        $tools = $schemaOnly ? $this->schema() : [...$this->schema(), ...$this->data(), ...$this->custom(), ...$this->functions()];

        if (!$schemaOnly && ($settings = ReadPlanSettings::load()) instanceof ReadPlanSettings
            && [] !== $this->planTools($settings)) {
            $tools[] = new ToolDefinition(
                name: ReadPlan::TOOL,
                description: 'Run a bounded read-only plan. Use existing generated list/read tools for individual operations.',
                inputSchema: [
                    'type' => 'object',
                    'properties' => [
                        'version' => ['const' => 1, 'type' => 'integer'],
                        'steps' => [
                            'type' => 'array',
                            'minItems' => 1,
                            'maxItems' => min($settings->maxSteps, $settings->maxCalls),
                            'items' => [
                                'type' => 'object',
                                'properties' => [
                                    'id' => ['type' => 'string'],
                                    'tool' => ['type' => 'string'],
                                    'arguments' => ['type' => 'object'],
                                    'bindings' => ['type' => 'array', 'description' => 'Each binding has target, step, and path. The source step must precede this one.'],
                                ],
                                'required' => ['id', 'tool'],
                                'additionalProperties' => false,
                            ],
                        ],
                        'output' => [
                            'type' => 'object',
                            'properties' => [
                                'step' => ['type' => 'string'],
                                'op' => ['enum' => ['value', 'project', 'count', 'group_count']],
                                'path' => ['type' => 'array'],
                                'fields' => ['type' => 'array', 'items' => ['type' => 'string']],
                                'field' => ['type' => 'string'],
                            ],
                            'required' => ['step', 'op'],
                            'additionalProperties' => false,
                        ],
                    ],
                    'required' => ['version', 'steps', 'output'],
                    'additionalProperties' => false,
                ],
                outputSchema: [
                    'type' => 'object',
                    'properties' => [
                        'version' => ['type' => 'integer', 'const' => 1],
                        'value' => new stdClass(),
                        'complete' => ['type' => 'boolean'],
                        'incompleteSteps' => ['type' => 'array', 'items' => ['type' => 'string']],
                    ],
                    'required' => ['version', 'value', 'complete', 'incompleteSteps'],
                    'additionalProperties' => false,
                ],
                action: 'plan',
                title: 'Run a read plan',
                annotations: ['readOnlyHint' => true, 'destructiveHint' => false, 'openWorldHint' => false],
            );
        }

        $principal = McpPrincipal::current();
        if ($schemaOnly || !$principal instanceof McpPrincipal || null === $principal->tenants) {
            return $this->forPrincipal($tools, $principal);
        }

        $tools[] = new ToolDefinition(
            name: GrantedTenants::TOOL,
            description: 'List the tenants this access is granted. Pass one as tenantId to the other tools.',
            inputSchema: ['type' => 'object', 'properties' => new stdClass(), 'additionalProperties' => false],
            outputSchema: ['type' => 'object', 'properties' => ['tenants' => ['type' => 'array', 'items' => ['type' => 'object']]], 'required' => ['tenants']],
            action: 'schema',
            title: 'List granted tenants',
            annotations: ['readOnlyHint' => true, 'openWorldHint' => false],
        );

        $need = 1 < count($principal->tenants) ? 'Required: several tenants are granted.' : 'Optional: one tenant is granted.';

        return array_map(
            fn (ToolDefinition $tool): ToolDefinition => $this->selectingTenant($tool, $need),
            $this->forPrincipal($tools, $principal),
        );
    }

    /** With a granted set, `tenantId` selects a tenant on every tool that touches data. */
    private function selectingTenant(ToolDefinition $tool, string $need): ToolDefinition
    {
        if (str_starts_with($tool->name, 'sp_api_') && ReadPlan::TOOL !== $tool->name) {
            return $tool;
        }

        $schema = $tool->inputSchema;
        $schema['properties'] = (array) ($schema['properties'] ?? []);
        $schema['properties']['tenantId'] = [
            'type' => 'string',
            'description' => 'The granted tenant this call runs in, by id, name or alias (see ' . GrantedTenants::TOOL . '). ' . $need,
        ];

        return new ToolDefinition($tool->name, $tool->description, $schema, $tool->outputSchema, $tool->action, $tool->table, $tool->title, $tool->annotations, $tool->function);
    }

    /** @return list<string> */
    public function planTools(ReadPlanSettings $settings): array
    {
        $principal = McpPrincipal::current();
        $names = [];
        foreach ($this->data(readOnly: true) as $tool) {
            if (in_array($tool->name, $settings->tools, true) && (!$principal instanceof McpPrincipal || $principal->allowsTool($tool->name))) {
                $names[] = $tool->name;
            }
        }

        return $names;
    }

    /**
     * The tools the app registered in `record.mcp.tools`. A tool that changes
     * data is left out in read-only mode, like the generated write tools.
     *
     * @return array<int, ToolDefinition>
     */
    private function custom(): array
    {
        $definitions = [];

        foreach (McpExtensions::tools() as $tool) {
            if ($tool->changesData() && $this->isReadOnly()) {
                continue;
            }

            $definitions[] = new ToolDefinition(
                name: $tool->name(),
                description: $tool->description(),
                inputSchema: $tool->inputSchema(),
                outputSchema: $tool->outputSchema() ?? ['type' => 'object', 'additionalProperties' => true],
                action: 'custom',
                table: null,
                title: Str::headline($tool->name()),
                annotations: $tool->changesData()
                    ? ['readOnlyHint' => false, 'destructiveHint' => $tool instanceof DestructiveMcpTool, 'idempotentHint' => false, 'openWorldHint' => false]
                    : ['readOnlyHint' => true, 'openWorldHint' => false],
            );
        }

        return $definitions;
    }

    /**
     * RPC functions that opted in with `mcp: true`. One that changes data is
     * left out in read-only mode, like the generated write tools.
     *
     * @return array<int, ToolDefinition>
     */
    private function functions(): array
    {
        $definitions = [];

        foreach (FunctionTools::entries() as $entry) {
            $definition = FunctionTools::definition($entry);

            if (ToolDefinition::changesData($definition) && $this->isReadOnly()) {
                continue;
            }

            $definitions[] = $definition;
        }

        return $definitions;
    }

    /**
     * What the caller's key may see: nothing without the read (or write) scope,
     * and no tool that changes data without the write scope. No principal, no
     * restriction. A courtesy only: ToolExecutor refuses the call itself.
     *
     * @param array<int, ToolDefinition> $tools
     * @return array<int, ToolDefinition>
     */
    private function forPrincipal(array $tools, ?McpPrincipal $principal): array
    {
        if (!$principal instanceof McpPrincipal) {
            return $tools;
        }

        return array_values(array_filter(
            $tools,
            static fn (ToolDefinition $tool): bool => $principal->allowsTool($tool->name)
                && (ToolDefinition::changesData($tool) ? $principal->canWrite() : $principal->canRead())
        ));
    }

    public function isReadOnly(): bool
    {
        return (bool) config('record.mcp.read_only', true);
    }

    /**
     * The four schema discovery tools — always available.
     *
     * @return array<int, ToolDefinition>
     */
    public function schema(): array
    {
        return [$this->define([
            'name' => 'sp_api_list_endpoints',
            'description' => 'List all API endpoints (tables + custom RPCs). Returns endpoint name, HTTP method, URI, table, and supported actions. Supports substring search.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'search' => [
                        'type' => 'string',
                        'description' => 'Filter endpoints by name, table, or URI (case-insensitive substring match)',
                    ],
                ],
                'additionalProperties' => false,
            ],
            'outputSchema' => $this->endpointsOutputSchema(),
        ], 'schema'), $this->define([
            'name' => 'sp_api_get_endpoint',
            'description' => 'Get full schema for a single endpoint: fields, filters, sorts, includes, relationships, validation rules, and auth requirements. '
                . 'Check includes[].writable/payloadHint before writing related data — relationships marked writable:true can be nested in the SAME create/update payload (one request) instead of a separate request per child table.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'endpoint' => [
                        'type' => 'string',
                        'description' => "Endpoint name from sp_api_list_endpoints, e.g. 'invoices'",
                    ],
                    'actions' => [
                        'type' => 'array',
                        'items' => ['type' => 'string'],
                        'description' => 'Return only these actions (for example ["list", "create"]); omit to get every action. Fields, filters and includes are always returned.',
                    ],
                ],
                'required' => ['endpoint'],
                'additionalProperties' => false,
            ],
            'outputSchema' => $this->endpointOutputSchema(),
        ], 'schema'), $this->define([
            'name' => 'sp_api_list_permissions',
            'description' => 'List all available permissions grouped by resource.',
            'inputSchema' => [
                'type' => 'object',
                'additionalProperties' => false,
            ],
            'outputSchema' => $this->permissionsOutputSchema(),
        ], 'schema'), $this->define([
            'name' => 'sp_api_get_api_guidance',
            'description' => 'Explain the Data MCP and Schema MCP roles, then guide an agent through discovering and safely calling a documented API endpoint.',
            'inputSchema' => [
                'type' => 'object',
                'additionalProperties' => false,
            ],
            'outputSchema' => $this->guidanceOutputSchema(),
        ], 'schema')];
    }

    /**
     * CRUD data-access tools; the write tools only when read-only mode is off.
     *
     * @return array<int, ToolDefinition>
     */
    public function data(?bool $readOnly = null, bool $honourMcpExposure = true): array
    {
        $tools = [];

        SchemaRegistryUtils::refresh();
        // null follows `record.mcp.read_only`; an in-process caller (the AI SDK
        // tools) passes false to list the write tools regardless of that MCP setting.
        $readOnly ??= (bool) config('record.mcp.read_only', true);

        foreach (SchemaRegistryUtils::get() as $table => $config) {
            if (!($config instanceof RecordTableType)) {
                continue;
            }

            // `mcp` / `mcpActions` hide a table, or some of its actions, from agents only.
            $expose = static fn (string $action): bool => !$honourMcpExposure || McpExposure::allows($config, $action);

            // A table's can* flags switch its HTTP routes off; a tool for an action the
            // table does not allow would bypass that, so it is neither offered nor run.
            if ($config->canRead && $expose('list')) {
                $tools[] = $this->define([
                    'name' => 'list_' . $table,
                    'description' => 'List records from ' . $table,
                    'inputSchema' => [
                        'type' => 'object',
                        'properties' => [
                            'queryParams' => [
                                'type' => 'object',
                                'description' => "Filters are {column: 'operator.value'} pairs, e.g. {\"status\": \"eq.open\", \"total_amount\": \"gte.100\"} "
                                    . '(see filters[] on sp_api_get_endpoint for the operators each field supports). '
                                    . "Supports 'limit' (RECOMMENDED for AI queries: fast top/recent record retrieval without COUNT overhead), 'select', 'sortby', 'order'. "
                                    . "Use 'per_page' and 'page' only when actively paginating across multiple pages. "
                                    . "To read many rows in order, page with 'cursor' (send '' for the first page, then the previous answer's meta.next_cursor) and 'per_page'; "
                                    . 'rows that share a sort value are each returned exactly once. '
                                    . "Do not nest a filter under a 'filter' key or use bracket syntax like column[operator]=value — pass the column name directly as the queryParams key.",
                                'additionalProperties' => true,
                            ],
                        ],
                    ],
                    'outputSchema' => $this->dataToolOutputSchema(),
                ], 'list', $table);
            }

            if ($config->canRead && $expose('read')) {
                $tools[] = $this->define([
                    'name' => 'read_' . $table,
                    'description' => 'Read a single record from ' . $table,
                    'inputSchema' => [
                        'type' => 'object',
                        'properties' => [
                            'id' => ['type' => ['string', 'integer']],
                            'queryParams' => [
                                'type' => 'object',
                                'description' => 'Query parameters (e.g., select)',
                                'additionalProperties' => true,
                            ],
                        ],
                        'required' => ['id'],
                    ],
                    'outputSchema' => $this->dataToolOutputSchema(),
                ], 'read', $table);
            }

            if (!$readOnly) {
                $relationshipHint = empty($config->relationships)
                    ? ''
                    : ' This table has relationships — call sp_api_get_endpoint first and check includes[].writable/payloadHint: '
                        . 'writable relations can be nested directly in payload to write parent + related rows in a single call, '
                        . 'instead of one request per table.';
                $unknownFieldHint = ' Every payload key must be a real column or relationship alias from sp_api_get_endpoint '
                    . '(fields[]/includes[]) — an invented or misspelled key is rejected with an error naming it, not silently dropped.';

                if ($config->canCreate && $expose('create')) {
                    $tools[] = $this->define([
                        'name' => 'create_' . $table,
                        'description' => 'Create a new record in ' . $table . '.' . $relationshipHint . $unknownFieldHint,
                        'inputSchema' => [
                            'type' => 'object',
                            'properties' => [
                                'payload' => ['type' => 'object', 'additionalProperties' => true],
                                'queryParams' => ['type' => 'object', 'additionalProperties' => true],
                            ],
                            'required' => ['payload'],
                        ],
                        'outputSchema' => $this->dataToolOutputSchema(),
                    ], 'create', $table);
                }

                if ($config->canUpdate && $expose('update')) {
                    $tools[] = $this->define([
                        'name' => 'update_' . $table,
                        'description' => 'Update an existing record in ' . $table . '.' . $relationshipHint . $unknownFieldHint,
                        'inputSchema' => [
                            'type' => 'object',
                            'properties' => [
                                'id' => ['type' => ['string', 'integer']],
                                'payload' => ['type' => 'object', 'additionalProperties' => true],
                                'queryParams' => ['type' => 'object', 'additionalProperties' => true],
                            ],
                            'required' => ['id', 'payload'],
                        ],
                        'outputSchema' => $this->dataToolOutputSchema(),
                    ], 'update', $table);
                }

                if ($config->canDelete && $expose('delete')) {
                    $tools[] = $this->define([
                        'name' => 'delete_' . $table,
                        'description' => 'Delete a record from ' . $table,
                        'inputSchema' => [
                            'type' => 'object',
                            'properties' => [
                                'id' => ['type' => ['string', 'integer']],
                                'queryParams' => ['type' => 'object', 'additionalProperties' => true],
                            ],
                            'required' => ['id'],
                        ],
                        'outputSchema' => $this->dataToolOutputSchema(),
                    ], 'delete', $table);
                }
            }
        }

        return $tools;
    }

    /**
     * @return array<int, array<string, string>>
     */
    public function resources(bool $honourMcpExposure = true, bool $schemaOnly = false): array
    {
        SchemaRegistryUtils::refresh();
        $resources = [];

        // A key without the read (or write) scope sees no resource at all.
        $principal = McpPrincipal::current();
        if ($principal instanceof McpPrincipal && !$principal->canRead()) {
            return [];
        }

        $allowedTables = $principal?->allowedTables();

        foreach (SchemaRegistryUtils::get() as $table => $config) {
            if (!($config instanceof RecordTableType)) {
                continue;
            }

            if (null !== $allowedTables && !in_array($table, $allowedTables, true)) {
                continue;
            }

            if ($honourMcpExposure && !McpExposure::visible($config)) {
                continue;
            }

            $resources[] = [
                'uri' => 'schema://' . $table,
                'name' => $table . ' Schema',
                'description' => 'Database schema and configuration for ' . $table,
                'mimeType' => 'application/json',
            ];
        }

        // The app's own resources are written for the authenticated data MCP, not the schema-only
        // endpoint (which is guarded by a shared token and has no user).
        if ($schemaOnly) {
            return $resources;
        }

        foreach (McpExtensions::resources() as $resource) {
            $resources[] = [
                'uri' => $resource->uri(),
                'name' => $resource->name(),
                'description' => $resource->description(),
                'mimeType' => $resource->mimeType(),
            ];
        }

        return $resources;
    }

    /**
     * @param array{name: string, description: string, inputSchema: array<string, mixed>, outputSchema: array<string, mixed>} $legacy
     */
    private function define(array $legacy, string $action, ?string $table = null): ToolDefinition
    {
        $readOnly = ['readOnlyHint' => true, 'openWorldHint' => false];

        return new ToolDefinition(
            name: $legacy['name'],
            description: $legacy['description'],
            inputSchema: $legacy['inputSchema'],
            outputSchema: $legacy['outputSchema'],
            action: $action,
            table: $table,
            title: match ($action) {
                'list' => 'List ' . $table,
                'read' => 'Read ' . $table,
                'create' => 'Create ' . $table,
                'update' => 'Update ' . $table,
                'delete' => 'Delete ' . $table,
                default => $this->schemaTitle($legacy['name']),
            },
            annotations: match ($action) {
                'create' => ['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => false, 'openWorldHint' => false],
                'update', 'delete' => ['readOnlyHint' => false, 'destructiveHint' => true, 'idempotentHint' => true, 'openWorldHint' => false],
                default => $readOnly,
            },
        );
    }

    private function schemaTitle(string $name): string
    {
        return match ($name) {
            'sp_api_list_endpoints' => 'List API endpoints',
            'sp_api_get_endpoint' => 'Get API endpoint',
            'sp_api_list_permissions' => 'List API permissions',
            'sp_api_get_api_guidance' => 'Get API guidance',
        };
    }

    /** @return array<string, mixed> */
    private function endpointsOutputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'endpoints' => ['type' => 'array', 'items' => ['type' => 'object']],
            ],
            'required' => ['endpoints'],
            'additionalProperties' => false,
        ];
    }

    /** @return array<string, mixed> */
    private function endpointOutputSchema(): array
    {
        return [
            'type' => 'object',
            'additionalProperties' => true,
        ];
    }

    /** @return array<string, mixed> */
    private function permissionsOutputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'permissions' => ['type' => 'array', 'items' => ['type' => 'object']],
            ],
            'required' => ['permissions'],
            'additionalProperties' => false,
        ];
    }

    /** @return array<string, mixed> */
    private function guidanceOutputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'dataMcp' => ['type' => 'object'],
                'schemaMcp' => ['type' => 'object'],
                'workflow' => ['type' => 'array', 'items' => ['type' => 'string']],
                'httpRules' => ['type' => 'object'],
                'querySyntaxExamples' => ['type' => 'object'],
                'nestedWriteExamples' => ['type' => 'object'],
                'references' => ['type' => 'string'],
                'headers' => ['type' => 'object'],
                'querySyntax' => ['type' => 'object'],
                'operators' => ['type' => 'object'],
                'pagination' => ['type' => 'object'],
                'errors' => ['type' => 'object'],
                'rateLimits' => ['type' => 'object'],
                'nestedWrites' => ['type' => 'object'],
                'validation' => ['type' => 'object'],
                'docs' => ['type' => 'object'],
                'realtime' => ['type' => 'object'],
                'modules' => ['type' => 'object'],
                'recommendations' => ['type' => 'array', 'items' => ['type' => 'object']],
            ],
            'required' => ['dataMcp', 'schemaMcp', 'workflow', 'httpRules', 'querySyntaxExamples', 'nestedWriteExamples'],
            'additionalProperties' => false,
        ];
    }

    /** @return array<string, mixed> */
    private function dataToolOutputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'response' => ['type' => 'object'],
            ],
            'required' => ['response'],
            'additionalProperties' => false,
        ];
    }
}
