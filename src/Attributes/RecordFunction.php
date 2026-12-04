<?php

declare(strict_types=1);

namespace Sopheak\Core\Attributes;

use Sopheak\Core\Types\RecordSchemaType;
use Attribute;
use Sopheak\Core\Enums\RecordFunctionMethodEnum;

/**
 * Declare a table-scoped custom function on a method.
 *
 * This attribute is discovered only when attribute discovery is enabled and the
 * class is discovered as a RecordTable via #[RecordTable].
 */
#[Attribute(Attribute::TARGET_METHOD | Attribute::IS_REPEATABLE)]
class RecordFunction
{
    public function __construct(
        public readonly ?string $name = null,
        public readonly ?string $table = null,
        public readonly array|string|RecordFunctionMethodEnum $httpMethod = [RecordFunctionMethodEnum::GET->value],
        public readonly bool $isPublic = false,
        public readonly array|string|null $pmsName = null,
        public readonly bool $disableCache = true,
        public readonly ?int $cacheTTL = null,
        /** Display name for OpenAPI summary generation. Unrelated to $name (which overrides the function's route key) — falls back to $description, then a humanized function key, when empty. */
        public readonly ?string $displayName = null,
        public readonly ?string $description = null,
        public readonly RecordSchemaType|array|null $querySchema = null,
        public readonly RecordSchemaType|array|null $payloadSchema = null,
        public readonly RecordSchemaType|array|null $responseSchema = null,
        public readonly array|string|null $clearCacheTables = null,
        public readonly array|string|null $middleware = null,
        /** Publish the function as an MCP / AI SDK tool (opt-in). */
        public readonly bool $mcp = false,
        public readonly ?string $mcpDescription = null,
    ) {
    }
}
