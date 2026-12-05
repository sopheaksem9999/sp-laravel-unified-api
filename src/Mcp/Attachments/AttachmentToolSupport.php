<?php

declare(strict_types=1);

namespace Sopheak\Core\Mcp\Attachments;

use Exception;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Carbon;
use RuntimeException;
use Sopheak\Core\Mcp\McpPrincipal;
use Sopheak\Core\Mcp\ToolError;
use Sopheak\Core\Services\RecordConfigService;
use Sopheak\Core\Services\RecordService;
use Sopheak\Core\Types\RecordTableType;
use Sopheak\Core\Utilities\PermissionUtils;
use Sopheak\Core\Utilities\RecordUtils;
use Sopheak\Core\Utilities\SchemaRegistryUtils;

/**
 * What every MCP attachment tool shares: argument checks, the scope gate, the
 * tenant, the visibility rule and the one row shape (`AttachmentMeta`) a tool
 * may return.
 *
 * The package keeps attachments as plain records, not a model, so a row is an
 * associative array as RecordService returns it.
 */
final class AttachmentToolSupport
{
    public const string TABLE = 'sp_attachments';

    public const string LINK_TABLE = 'sp_attachment_links';

    public const string NOT_FOUND = 'Attachment not found';

    /**
     * @param array<string, mixed> $args
     * @param list<string> $allowed
     * @throws ToolError
     */
    public static function rejectUnknown(array $args, array $allowed): void
    {
        foreach (array_keys($args) as $name) {
            if (!in_array((string) $name, $allowed, true)) {
                throw new ToolError(sprintf('Unknown argument "%s".', $name), -32602);
            }
        }
    }

    /**
     * @throws ToolError
     */
    public static function requireUuid(mixed $id): string
    {
        if (!is_string($id) || 1 !== preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $id)) {
            throw new ToolError('Argument "id" must be a UUID.', -32602);
        }

