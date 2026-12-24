<?php

declare(strict_types=1);

namespace Sopheak\Core\Mcp\Contracts;

/**
 * A tool whose change removes data: `tools/list` marks it `destructiveHint`, so a client can ask first.
 */
interface DestructiveMcpTool extends McpTool
{
}
