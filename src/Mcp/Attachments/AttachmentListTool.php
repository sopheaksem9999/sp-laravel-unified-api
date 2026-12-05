<?php

declare(strict_types=1);

namespace Sopheak\Core\Mcp\Attachments;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Sopheak\Core\Mcp\Contracts\McpTool;
use Sopheak\Core\Mcp\ToolError;
use Sopheak\Core\Services\RecordConfigService;
use Sopheak\Core\Services\RecordService;

/**
 * `attachment_list`: attachment metadata, newest id order, paged by cursor.
 */
final class AttachmentListTool implements McpTool
{
    private const int DEFAULT_LIMIT = 25;

    private const int MAX_LIMIT = 100;

    private const array ARGUMENTS = ['record_type', 'record_id', 'folder_id', 'collection_name', 'limit', 'cursor'];

    public function name(): string
    {
        return 'attachment_list';
    }

    public function description(): string
    {
        return 'List attachment metadata, optionally for one record (record_type and record_id together), a folder or a collection. Pass the previous next_cursor as cursor to read the next page.';
    }

    /**
     * @return array<string, array<string, array<string, int|string>>|string|bool>
     */
    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'record_type' => ['type' => 'string', 'description' => 'Table of the record the attachments are linked to. Needs record_id.'],
                'record_id' => ['type' => 'string', 'description' => 'Id of that record. Needs record_type.'],
                'folder_id' => ['type' => 'string'],
                'collection_name' => ['type' => 'string'],
                'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => self::MAX_LIMIT, 'default' => self::DEFAULT_LIMIT],
                'cursor' => ['type' => 'string', 'description' => 'The next_cursor of the previous page.'],
            ],
            'additionalProperties' => false,
        ];
    }

    /**
     * @return array<string, array<string, array<string, mixed[]|string>>|string[]|string>
     */
    public function outputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'data' => ['type' => 'array', 'items' => AttachmentToolSchemas::meta()],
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

    public function handle(array $arguments): array
    {
        AttachmentToolSupport::requireScope('read');
        AttachmentToolSupport::rejectUnknown($arguments, self::ARGUMENTS);

        $recordType = $this->optionalString($arguments, 'record_type');
        $recordId = $this->optionalString($arguments, 'record_id');
        $folderId = $this->optionalString($arguments, 'folder_id');
        $collection = $this->optionalString($arguments, 'collection_name');
        $cursor = $this->optionalString($arguments, 'cursor');
        $limit = $this->limit($arguments);

        if (null !== $recordType && null === $recordId) {
            throw new ToolError('Argument "record_id" is required with "record_type".', -32602);
        }

        if (null !== $recordId && null === $recordType) {
            throw new ToolError('Argument "record_type" is required with "record_id".', -32602);
        }

        $viewsAll = AttachmentToolSupport::viewsAll();
        $tenantId = AttachmentToolSupport::tenantId();

        $filters = [];
        if (null !== $folderId) {
            $filters['folder_id'] = 'eq.' . $folderId;
        }

        if (null !== $recordType || null !== $collection) {
            $linked = $this->linkedIds($recordType, $recordId, $collection, $tenantId);
            if ([] === $linked) {
                return ['data' => [], 'next_cursor' => null];
            }

            $filters['id'] = 'in.' . implode(',', $linked);
        }

        // One row more than asked for tells whether a next page exists: the
        // paginator's own next cursor is the last row's, even on the last page.
        $pageSize = min($limit, max(1, RecordConfigService::perPageMax() - 1));
        $params = $filters + [
            'per_page' => $pageSize + 1,
            'cursor' => $cursor ?? '',
            'cursor_column' => 'id',
            'order' => 'asc',
            'sortby' => 'id',
        ];

        $rows = $viewsAll
            ? AttachmentToolSupport::records(RecordService::executeGetByFilter(AttachmentToolSupport::TABLE, $params, $tenantId, true, 'id'))
            : $this->ownRows($params, $tenantId);

        $more = count($rows) > $pageSize;
        $rows = array_slice($rows, 0, $pageSize);
        $links = AttachmentToolSupport::linksFor(array_map(static fn (array $row): string => (string) $row['id'], $rows), $tenantId);

        $data = [];
        foreach ($rows as $row) {
            $data[] = AttachmentToolSupport::meta($row + ($links[(string) $row['id']] ?? []));
        }

        return ['data' => $data, 'next_cursor' => $more && [] !== $rows ? (string) $rows[count($rows) - 1]['id'] : null];
    }

    /**
     * The caller's own uploads, for a caller without the view permission. The
     * uploader column is the app's (`created_by`), not part of the built-in
     * table schema, so the filter goes on the query itself; with no such
     * column nothing is theirs.
     *
     * @param array<string, mixed> $params
     * @return list<array<string, mixed>>
     */
    private function ownRows(array $params, mixed $tenantId): array
    {
        $user = AttachmentToolSupport::user();
        if (!$user instanceof Authenticatable || !Schema::hasColumn(AttachmentToolSupport::TABLE, 'created_by')) {
            return [];
        }

        $request = Request::create(uri: '/', method: 'GET', parameters: $params);
        if (null !== $tenantId) {
            $request->attributes->set('resolved_tenant_id', $tenantId);
        }

        $builder = DB::table(AttachmentToolSupport::TABLE)->where('created_by', (string) $user->getAuthIdentifier());
        if (null !== $tenantId) {
            // A raw builder carries no tenant scope of its own.
            $builder->where(RecordConfigService::tenantColumn(), $tenantId);
        }

        return AttachmentToolSupport::records(RecordService::applyRequestFilters($request, $builder, $tenantId, true, 'id'));
    }

    /**
     * @param array<string, mixed> $arguments
     * @throws ToolError
     */
    private function optionalString(array $arguments, string $key): ?string
    {
        if (!array_key_exists($key, $arguments) || null === $arguments[$key]) {
            return null;
        }

        if (!is_string($arguments[$key]) || '' === $arguments[$key]) {
            throw new ToolError(sprintf('Argument "%s" must be a non-empty string.', $key), -32602);
        }

        return $arguments[$key];
    }

    /**
     * @param array<string, mixed> $arguments
     * @throws ToolError
     */
    private function limit(array $arguments): int
    {
        if (!array_key_exists('limit', $arguments) || null === $arguments['limit']) {
            return self::DEFAULT_LIMIT;
        }

        $limit = $arguments['limit'];
        if (!is_int($limit) || $limit < 1 || $limit > self::MAX_LIMIT) {
            throw new ToolError(sprintf('Argument "limit" must be an integer from 1 to %d.', self::MAX_LIMIT), -32602);
        }

        return $limit;
    }

    /**
     * @return list<string>
     */
    private function linkedIds(?string $recordType, ?string $recordId, ?string $collection, mixed $tenantId): array
    {
        $filters = ['per_page' => 10000];
        if (null !== $recordType) {
            $filters['record_type'] = 'eq.' . $recordType;
            $filters['record_id'] = 'eq.' . $recordId;
        }

        if (null !== $collection) {
            $filters['collection_name'] = 'eq.' . $collection;
        }

        $ids = [];
        foreach (AttachmentToolSupport::records(RecordService::executeGetByFilter(AttachmentToolSupport::LINK_TABLE, $filters, $tenantId, true, 'id')) as $link) {
            $ids[(string) $link['attachment_id']] = true;
        }

        return array_map(strval(...), array_keys($ids));
    }
}
