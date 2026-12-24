<?php

declare(strict_types=1);

namespace Sopheak\Core\Mcp\Attachments;

use RuntimeException;
use Sopheak\Core\Mcp\Contracts\McpTool;
use Sopheak\Core\Mcp\RecordHookPipeline;
use Sopheak\Core\Mcp\ToolError;
use Sopheak\Core\Services\RecordService;

/**
 * `attachment_move`: put one attachment in another folder, or at the root.
 */
final class AttachmentMoveTool implements McpTool
{
    public function name(): string
    {
        return 'attachment_move';
    }

    public function description(): string
    {
        return 'Move an attachment into a folder, or to the root with folder_id null. Its record links do not change.';
    }

    /**
     * @return array<string, mixed>
     */
    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'id' => ['type' => 'string', 'format' => 'uuid', 'description' => 'The attachment id (UUID).'],
                'folder_id' => ['type' => ['string', 'null'], 'description' => 'The destination folder, or null for the root.'],
            ],
            'required' => ['id', 'folder_id'],
            'additionalProperties' => false,
        ];
    }

    public function outputSchema(): array
    {
        return AttachmentToolSchemas::meta();
    }

    public function changesData(): bool
    {
        return true;
    }

    public function permission(): ?array
    {
        return null;
    }

    public function handle(array $arguments): array
    {
        AttachmentToolSupport::requireScope('write', true);
        AttachmentToolSupport::rejectUnknown($arguments, ['id', 'folder_id']);
        $id = AttachmentToolSupport::requireUuid($arguments['id'] ?? null);

        // An omitted folder_id must never read as "the root".
        $folderId = array_key_exists('folder_id', $arguments) ? $arguments['folder_id'] : false;
        if (null !== $folderId && (!is_string($folderId) || '' === trim($folderId) || mb_strlen($folderId) > 255)) {
            throw new ToolError('Argument "folder_id" is required: a folder id, or null for the root.', -32602);
        }

        AttachmentToolSupport::authorizeOn(AttachmentToolSupport::TABLE, 'update');
        AttachmentToolSupport::findVisible($id);
        $tenantId = AttachmentToolSupport::tenantId();

        if (null !== $folderId && [] === AttachmentToolSupport::findFolder($folderId, $tenantId)) {
            throw new RuntimeException('Folder not found');
        }

        (new RecordHookPipeline(app(RecordService::class)))->update(AttachmentToolSupport::TABLE, $id, ['folder_id' => $folderId], [], $tenantId);

        return AttachmentToolSupport::meta(AttachmentToolSupport::findVisible($id));
    }
}
