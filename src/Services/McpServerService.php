<?php

declare(strict_types=1);

namespace Sopheak\Core\Services;

use Exception;
use Sopheak\Core\Mcp\Contracts\McpPrompt;
use Sopheak\Core\Mcp\McpExtensions;
use Sopheak\Core\Mcp\ReadPlan;
use Sopheak\Core\Support\LegacyNames;
use Sopheak\Core\Mcp\McpPrincipal;
use Sopheak\Core\Mcp\ToolCatalog;
use Sopheak\Core\Mcp\ToolError;
use Sopheak\Core\Mcp\ToolExecutor;
use Sopheak\Core\Mcp\ToolDefinition;

class McpServerService
{
    /** MCP protocol versions this server speaks, newest last. */
    private const array PROTOCOL_VERSIONS = ['2024-11-05', '2025-03-26', '2025-06-18', '2025-11-25'];

    public function __construct(protected bool $schemaOnly = false)
    {
    }

    /**
     * Handle an incoming JSON-RPC request payload.
     *
     * @return array|null The JSON-RPC response payload, or null if it's a notification
     * @param array<string, mixed> $payload
     */
    public function handleRequest(array $payload, ?string $rawMessage = null): ?array
    {
        if (!isset($payload['jsonrpc']) || $payload['jsonrpc'] !== '2.0') {
            return $this->errorResponse(null, -32600, 'Invalid Request');
        }

        $method = $payload['method'] ?? null;
        $id = $payload['id'] ?? null;
        $params = $payload['params'] ?? [];

        if (!$method) {
            return $this->errorResponse($id, -32600, 'Invalid Request');
        }

        try {
            if ('tools/call' === $method && ReadPlan::TOOL === ($params['name'] ?? null)) {
                if (null === $id) {
                    return null;
                }

                $arguments = null !== $rawMessage
                    ? ReadPlan::argumentsFromMessage($rawMessage)
                    : ($params['arguments'] ?? null);
                $result = (new ToolExecutor($this->schemaOnly))->callReadPlan($arguments)->toWireArray();
            } else {
                $result = $this->routeMethod($method, $params);
            }

            // If it's a notification (no ID), don't send a response
            if ($id === null) {
                return null;
            }

            return $this->successResponse($id, $result);
        } catch (Exception $exception) {
            if ($id === null) {
                return null;
            }

            // Code -32601 is Method not found
            $code = $exception->getCode() ?: -32603; // Internal error
            if ($exception->getMessage() === 'Method not found') {
                $code = -32601;
            }

            return $this->errorResponse($id, $code, $exception->getMessage());
        }
    }