        return $id;
    }

    /**
     * The key's attachment scope. `$kind` is `read` or `write`; the write scope
     * also satisfies read. No principal means no restriction.
     *
     * @throws ToolError
     */
    public static function requireScope(string $kind): void
    {
        $principal = McpPrincipal::current();
        if (!$principal instanceof McpPrincipal) {
            return;
        }

        $settings = AttachmentMcpSettings::fromConfig();
        $needed = 'write' === $kind ? [$settings->writeScope()] : [$settings->readScope(), $settings->writeScope()];

        if ([] === array_intersect($needed, $principal->scopes)) {
            throw new ToolError('Forbidden', -32002);
        }
    }

    /**
     * The tenant of this request, or null when the table has none. A table with
     * tenancy and no tenant on the request is refused, as the data tools do.
     *
     * @throws ToolError
     */
    public static function tenantId(): mixed
    {
        if (!RecordConfigService::enableTenantId()) {
            return null;
        }

        $schema = SchemaRegistryUtils::getTable(self::TABLE);
        if (!$schema instanceof RecordTableType) {
            throw new ToolError('Unknown table: ' . self::TABLE, -32001);
        }

        $resolved = RecordUtils::resolveTenantIdFromRequest(request());
        if (RecordUtils::isTenantIdMissing($resolved)) {
            if (RecordUtils::shouldApplyTenantId($schema)) {
                throw new ToolError('Tenant context is required for ' . self::TABLE . ' but none was resolved from the request.', -32001);
            }

            return null;
        }

        return $resolved;
    }

    /**
     * Who the caller may see: everything when they hold the attachment view
     * permission, else only their own uploads. Unauthenticated is -32001.
     *
     * @throws ToolError
     */
    public static function viewsAll(): bool
    {
        $decision = PermissionUtils::actionDecision(self::user(), self::TABLE, 'read');

        if (PermissionUtils::DECISION_UNAUTHENTICATED === $decision) {
            throw new ToolError('Unauthenticated', -32001);
        }

        return PermissionUtils::DECISION_ALLOWED === $decision;
    }

    public static function user(): ?Authenticatable
    {
        $user = auth(RecordConfigService::authGuard())->user();

        return $user instanceof Authenticatable ? $user : null;
    }

    /**
     * The uploader column of a row, when the app keeps one (`created_by`).
     *
     * @param array<string, mixed> $row
     */
    public static function isUploader(array $row): bool
    {
        $user = self::user();
        $by = $row['created_by'] ?? null;

        return $user instanceof Authenticatable
            && null !== $by
            && '' !== (string) $by
            && (string) $user->getAuthIdentifier() === (string) $by;
    }

    /**
     * The visible row by id: tenant scoped, and only for a caller who may see
     * it. A missing row, another tenant's row and a row the caller may not see
     * all answer the same fixed message.
     *
     * @return array<string, mixed> the row, with `record_type`, `record_id` and `collection_name` of its first link when it has one
     * @throws ToolError for authentication and tenant failures
     * @throws RuntimeException `Attachment not found` otherwise
     */
    public static function findVisible(string $id): array
    {
        $viewsAll = self::viewsAll();
        $tenantId = self::tenantId();

        try {
            $row = self::firstRecord(RecordService::executeGetById(table: self::TABLE, id: $id, queryParams: [], tenantId: $tenantId));
            $link = [] === $row ? [] : (self::linksFor([$id], $tenantId)[$id] ?? []);
        } catch (ToolError $toolError) {
            throw $toolError;
        } catch (Exception) {
            throw new RuntimeException(self::NOT_FOUND);
        }

        if ([] === $row || (string) ($row['id'] ?? '') !== $id || (!$viewsAll && !self::isUploader($row))) {
            throw new RuntimeException(self::NOT_FOUND);
        }

        return $row + $link;
    }

    /**
     * The first link of each attachment: `[attachment id => [record_type, record_id, collection_name]]`.
     *
     * @param list<string> $ids
     * @return array<string, array{record_type: mixed, record_id: mixed, collection_name: mixed}>
     */
    public static function linksFor(array $ids, mixed $tenantId): array
    {
        if ([] === $ids) {
            return [];
        }

        $result = RecordService::executeGetByFilter(self::LINK_TABLE, [
            'attachment_id' => 'in.' . implode(',', $ids),
            'per_page' => RecordConfigService::perPageMax(),
        ], $tenantId, true, 'id');

        $links = [];
        foreach (self::records($result) as $link) {
            $key = (string) ($link['attachment_id'] ?? '');
            if ('' === $key) {
                continue;
            }

            if (isset($links[$key])) {
                continue;
            }

            $links[$key] = [
                'record_type' => $link['record_type'] ?? null,
                'record_id' => $link['record_id'] ?? null,
                'collection_name' => $link['collection_name'] ?? null,
            ];
        }

        return $links;
    }

    /**
     * The `AttachmentMeta` of a row: no path, disk, URL or thumbnail.
     * `created_by` only for the uploader or a holder of the view permission.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public static function meta(array $row): array
    {
        $meta = [
            'id' => (string) ($row['id'] ?? ''),
            'title' => $row['title'] ?? null,
            'file_name' => (string) ($row['filename'] ?? ''),
            'mime_type' => (string) ($row['mime_type'] ?? ''),
            'size' => (int) ($row['size'] ?? 0),
            'visibility' => (string) ($row['visibility'] ?? ''),
            'folder_id' => isset($row['folder_id']) ? (string) $row['folder_id'] : null,
        ];

        foreach (['collection_name', 'record_type', 'record_id'] as $key) {
            if (isset($row[$key]) && '' !== (string) $row[$key]) {
                $meta[$key] = (string) $row[$key];
            }
        }

        $meta['created_at'] = self::timestamp($row['created_at'] ?? null);

        $by = $row['created_by'] ?? null;
        if (null !== $by && '' !== (string) $by && (self::isUploader($row) || self::canViewAll())) {
            $meta['created_by'] = (string) $by;
        }

        return $meta;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function records(mixed $result): array
    {
        $data = is_array($result) && array_key_exists('data', $result) ? $result['data'] : $result;
        if (!is_array($data)) {
            return [];
        }

        $records = [];
        foreach ($data as $record) {
            if (is_object($record)) {
                $record = (array) $record;
            }

            if (is_array($record)) {
                $records[] = $record;
            }
        }

        return $records;
    }

    /**
     * @return array<string, mixed>
     */
    private static function firstRecord(mixed $result): array
    {
        $data = is_array($result) && array_key_exists('data', $result) ? $result['data'] : $result;
        if (is_object($data)) {
            $data = (array) $data;
        }

        if (!is_array($data) || [] === $data) {
            return [];
        }

        // A by-id read gives the row itself; tolerate a one-row list.
        if (array_is_list($data)) {
            $data = $data[0];
            $data = is_object($data) ? (array) $data : $data;
        }

        return is_array($data) ? $data : [];
    }

    private static function canViewAll(): bool
    {
        return PermissionUtils::DECISION_ALLOWED === PermissionUtils::actionDecision(self::user(), self::TABLE, 'read');
    }

    private static function timestamp(mixed $value): ?string
    {
        if (null === $value || '' === (string) $value) {
            return null;
        }

        try {
            return Carbon::parse((string) $value)->toIso8601String();
        } catch (Exception) {
            return (string) $value;
        }
    }
}
