<?php

declare(strict_types=1);

namespace Sopheak\Core\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Sopheak\Core\Mcp\McpResourceOAuth;

/** RFC 9728 Protected Resource Metadata for the Data MCP endpoints. */
final class McpProtectedResourceController
{
    public function __invoke(): JsonResponse
    {
        abort_unless(McpResourceOAuth::enabled(), 404);

        return response()->json(McpResourceOAuth::metadata(), 200, ['Cache-Control' => 'no-store']);
    }
}
