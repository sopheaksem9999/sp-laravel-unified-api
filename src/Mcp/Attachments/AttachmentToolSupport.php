<?php

declare(strict_types=1);

namespace Sopheak\Core\Mcp\Attachments;

use Exception;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Sopheak\Core\Mcp\McpPrincipal;
use Sopheak\Core\Mcp\ToolError;
use Sopheak\Core\Services\AttachmentAccessService;
use Sopheak\Core\Services\AttachmentStorageService;
use Sopheak\Core\Services\RecordApiResponseService;
use Sopheak\Core\Services\RecordConfigService;
use Sopheak\Core\Services\RecordService;
use Sopheak\Core\Types\RecordTableType;
use Throwable;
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

    public const string FOLDER_TABLE = 'sp_attachment_folders';

    public const string NOT_FOUND = 'Attachment not found';

    public const array VISIBILITIES = ['private', 'public', 'temp_private', 'temp_public'];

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
     * also satisfies read. No principal means no restriction. `$named` puts the
     * missing scope in the refusal.
     *
     * @throws ToolError
     */
    public static function requireScope(string $kind, bool $named = false): void
    {
        $principal = McpPrincipal::current();
        if (!$principal instanceof McpPrincipal) {
            return;
        }

        $settings = AttachmentMcpSettings::fromConfig();
        $needed = 'write' === $kind ? [$settings->writeScope()] : [$settings->readScope(), $settings->writeScope()];

        if ([] === array_intersect($needed, $principal->scopes)) {
            throw new ToolError($named ? 'Forbidden: missing scope ' . $needed[0] : 'Forbidden', -32002);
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
     * The attachment view permission, decided as the HTTP reads decide it
     * (`PermissionUtils::actionDecision` on the table): without it every row is
     * refused, the caller's own included. Unauthenticated is -32001; a caller
     * without the permission gets false.
     *
     * @throws ToolError
     */
    public static function canView(): bool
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
        $viewsAll = self::canView();
        $tenantId = self::tenantId();

        $failed = false;

        try {
            $row = self::firstRecord(RecordService::executeGetById(table: self::TABLE, id: $id, queryParams: [], tenantId: $tenantId));
            $link = [] === $row ? [] : (self::linksFor([$id], $tenantId)[$id] ?? []);
        } catch (ToolError $toolError) {
            throw $toolError;
        } catch (Throwable $exception) {
            // The tool result stays the fixed text; the cause goes to the log only.
            Log::warning('MCP attachment lookup failed.', ['exception' => $exception::class]);
            $failed = true;
        }

        // Not chained to the cause: a database exception in the chain would replace the fixed text.
        if ($failed || !$viewsAll || [] === $row || (string) ($row['id'] ?? '') !== $id) {
            throw new RuntimeException(self::NOT_FOUND);
        }

        return $row + $link;
    }

    /**
     * The create permission (or another action) on the attachment table, decided as the HTTP writes decide it.
     *
     * @throws ToolError
     */
    public static function authorize(string $action): void
    {
        $decision = PermissionUtils::actionDecision(self::user(), self::TABLE, $action);

        if (PermissionUtils::DECISION_UNAUTHENTICATED === $decision) {
            throw new ToolError('Unauthenticated', -32001);
        }

        if (PermissionUtils::DECISION_ALLOWED !== $decision) {
            throw new ToolError('Forbidden', -32002);
        }
    }

    /**
     * `authorize()` on any attachment table, naming the missing permission in the refusal.
     *
     * @throws ToolError
     */
    public static function authorizeOn(string $table, string $action): void
    {
        $decision = PermissionUtils::actionDecision(self::user(), $table, $action);

        if (PermissionUtils::DECISION_UNAUTHENTICATED === $decision) {
            throw new ToolError('Unauthenticated', -32001);
        }

        if (PermissionUtils::DECISION_ALLOWED !== $decision) {
            throw new ToolError(sprintf('Forbidden: missing permission %s:attachment', 'read' === $action ? 'view' : $action), -32002);
        }
    }

    /**
     * The folder by id in this tenant, or an empty array. Checked whatever the folder validation setting.
     *
     * @return array<string, mixed>
     */
    public static function findFolder(string $id, mixed $tenantId): array
    {
        try {
            $row = self::firstRecord(RecordService::executeGetById(table: self::FOLDER_TABLE, id: $id, queryParams: [], tenantId: $tenantId));
        } catch (Throwable $throwable) {
            Log::warning('MCP attachment folder lookup failed.', ['exception' => $throwable::class]);

            return [];
        }

        return (string) ($row['id'] ?? '') === $id ? $row : [];
    }

    /**
     * Every row matching the filters, in ascending id order, read page by page.
     *
     * @param array<string, string> $filters
     * @return list<array<string, mixed>>
     */
    public static function allRecords(string $table, array $filters, mixed $tenantId): array
    {
        $all = [];
        $cursor = '';
        do {
            $page = self::records(RecordService::executeGetByFilter($table, $filters + [
                'per_page' => RecordConfigService::perPageMax(),
                'cursor' => $cursor,
                'cursor_column' => 'id',
                'order' => 'asc',
                'sortby' => 'id',
            ], $tenantId, true, 'id'));
            $next = [] === $page ? '' : (string) $page[count($page) - 1]['id'];
            $advanced = '' !== $next && $next !== $cursor;
            $cursor = $next;
            array_push($all, ...($advanced ? $page : []));
        } while ($advanced);

        return $all;
    }

    /**
     * The one shape a folder tool returns.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public static function folder(array $row): array
    {
        return [
            'id' => (string) ($row['id'] ?? ''),
            'name' => (string) ($row['name'] ?? ''),
            'parent_id' => isset($row['parent_id']) && '' !== (string) $row['parent_id'] ? (string) $row['parent_id'] : null,
            'visibility' => (string) ($row['visibility'] ?? ''),
            'created_at' => self::timestamp($row['created_at'] ?? null),
        ];
    }

    /**
     * The name as stored: no directory part, no control characters, no trailing dots or spaces.
     *
     * @throws ToolError
     */
    public static function fileName(mixed $value): string
    {
        if (!is_string($value) || !mb_check_encoding($value, 'UTF-8')) {
            throw new ToolError('Argument "file_name" must be a string.', -32602);
        }

        $name = basename(str_replace('\\', '/', $value));
        $name = rtrim((string) preg_replace('/[\x00-\x1F\x7F]+/', '', $name), '. ');
        $name = trim($name);

        if ('' === $name || mb_strlen($name) > 255) {
            throw new ToolError('Argument "file_name" must be a file name of 1 to 255 characters.', -32602);
        }

        return $name;
    }

    /**
     * @param array<string, mixed> $arguments
     * @throws ToolError
     */
    public static function optionalString(array $arguments, string $name, int $max): ?string
    {
        if (!array_key_exists($name, $arguments) || null === $arguments[$name]) {
            return null;
        }

        $value = $arguments[$name];
        if (!is_string($value) || mb_strlen($value) > $max) {
            throw new ToolError(sprintf('Argument "%s" must be a string of at most %d characters.', $name, $max), -32602);
        }

        return '' === trim($value) ? null : $value;
    }

    /**
     * @param array<string, mixed> $arguments
     * @throws ToolError
     */
    public static function visibility(array $arguments): string
    {
        $value = $arguments['visibility'] ?? 'private';
        if (!is_string($value) || !in_array($value, self::VISIBILITIES, true)) {
            throw new ToolError('Argument "visibility" must be one of: ' . implode(', ', self::VISIBILITIES) . '.', -32602);
        }

        return $value;
    }

    /**
     * The folder and the record link target, checked as the HTTP upload checks them.
     *
     * @throws ToolError for a link the caller may not make
     * @throws RuntimeException for a missing folder or record
     */
    public static function checkTargets(?string $folderId, ?string $recordType, ?string $recordId, mixed $tenantId): void
    {
        $access = app(AttachmentAccessService::class);
        if (!$access->folderExists($folderId, $tenantId)) {
            throw new RuntimeException('Folder not found');
        }

        if (null === $recordType) {
            return;
        }

        if (!$access->targetRecordAuthorized(request(), 'link', $recordType, $recordId, $tenantId)) {
            throw new ToolError('Forbidden', -32002);
        }

        if (!$access->targetRecordExists($recordType, (string) $recordId, $tenantId)) {
            throw new RuntimeException('Target record not found');
        }
    }

    public static function sniff(string $bytes): string
    {
        return app(AttachmentStorageService::class)->sniffMimeType($bytes);
    }

    /**
     * The disk, or null when it cannot be resolved: an unconfigured disk throws a message that names it.
     */
    public static function disk(string $name): ?Filesystem
    {
        try {
            $disk = Storage::disk($name);
        } catch (Throwable $throwable) {
            Log::warning('MCP attachment upload failed.', ['exception' => $throwable::class]);

            return null;
        }

        return $disk instanceof Filesystem ? $disk : null;
    }

    /**
     * Best effort: a file that cannot be removed is logged by class and never reaches the client.
     */
    public static function discard(string $diskName, string $path): void
    {
        try {
            self::disk($diskName)?->delete($path);
        } catch (Throwable $throwable) {
            Log::warning('MCP attachment cleanup failed.', ['exception' => $throwable::class]);
        }
    }

    /**
     * The after-create hooks of the table and the global ones (webhooks go through them), as the MCP data
     * tools run them. The write is committed by now: a hook that fails is logged by class and does not undo it.
     * The payload and the response never carry the storage path or the disk.
     *
     * @param array<string, mixed> $row
     */
    public static function afterCreate(array $row, mixed $tenantId): void
    {
        try {
            $schema = SchemaRegistryUtils::getTable(self::TABLE);
            $data = array_diff_key(RecordService::stripHiddenColumns($row, $schema), array_flip(['path', 'disk']));

            app(RecordService::class)->processAfterWriteHooks(request(), self::TABLE, 'create', [
                'id' => $row['id'] ?? null,
                'payload' => $data,
                RecordConfigService::tenantColumn() => $tenantId,
                'response' => RecordApiResponseService::successWrapped($data),
            ]);
        } catch (Throwable $throwable) {
            Log::warning('MCP attachment after-create hook failed.', ['exception' => $throwable::class]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public static function normalise(mixed $data): array
    {
        if (is_object($data)) {
            $data = (array) $data;
        }

        if (is_array($data) && array_is_list($data) && [] !== $data) {
            $data = is_object($data[0]) ? (array) $data[0] : $data[0];
        }

        return is_array($data) ? $data : [];
    }

    public static function directUploadEnabled(): bool
    {
        return (bool) config('attachments.direct_upload.enabled', false);
    }

    /**
     * The `context` of the upload token (the HTTP token format has the slot, '' for a single upload). It binds the
     * token to the caller (user and MCP key) and to the visibility, so a token cannot be completed by someone else
     * or for another disk. Hashed: no part of it can be mistaken for a separator.
     *
     * @throws ToolError
     */
    public static function uploadContext(string $visibility): string
    {
        $user = self::user();
        if (!$user instanceof Authenticatable) {
            throw new ToolError('Unauthenticated', -32001);
        }

        $principal = McpPrincipal::current();

        return 'mcp:' . hash('sha256', json_encode([(string) $user->getAuthIdentifier(), $principal?->rateLimitKey, $visibility], JSON_THROW_ON_ERROR));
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
     * `created_by` only for a holder of the view permission (the table has no uploader column, so the uploader case cannot apply).
     *
     * @param array<string, mixed> $row
     * @param bool|null $canView the caller's view decision when the caller already has it, to skip deciding per row
     * @return array<string, mixed>
     */
    public static function meta(array $row, ?bool $canView = null): array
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
        if (null !== $by && '' !== (string) $by && ($canView ?? self::canView())) {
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
