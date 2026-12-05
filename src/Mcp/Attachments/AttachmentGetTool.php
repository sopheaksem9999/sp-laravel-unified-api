<?php

declare(strict_types=1);

namespace Sopheak\Core\Mcp\Attachments;

use Sopheak\Core\Mcp\Contracts\McpTool;

/**
 * `attachment_get`: the metadata of one attachment, never its bytes, path or URL.
 */
final class AttachmentGetTool implements McpTool
{
    public function name(): string
    {
        return 'attachment_get';
    }

    public function description(): string
    {
        return 'Get the metadata of one attachment by id (title, file name, type, size, visibility, folder and the record it is linked to). It never returns the file content or a storage location.';
    }

    /**
     * @return array<string, array<string, array<string, string>>|string[]|string|bool>
     */
    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'id' => ['type' => 'string', 'format' => 'uuid', 'description' => 'The attachment id (UUID).'],
            ],
            'required' => ['id'],
            'additionalProperties' => false,
        ];
    }

    public function outputSchema(): array
    {
        return AttachmentToolSchemas::meta();
    }

    public function changesData(): bool
    {
        return false;
    }

    public function permission(): ?array
    {
        return null;
    }

    public function handle(array $arguments): array
    {
        AttachmentToolSupport::requireScope('read');
        AttachmentToolSupport::rejectUnknown($arguments, ['id']);
        $id = AttachmentToolSupport::requireUuid($arguments['id'] ?? null);

        return AttachmentToolSupport::meta(AttachmentToolSupport::findVisible($id));
    }
}
