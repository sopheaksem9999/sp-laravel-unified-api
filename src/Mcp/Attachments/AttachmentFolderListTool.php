<?php

declare(strict_types=1);

namespace Sopheak\Core\Mcp\Attachments;

use Sopheak\Core\Mcp\Contracts\McpTool;
use Sopheak\Core\Mcp\ToolError;
use Sopheak\Core\Services\RecordConfigService;
use Sopheak\Core\Services\RecordService;

/**
 * `attachment_folder_list`: attachment folders, ascending id order, paged by cursor.
 */
final class AttachmentFolderListTool implements McpTool
{
    private const int DEFAULT_LIMIT = 25;

    private const int MAX_LIMIT = 100;

    public function name(): string
    {
        return 'attachment_folder_list';
    }

    public function description(): string
    {
        return 'List attachment folders (id, name, parent_id). Find a folder by its exact name, or the folders inside one with parent_id. Pass the previous next_cursor as cursor to read the next page.';
    }

    /**
     * @return array<string, mixed>
     */
    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'name' => ['type' => 'string', 'maxLength' => 255, 'description' => 'Exact folder name.'],
                'parent_id' => ['type' => 'string', 'description' => 'Only the folders inside this one.'],
                'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => self::MAX_LIMIT, 'default' => self::DEFAULT_LIMIT],
                'cursor' => ['type' => 'string', 'description' => 'The next_cursor of the previous page.'],
            ],
            'additionalProperties' => false,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function outputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'data' => ['type' => 'array', 'items' => AttachmentToolSchemas::folder()],
                'next_cursor' => ['type' => ['string', 'null']],
            ],
            'required' => ['data', 'next_cursor'],
        ];
    }

    public function changesData(): bool
    {
        return false;
    }

    public function permission(): ?array
    {
        return null;
    }

    /**
     * @return array<string, string|list<array<string, mixed>>|null>
     */
    public function handle(array $arguments): array
    {
        AttachmentToolSupport::requireScope('read', true);
        AttachmentToolSupport::rejectUnknown($arguments, ['name', 'parent_id', 'limit', 'cursor']);

        $name = AttachmentToolSupport::optionalString($arguments, 'name', 255);
        $parentId = AttachmentToolSupport::optionalString($arguments, 'parent_id', 255);
        $cursor = AttachmentToolSupport::optionalString($arguments, 'cursor', 1024);
        $limit = $arguments['limit'] ?? self::DEFAULT_LIMIT;
        if (!is_int($limit) || $limit < 1 || $limit > self::MAX_LIMIT) {
            throw new ToolError(sprintf('Argument "limit" must be an integer from 1 to %d.', self::MAX_LIMIT), -32602);
        }

        AttachmentToolSupport::authorizeOn(AttachmentToolSupport::FOLDER_TABLE, 'read');
        $tenantId = AttachmentToolSupport::tenantId();

        // One row more than asked for tells whether a next page exists.
        $pageSize = min($limit, max(1, RecordConfigService::perPageMax() - 1));
        $params = [
            'per_page' => $pageSize + 1,
            'cursor' => $cursor ?? '',
            'cursor_column' => 'id',
            'order' => 'asc',
            'sortby' => 'id',
        ];
        if (null !== $name) {
            $params['name'] = 'eq.' . $name;
        }

        if (null !== $parentId) {
            $params['parent_id'] = 'eq.' . $parentId;
        }

        $rows = AttachmentToolSupport::records(RecordService::executeGetByFilter(AttachmentToolSupport::FOLDER_TABLE, $params, $tenantId, true, 'id'));
        $more = count($rows) > $pageSize;
        $rows = array_slice($rows, 0, $pageSize);

        return [
            'data' => array_map(AttachmentToolSupport::folder(...), $rows),
            'next_cursor' => $more && [] !== $rows ? (string) $rows[count($rows) - 1]['id'] : null,
        ];
    }
}