    protected function routeMethod(string $method, array $params): mixed
    {
        return match ($method) {
            'initialize' => $this->handleInitialize($params),
            'notifications/initialized' => null,
            'resources/list' => $this->handleResourcesList($params),
            'resources/read' => $this->handleResourcesRead($params),
            'tools/list' => $this->handleToolsList($params),
            'tools/call' => $this->handleToolsCall($params),
            'prompts/list' => $this->handlePromptsList(),
            'prompts/get' => $this->handlePromptsGet($params),
            default => throw new Exception(message: 'Method not found', code: -32601),
        };
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, array<string, array<string, bool>>|array<string, string>|string>
     */
    protected function handleInitialize(array $params): array
    {
        $capabilities = [
            'resources' => [
                'subscribe' => false,
                'listChanged' => false,
            ],
            'tools' => [
                'listChanged' => false,
            ],
        ];

        // Only an app that registered prompts, or set instructions, changes the handshake,
        // and never on the schema-only endpoint, which has no user and serves no custom content.
        if (!$this->schemaOnly && [] !== McpExtensions::prompts()) {
            $capabilities['prompts'] = ['listChanged' => false];
        }

        $result = [
            'protocolVersion' => $this->negotiateProtocol($params['protocolVersion'] ?? null),
            'capabilities' => $capabilities,
            'serverInfo' => [
                'name' => LegacyNames::MCP_SERVER_INFO_NAME,
                'version' => '1.0.0',
            ],
        ];

        $instructions = $this->schemaOnly ? null : McpExtensions::instructions();
        if (null !== $instructions) {
            $result['instructions'] = $instructions;
        }

        return $result;
    }

    /**
     * The client's version when supported, else the newest supported one. A
     * client that names none predates negotiation and keeps the oldest.
     */
    private function negotiateProtocol(mixed $requested): string
    {
        if (null === $requested) {
            return self::PROTOCOL_VERSIONS[0];
        }

        return in_array($requested, self::PROTOCOL_VERSIONS, true)
            ? $requested
            : self::PROTOCOL_VERSIONS[array_key_last(self::PROTOCOL_VERSIONS)];
    }

    /**
     * The prompts the app registered. A key without the read scope sees none.
     *
     * @return array<string, array<int, array<string, mixed>>>
     */
    protected function handlePromptsList(): array
    {
        $principal = McpPrincipal::current();
        if ($this->schemaOnly || ($principal instanceof McpPrincipal && !$principal->canRead())) {
            return ['prompts' => []];
        }

        return ['prompts' => array_values(array_map(
            static fn (McpPrompt $prompt): array => [
                'name' => $prompt->name(),
                'description' => $prompt->description(),
                'arguments' => $prompt->arguments(),
            ],
            McpExtensions::prompts()
        ))];
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    protected function handlePromptsGet(array $params): array
    {
        $principal = McpPrincipal::current();
        if ($principal instanceof McpPrincipal && !$principal->canRead()) {
            throw new Exception(message: 'Forbidden', code: -32002);
        }

        $name = (string) ($params['name'] ?? '');
        $prompt = $this->schemaOnly ? null : (McpExtensions::prompts()[$name] ?? null);
        if (!$prompt instanceof McpPrompt) {
            throw new Exception(message: 'Prompt not found: ' . $name, code: -32602);
        }

        $arguments = is_array($params['arguments'] ?? null) ? $params['arguments'] : [];
        foreach ($prompt->arguments() as $argument) {
            if (($argument['required'] ?? false) && !isset($arguments[$argument['name']])) {
                throw new Exception(message: 'Missing required argument: ' . $argument['name'], code: -32602);
            }
        }

        return [
            'description' => $prompt->description(),
            'messages' => array_map(
                static fn (array $message): array => ['role' => $message['role'], 'content' => ['type' => 'text', 'text' => $message['text']]],
                $prompt->messages(array_map(strval(...), array_filter($arguments, is_scalar(...))))
            ),
        ];
    }

    /**
     * @return array<string, array<int, array<string, string>>>
     */
    protected function handleResourcesList(array $params): array
    {
        return ['resources' => (new ToolCatalog())->resources(schemaOnly: $this->schemaOnly)];
    }

    /**
     * @param array<string, mixed> $params
     */
    protected function handleResourcesRead(array $params): array
    {
        try {
            return (new ToolExecutor($this->schemaOnly))->readResource((string) ($params['uri'] ?? ''));
        } catch (ToolError $toolError) {
            throw new Exception($toolError->getMessage(), $toolError->getCode(), $toolError);
        }
    }

    /**
     * @return array<string, array<int, array<string, mixed>>>
     */
    protected function handleToolsList(array $params): array
    {
        return ['tools' => array_map(
            static fn (ToolDefinition $tool): array => $tool->toWireArray(),
            (new ToolCatalog())->tools($this->schemaOnly)
        )];
    }

    /**
     * @param array<string, mixed> $params
     */
    protected function handleToolsCall(array $params): array
    {
        try {
            return (new ToolExecutor($this->schemaOnly))
                ->call((string) ($params['name'] ?? ''), $params['arguments'] ?? [])
                ->toWireArray();
        } catch (ToolError $toolError) {
            throw new Exception(message: $toolError->getMessage(), code: $toolError->getCode(), previous: $toolError);
        }
    }



    /**
     * @return array<string, mixed>
     */
    protected function successResponse(mixed $id, mixed $result): array
    {
        return [
            'jsonrpc' => '2.0',
            'id' => $id,
            'result' => $result,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function errorResponse(mixed $id, int $code, string $message): array
    {
        return [
            'jsonrpc' => '2.0',
            'id' => $id,
            'error' => [
                'code' => $code,
                'message' => $message,
            ],
        ];
    }

    // ─── Schema Discovery Tool Handlers ─────────────────────────────────────




    // ─── Helpers ────────────────────────────────────────────────────────────

















}
