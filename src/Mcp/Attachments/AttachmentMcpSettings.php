<?php

declare(strict_types=1);

namespace Sopheak\Core\Mcp\Attachments;

use InvalidArgumentException;
use Sopheak\Core\Mcp\Contracts\McpTool;
use Sopheak\Core\Mcp\McpExposure;
use Sopheak\Core\Types\RecordTableType;
use Sopheak\Core\Utilities\SchemaRegistryUtils;

/**
 * The `record.mcp.attachments` settings, validated.
 *
 * With the flag off nothing is validated and nothing is registered. With it on,
 * a bad value fails loudly (the same stance as `record.mcp.tools`).
 */
final readonly class AttachmentMcpSettings
{
    private const int MIN_CAP = 1024;

    /**
     * The attachment tool classes, in `tools/list` order. Each tool task appends here.
     *
     * @var list<class-string<McpTool>>
     */
    private const array TOOLS = [
        AttachmentGetTool::class,
        AttachmentListTool::class,
        AttachmentReadTool::class,
        AttachmentUploadTool::class,
        AttachmentCreateUploadUrlTool::class,
        AttachmentCompleteUploadTool::class,
        AttachmentFolderListTool::class,
        AttachmentFolderCreateTool::class,
        AttachmentMoveTool::class,
        AttachmentDeleteTool::class,
    ];

    /**
     * The table action whose MCP exposure (`mcp`, `mcp_actions` of `sp_attachments`) decides each tool,
     * as it does for the generated tools. The folder tools follow it too: what keeps attachments from
     * agents keeps their folders away.
     *
     * @var array<class-string<McpTool>, string>
     */
    private const array EXPOSURE_ACTION = [
        AttachmentListTool::class => 'list',
        AttachmentGetTool::class => 'read',
        AttachmentReadTool::class => 'read',
        AttachmentUploadTool::class => 'create',
        AttachmentCreateUploadUrlTool::class => 'create',
        AttachmentCompleteUploadTool::class => 'create',
        AttachmentFolderListTool::class => 'list',
        AttachmentFolderCreateTool::class => 'create',
        AttachmentMoveTool::class => 'update',
        AttachmentDeleteTool::class => 'delete',
    ];

    private function __construct(
        private bool $enabled,
        private int $maxInlineReadBytes,
        private int $maxInlineUploadBytes,
        private string $readScope,
        private string $writeScope,
    ) {
    }

    public static function fromConfig(): self
    {
        $enabled = (bool) config('record.mcp.attachments.enabled', false);
        $read = (int) config('record.mcp.attachments.max_inline_read_bytes', 262144);
        $upload = (int) config('record.mcp.attachments.max_inline_upload_bytes', 1048576);
        $readScope = (string) config('record.mcp.attachments.scopes.read', 'attachment:read');
        $writeScope = (string) config('record.mcp.attachments.scopes.write', 'attachment:write');

        if ($enabled) {
            self::validate($read, $upload, $readScope, $writeScope);
        }

        return new self($enabled, $read, $upload, $readScope, $writeScope);
    }

    /**
     * The tool classes to register: empty when the flag is off.
     *
     * @return list<class-string<McpTool>>
     */
    public static function registeredToolClasses(): array
    {
        if (!self::fromConfig()->enabled()) {
            return [];
        }

        // A table kept from MCP agents keeps its attachment tools away too. An unknown table is left to
        // the tools themselves (they refuse the call).
        $table = SchemaRegistryUtils::getTable(AttachmentToolSupport::TABLE);
        if (!$table instanceof RecordTableType) {
            return self::TOOLS;
        }

        return array_values(array_filter(
            self::TOOLS,
            static fn (string $class): bool => McpExposure::allows($table, self::EXPOSURE_ACTION[$class]),
        ));
    }

    public function enabled(): bool
    {
        return $this->enabled;
    }

    public function maxInlineReadBytes(): int
    {
        return $this->maxInlineReadBytes;
    }

    public function maxInlineUploadBytes(): int
    {
        return $this->maxInlineUploadBytes;
    }

    public function readScope(): string
    {
        return $this->readScope;
    }

    public function writeScope(): string
    {
        return $this->writeScope;
    }

    private static function validate(int $read, int $upload, string $readScope, string $writeScope): void
    {
        if (!(bool) config('attachments.enabled', true)) {
            throw new InvalidArgumentException('record.mcp.attachments.enabled is on, but the attachments module is off (attachments.enabled). Enable the attachments module or turn the MCP attachment tools off.');
        }

        // attachments.max_upload_size is in kilobytes.
        $moduleMax = (int) config('attachments.max_upload_size', 10240) * 1024;

        foreach (['max_inline_read_bytes' => $read, 'max_inline_upload_bytes' => $upload] as $key => $value) {
            if ($value < self::MIN_CAP) {
                throw new InvalidArgumentException(sprintf('record.mcp.attachments.%s must be at least %d bytes, %d given.', $key, self::MIN_CAP, $value));
            }

            if ($value > $moduleMax) {
                throw new InvalidArgumentException(sprintf('record.mcp.attachments.%s (%d bytes) is above the attachments module limit attachments.max_upload_size (%d bytes).', $key, $value, $moduleMax));
            }
        }

        if ('' === $readScope || '' === $writeScope) {
            throw new InvalidArgumentException('record.mcp.attachments.scopes.read and .write must not be empty.');
        }
    }
}
