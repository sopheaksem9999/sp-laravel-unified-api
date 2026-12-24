<?php

declare(strict_types=1);

namespace Sopheak\Core\Mcp\Attachments;

use RuntimeException;
use Sopheak\Core\Mcp\Contracts\McpTool;
use Sopheak\Core\Mcp\RecordHookPipeline;
use Sopheak\Core\Mcp\ToolError;
use Sopheak\Core\Services\RecordService;

/**
 * `attachment_folder_create`: one folder, at the root or inside another, with the defaults of the HTTP route.
 */
final class AttachmentFolderCreateTool implements McpTool
{
    public function name(): string
    {
        return 'attachment_folder_create';
    }

    public function description(): string
    {
        return 'Create an attachment folder, at the root or inside another folder (parent_id). Names are not unique: list first to avoid creating a second folder with the same name.';
    }

    /**
     * @return array<string, mixed>
     */
    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'name' => ['type' => 'string', 'maxLength' => 255],
                'parent_id' => ['type' => 'string', 'description' => 'The folder to create this one in. Omit for the root.'],
            ],
            'required' => ['name'],
            'additionalProperties' => false,
        ];
    }

    public function outputSchema(): array
    {
        return AttachmentToolSchemas::folder();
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
        AttachmentToolSupport::rejectUnknown($arguments, ['name', 'parent_id']);

        $name = AttachmentToolSupport::optionalString($arguments, 'name', 255);
        if (null === $name) {
            throw new ToolError('Argument "name" is required.', -32602);
        }

        $parentId = AttachmentToolSupport::optionalString($arguments, 'parent_id', 255);

        AttachmentToolSupport::authorizeOn(AttachmentToolSupport::FOLDER_TABLE, 'create');
        $tenantId = AttachmentToolSupport::tenantId();

        if (null !== $parentId && [] === AttachmentToolSupport::findFolder($parentId, $tenantId)) {
            throw new RuntimeException('Parent folder not found');
        }

        $payload = ['name' => $name, 'parent_id' => $parentId, 'scope' => 'internal', 'visibility' => 'private'];
        $result = (new RecordHookPipeline(app(RecordService::class)))->create(AttachmentToolSupport::FOLDER_TABLE, $payload, [], $tenantId);

        return AttachmentToolSupport::folder(AttachmentToolSupport::normalise($result['data'] ?? []));
    }
}
