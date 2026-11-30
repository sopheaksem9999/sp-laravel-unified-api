<?php

declare(strict_types=1);

namespace Sopheak\Core\Http\Controllers\Concerns;

use Exception;
use InvalidArgumentException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Sopheak\Core\Exceptions\VersionConflictException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Sopheak\Core\Enums\RecordApiJsonResponseEnum;
use Sopheak\Core\Exceptions\RecordNotFoundException;
use Sopheak\Core\Services\RecordApiResponseService;
use Sopheak\Core\Services\RecordConfigService;
use Sopheak\Core\Services\RecordService;
use Sopheak\Core\Types\RecordTableType;
use Sopheak\Core\Utilities\DefaultValidationUtils;
use Sopheak\Core\Utilities\JsonColumnPayload;
use Sopheak\Core\Utilities\SchemaRegistryUtils;

/**
 * @property RecordService $recordService
 */
trait HasCrudOperations
{
    /**
     * List records for a table.
     */
    public function listRecords(Request $request, string $table): JsonResponse
    {
        try {
            $tableSchema = $this->resolveSchemaOrFail($table);

            if (!$this->isReadEndpointEnabled($tableSchema)) {
                return $this->resourceNotAvailableResponse();
            }

            $this->authorizeAction($table, 'read');

            [$tenantId, $tenantError] = $this->resolveTenantContext($request, $tableSchema, table: $table);
            if ($tenantError instanceof JsonResponse) {
                return $tenantError;
            }

            $triggerParams = $this->recordService->executeGlobalTrigger(
                hook: 'beforeRead',
                params: [$request, $table, ['type' => 'index', RecordConfigService::tenantColumn() => $tenantId]]
            );
            if (isset($triggerParams[0]) && $triggerParams[0] instanceof Request) {
                $request = $triggerParams[0];
            }

            $result = $this->recordService->listRecords(request: $request, table: $table, tenantId: $tenantId);

            $data    = $result['data'];
            $meta    = $result['meta'];
            $headers = $result['headers'];
            $request = $result['request'];

            if (isset($result['from_cache']) && $result['from_cache']) {
                return RecordApiResponseService::successWrapped($data, $meta, RecordApiJsonResponseEnum::SUCCESS->value, $headers);
            }

            $response = RecordApiResponseService::successWrapped($data, $meta, RecordApiJsonResponseEnum::SUCCESS->value, $headers);

            $this->recordService->executeTableTrigger(
                trigger: $tableSchema->afterRead ?? null,
                params: [
                    $request,
                    $table,
                    [
                        'type'                                  => 'index',
                        'filters'                               => $result['filters'] ?? [],
                        'data'                                  => $data,
                        'meta'                                  => $meta,
                        RecordConfigService::tenantColumn()     => $tenantId,
                        'response'                              => $response,
                    ],
                ]
            );

            $this->recordService->executeGlobalTrigger(
                hook: 'afterRead',
                params: [
                    $request,
                    $table,
                    [
                        'type'                                  => 'index',
                        'filters'                               => $result['filters'] ?? [],
                        'data'                                  => $data,
                        'meta'                                  => $meta,
                        RecordConfigService::tenantColumn()     => $tenantId,
                        'response'                              => $response,
                    ],
                ]
            );

            return $response;
        } catch (RecordNotFoundException $e) {
            return RecordApiResponseService::errorWrapped($e->getMessage(), RecordApiJsonResponseEnum::NOT_FOUND->value);
        } catch (InvalidArgumentException $e) {
            return RecordApiResponseService::errorWrapped($e->getMessage(), RecordApiJsonResponseEnum::VALIDATION_ERROR->value);
        } catch (HttpResponseException $e) {
            return $e->getResponse();
        } catch (Exception $e) {
            return RecordApiResponseService::errorFromException($e, 'An error occurred', RecordApiJsonResponseEnum::SERVER_ERROR->value);
        }
    }

    /**
     * Get a single record by ID.
     */
    public function getRecordById(Request $request, string $table, mixed $id): JsonResponse
    {
        try {
            $tableSchema = $this->resolveSchemaOrFail($table);

            if (!$this->isReadEndpointEnabled($tableSchema)) {
                return $this->resourceNotAvailableResponse();
            }

            $this->authorizeAction($table, 'read');

            [$tenantId, $tenantError] = $this->resolveTenantContext($request, $tableSchema, table: $table);
            if ($tenantError instanceof JsonResponse) {
                return $tenantError;
            }

            $triggerParams = $this->recordService->executeGlobalTrigger(
                hook: 'beforeRead',
                params: [$request, $table, ['type' => 'show', 'id' => $id, RecordConfigService::tenantColumn() => $tenantId]]
            );
            if (isset($triggerParams[0]) && $triggerParams[0] instanceof Request) {
                $request = $triggerParams[0];
            }

            $result  = $this->recordService->getRecord(request: $request, table: $table, id: $id, tenantId: $tenantId);
            $record  = $result['data'];
            $request = $result['request'];

            if (isset($result['from_cache']) && $result['from_cache']) {
                return $this->withVersionETag(RecordApiResponseService::successWrapped($record), $tableSchema, $record);
            }

            if (!$record) {
                return RecordApiResponseService::errorWrapped('Not found', RecordApiJsonResponseEnum::NOT_FOUND->value);
            }

            $response = $this->withVersionETag(RecordApiResponseService::successWrapped($record), $tableSchema, $record);

            $this->recordService->executeTableTrigger(
                trigger: $tableSchema->afterRead ?? null,
                params: [
                    $request,
                    $table,
                    [
                        'type'                              => 'show',
                        'id'                                => $id,
                        RecordConfigService::tenantColumn() => $tenantId,
                        'record'                            => $record,
                        'response'                          => $response,
                    ],
                ]
            );

            $this->recordService->executeGlobalTrigger(
                hook: 'afterRead',
                params: [
                    $request,
                    $table,
                    [
                        'type'                              => 'show',
                        'id'                                => $id,
                        RecordConfigService::tenantColumn() => $tenantId,
                        'record'                            => $record,
                        'response'                          => $response,
                    ],
                ]
            );

            return $response;
        } catch (RecordNotFoundException $e) {
            return RecordApiResponseService::errorWrapped($e->getMessage(), RecordApiJsonResponseEnum::NOT_FOUND->value);
        } catch (InvalidArgumentException $e) {
            return RecordApiResponseService::errorWrapped($e->getMessage(), RecordApiJsonResponseEnum::VALIDATION_ERROR->value);
        } catch (HttpResponseException $e) {
            return $e->getResponse();
        } catch (Exception $e) {
            return RecordApiResponseService::errorFromException($e, 'An error occurred', RecordApiJsonResponseEnum::SERVER_ERROR->value);
        }
    }

    /**
     * Create a new record.
     */
    public function createRecord(Request $request, string $table): JsonResponse
    {
        try {
            $tableSchema = $this->resolveSchemaOrFail($table);

            if (!$this->isCreateEndpointEnabled($tableSchema)) {
                return $this->resourceNotAvailableResponse();
            }

            $this->authorizeAction($table, 'create');
            $this->resolveActualTableName($table);

            [$tenantId, $tenantError] = $this->resolveTenantContext($request, $tableSchema, table: $table);
            if ($tenantError instanceof JsonResponse) {
                return $tenantError;
            }

            $triggerParams = $this->recordService->executeGlobalTrigger(
                hook: 'beforeCreate',
                params: [$request, $table, [RecordConfigService::tenantColumn() => $tenantId]]
            );
            if (isset($triggerParams[0]) && $triggerParams[0] instanceof Request) {
                $request = $triggerParams[0];
            }

            $triggerParams = $this->recordService->executeTableTrigger(
                trigger: $tableSchema->beforeCreate ?? null,
                params: [$request, $table, [RecordConfigService::tenantColumn() => $tenantId]]
            );
            if (isset($triggerParams[0]) && $triggerParams[0] instanceof Request) {
                $request = $triggerParams[0];
            }

            if ($tableSchema->createValidator) {
                $response = $this->runTableValidators($tableSchema->createValidator, $request, null);
                if ($response instanceof JsonResponse) {
                    return $response;
                }
            }

            if (
                RecordConfigService::defaultValidationEnabled()
                && (!RecordConfigService::defaultValidationOnlyWhenMissing() || null === $tableSchema->createValidator)
            ) {
                $rules = DefaultValidationUtils::buildCreateRules($tableSchema);

                if ($rules !== []) {
                    $validator = Validator::make(JsonColumnPayload::decodeForValidation($tableSchema, $request->all()), $rules);
                    if ($validator->fails()) {
                        return RecordApiResponseService::errorWrapped('Validation failed', RecordApiJsonResponseEnum::VALIDATION_ERROR->value, $validator->errors()->toArray());
                    }
                }
            }

            // Request::all() merges the query string in, so a `?select=...` (or any other
            // query param) riding along on a write request must not be treated as a payload
            // field to write/validate — only the actual body belongs in the create/update payload.
            $payload = $request->except(array_keys($request->query()));

            return $this->withinTransaction(function () use ($request, $table, $payload, $tenantId): JsonResponse {
                $result     = $this->recordService->createRecord(table: $table, payload: $payload, tenantId: $tenantId);
                $insertedId = $result['id'];

                $recordData     = $this->fetchRecordData(request: $request, table: $table, id: $insertedId, tenantId: $tenantId);
                $recordResponse = RecordApiResponseService::successWrapped($recordData);

                $tenantColumn = RecordConfigService::tenantColumn();
                $this->recordService->processPostWriteLogic(
                    request: $request,
                    table: $table,
                    operation: 'create',
                    recordContext: [
                        'id'          => $insertedId,
                        'payload'     => $result['payload'],
                        $tenantColumn => $result[$tenantColumn] ?? $tenantId,
                        'response'    => $recordResponse,
                    ]
                );

                return $recordResponse;
            });
        } catch (RecordNotFoundException $e) {
            return RecordApiResponseService::errorWrapped($e->getMessage(), RecordApiJsonResponseEnum::NOT_FOUND->value);
        } catch (InvalidArgumentException $e) {
            return RecordApiResponseService::errorWrapped($e->getMessage(), RecordApiJsonResponseEnum::VALIDATION_ERROR->value);
        } catch (ValidationException $e) {
            return RecordApiResponseService::errorWrapped('Validation failed', RecordApiJsonResponseEnum::VALIDATION_ERROR->value, $e->errors());
        } catch (HttpResponseException $e) {
            return $e->getResponse();
        } catch (Exception $e) {
            return RecordApiResponseService::errorFromException($e, 'An error occurred', RecordApiJsonResponseEnum::SERVER_ERROR->value);
        }
    }

    /**
     * Update a record by ID.
     */
    public function updateRecord(Request $request, string $table, string $id): JsonResponse
    {
        try {
            $tableSchema = $this->resolveSchemaOrFail($table);

            if (!$this->isUpdateEndpointEnabled($tableSchema)) {
                return $this->resourceNotAvailableResponse();
            }

            $this->authorizeAction($table, 'update');
            $this->resolveActualTableName($table);

            [$tenantId, $tenantError] = $this->resolveTenantContext($request, $tableSchema, table: $table);
            if ($tenantError instanceof JsonResponse) {
                return $tenantError;
            }

            $triggerParams = $this->recordService->executeGlobalTrigger(
                hook: 'beforeUpdate',
                params: [$request, $table, ['id' => $id, RecordConfigService::tenantColumn() => $tenantId]]
            );
            if (isset($triggerParams[0]) && $triggerParams[0] instanceof Request) {
                $request = $triggerParams[0];
            }

            $triggerParams = $this->recordService->executeTableTrigger(
                trigger: $tableSchema->beforeUpdate ?? null,
                params: [$request, $table, ['id' => $id, RecordConfigService::tenantColumn() => $tenantId]]
            );
            if (isset($triggerParams[0]) && $triggerParams[0] instanceof Request) {
                $request = $triggerParams[0];
            }

            if ($tableSchema->updateValidator) {
                $response = $this->runTableValidators($tableSchema->updateValidator, $request, $id);
                if ($response instanceof JsonResponse) {
                    return $response;
                }
            }

            if (
                RecordConfigService::defaultValidationEnabled()
                && (!RecordConfigService::defaultValidationOnlyWhenMissing() || null === $tableSchema->updateValidator)
            ) {
                $rules = DefaultValidationUtils::buildUpdateRules($tableSchema, $id);

                if ($rules !== []) {
                    $validator = Validator::make(JsonColumnPayload::decodeForValidation($tableSchema, $request->all()), $rules);
                    if ($validator->fails()) {
                        return RecordApiResponseService::errorWrapped('Validation failed', RecordApiJsonResponseEnum::VALIDATION_ERROR->value, $validator->errors()->toArray());
                    }
                }
            }

            // See createRecord() for why the query string is excluded from the payload.
            $payload = $request->except(array_keys($request->query()));
            $payload = $this->payloadWithIfMatch($request, $tableSchema, $payload);

            return $this->withinTransaction(function () use ($request, $table, $id, $payload, $tenantId): JsonResponse {
                $result  = $this->recordService->updateRecord(table: $table, id: $id, payload: $payload, tenantId: $tenantId);
                $updated = $result['updated'];

                if (!$result['exists']) {
                    throw new RecordNotFoundException('Not found');
                }

                $recordData     = $this->fetchRecordData(request: $request, table: $table, id: $id, tenantId: $tenantId);
                $recordResponse = RecordApiResponseService::successWrapped($recordData);

                $tenantColumn = RecordConfigService::tenantColumn();
                $this->recordService->processPostWriteLogic(
                    request: $request,
                    table: $table,
                    operation: 'update',
                    recordContext: [
                        'id'          => $id,
                        'payload'     => $result['payload'],
                        $tenantColumn => $result[$tenantColumn] ?? $tenantId,
                        'updated'     => $updated,
                        'response'    => $recordResponse,
                    ]
                );

                return $recordResponse;
            });
        } catch (RecordNotFoundException $e) {
            return RecordApiResponseService::errorWrapped($e->getMessage(), RecordApiJsonResponseEnum::NOT_FOUND->value);
        } catch (InvalidArgumentException $e) {
            return RecordApiResponseService::errorWrapped($e->getMessage(), RecordApiJsonResponseEnum::VALIDATION_ERROR->value);
        } catch (ValidationException $e) {
            return RecordApiResponseService::errorWrapped('Validation failed', RecordApiJsonResponseEnum::VALIDATION_ERROR->value, $e->errors());
        } catch (VersionConflictException $e) {
            // Show the stored record the way a GET does (casts, JSON columns, computed fields);
            // fall back to the row as stored when it cannot be read.
            $record = $this->fetchRecordData(request: $request, table: $table, id: $id, tenantId: $tenantId);
            $shaped = is_array($record) || is_object($record) ? json_decode((string) json_encode($record), true) : null;

            return is_array($shaped) ? RecordApiResponseService::conflict($e->conflictMessage, $shaped) : $e->getResponse();
        } catch (HttpResponseException $e) {
            return $e->getResponse();
        } catch (Exception $e) {
            return RecordApiResponseService::errorFromException($e, 'An error occurred', RecordApiJsonResponseEnum::SERVER_ERROR->value);
        }
    }

    /**
     * Delete a record by ID.
     *
     * Supports `?force=true` to bypass soft-delete and permanently remove the record.
     */
    public function destroyRecord(Request $request, string $table, string $id): JsonResponse
    {
        if ($request->boolean('force')) {
            return $this->forceDeleteRecord($request, $table, $id);
        }

        try {
            $tableSchema = $this->resolveSchemaOrFail($table);

            if (!$this->isDeleteEndpointEnabled($tableSchema)) {
                return $this->resourceNotAvailableResponse();
            }

            $this->authorizeAction($table, 'delete');
            $this->resolveActualTableName($table);

            [$tenantId, $tenantError] = $this->resolveTenantContext($request, $tableSchema, table: $table);
            if ($tenantError instanceof JsonResponse) {
                return $tenantError;
            }

            $record = $this->recordService->fetchRawRecord($table, $id, $tenantId);

            $triggerParams = $this->recordService->executeGlobalTrigger(
                hook: 'beforeDelete',
                params: [$request, $table, ['id' => $id, RecordConfigService::tenantColumn() => $tenantId, 'record' => $record]]
            );
            if (isset($triggerParams[0]) && $triggerParams[0] instanceof Request) {
                $request = $triggerParams[0];
            }

            $triggerParams = $this->recordService->executeTableTrigger(
                trigger: $tableSchema->beforeDelete ?? null,
                params: [$request, $table, ['id' => $id, RecordConfigService::tenantColumn() => $tenantId, 'record' => $record]]
            );
            if (isset($triggerParams[0]) && $triggerParams[0] instanceof Request) {
                $request = $triggerParams[0];
            }

            if ($tableSchema->deleteValidator) {
                $response = $this->runTableValidators($tableSchema->deleteValidator, $request, $id);
                if ($response instanceof JsonResponse) {
                    return $response;
                }
            }

            return $this->withinTransaction(function () use ($request, $table, $id, $tenantId, $tableSchema, $record): JsonResponse {
                $result   = $this->recordService->deleteRecord(table: $table, id: $id, tenantId: $tenantId);
                $affected = $result['affected'];

                if (0 === $affected) {
                    throw new RecordNotFoundException('Not found');
                }

                $response = RecordApiResponseService::successWrapped(['deleted' => $affected]);

                $this->recordService->processPostWriteLogic(
                    request: $request,
                    table: $table,
                    operation: 'delete',
                    recordContext: [
                        'id'                                => $id,
                        RecordConfigService::tenantColumn() => $tenantId,
                        'affected'                          => $affected,
                        'soft_deleted'                      => $tableSchema->softDeletes,
                        'record'                            => $record,
                        'response'                          => $response,
                    ]
                );

                return $response;
            });
        } catch (RecordNotFoundException $e) {
            return RecordApiResponseService::errorWrapped($e->getMessage(), RecordApiJsonResponseEnum::NOT_FOUND->value);
        } catch (InvalidArgumentException $e) {
            return RecordApiResponseService::errorWrapped($e->getMessage(), RecordApiJsonResponseEnum::VALIDATION_ERROR->value);
        } catch (ValidationException $e) {
            return RecordApiResponseService::errorWrapped('Validation failed', RecordApiJsonResponseEnum::VALIDATION_ERROR->value, $e->errors());
        } catch (HttpResponseException $e) {
            return $e->getResponse();
        } catch (Exception $e) {
            return RecordApiResponseService::errorFromException($e, 'An error occurred', RecordApiJsonResponseEnum::SERVER_ERROR->value);
        }
    }

    /**
     * Restore a soft-deleted record.
     */
    public function restoreRecord(Request $request, string $table, string $id): JsonResponse
    {
        try {
            $tableSchema = SchemaRegistryUtils::getTable($table);
            if (!$tableSchema instanceof RecordTableType || !$tableSchema->softDeletes) {
                return RecordApiResponseService::errorWrapped('Resource not restorable', RecordApiJsonResponseEnum::ERROR->value);
            }

            if (!$this->isUpdateEndpointEnabled($tableSchema)) {
                return $this->resourceNotAvailableResponse();
            }

            $this->authorizeAction($table, 'restore');
            $this->resolveActualTableName($table);

            [$tenantId, $tenantError] = $this->resolveTenantContext($request, $tableSchema, table: $table);
            if ($tenantError instanceof JsonResponse) {
                return $tenantError;
            }

            $record = $this->recordService->fetchRawRecord($table, $id, $tenantId);

            $triggerParams = $this->recordService->executeGlobalTrigger(
                hook: 'beforeRestore',
                params: [$request, $table, ['id' => $id, RecordConfigService::tenantColumn() => $tenantId, 'record' => $record]]
            );
            if (isset($triggerParams[0]) && $triggerParams[0] instanceof Request) {
                $request = $triggerParams[0];
            }

            $triggerParams = $this->recordService->executeTableTrigger(
                trigger: $tableSchema->beforeRestore ?? null,
                params: [$request, $table, ['id' => $id, RecordConfigService::tenantColumn() => $tenantId, 'record' => $record]]
            );
            if (isset($triggerParams[0]) && $triggerParams[0] instanceof Request) {
                $request = $triggerParams[0];
            }

            return $this->withinTransaction(function () use ($request, $table, $id, $tenantId, $record): JsonResponse {
                $result   = $this->recordService->restoreRecord(table: $table, id: $id, tenantId: $tenantId);
                $affected = $result['restored'];

                if (0 === $affected) {
                    throw new RecordNotFoundException('Not found');
                }

                $response = RecordApiResponseService::successWrapped(['restored' => $affected]);

                $this->recordService->processPostWriteLogic(
                    request: $request,
                    table: $table,
                    operation: 'restore',
                    recordContext: [
                        'id'                                => $id,
                        RecordConfigService::tenantColumn() => $tenantId,
                        'restored'                          => $affected,
                        'record'                            => $record,
                        'response'                          => $response,
                    ]
                );

                return $response;
            });
        } catch (RecordNotFoundException $e) {
            return RecordApiResponseService::errorWrapped($e->getMessage(), RecordApiJsonResponseEnum::NOT_FOUND->value);
        } catch (InvalidArgumentException $e) {
            return RecordApiResponseService::errorWrapped($e->getMessage(), RecordApiJsonResponseEnum::VALIDATION_ERROR->value);
        } catch (HttpResponseException $e) {
            return $e->getResponse();
        } catch (Exception $e) {
            return RecordApiResponseService::errorFromException($e, 'An error occurred', RecordApiJsonResponseEnum::SERVER_ERROR->value);
        }
    }

    /**
     * Force delete a record (bypass soft delete).
     */
    public function forceDeleteRecord(Request $request, string $table, string $id): JsonResponse
    {
        try {
            $tableSchema = $this->resolveSchemaOrFail($table);

            if (!$this->isDeleteEndpointEnabled($tableSchema)) {
                return $this->resourceNotAvailableResponse();
            }

            $this->authorizeAction($table, 'force_delete');
            $this->resolveActualTableName($table);

            [$tenantId, $tenantError] = $this->resolveTenantContext($request, $tableSchema, table: $table);
            if ($tenantError instanceof JsonResponse) {
                return $tenantError;
            }

            $record = $this->recordService->fetchRawRecord($table, $id, $tenantId);

            $triggerParams = $this->recordService->executeGlobalTrigger(
                hook: 'beforeDelete',
                params: [$request, $table, ['id' => $id, RecordConfigService::tenantColumn() => $tenantId, 'record' => $record, 'force_delete' => true]]
            );
            if (isset($triggerParams[0]) && $triggerParams[0] instanceof Request) {
                $request = $triggerParams[0];
            }

            $triggerParams = $this->recordService->executeTableTrigger(
                trigger: $tableSchema->beforeDelete ?? null,
                params: [$request, $table, ['id' => $id, RecordConfigService::tenantColumn() => $tenantId, 'record' => $record, 'force_delete' => true]]
            );
            if (isset($triggerParams[0]) && $triggerParams[0] instanceof Request) {
                $request = $triggerParams[0];
            }

            return $this->withinTransaction(function () use ($request, $table, $id, $tenantId, $record): JsonResponse {
                $result  = $this->recordService->forceDeleteRecord($request, $table, $id, $tenantId);
                $deleted = $result['deleted'];

                if (0 === $deleted) {
                    throw new RecordNotFoundException('Not found');
                }

                $response = RecordApiResponseService::successWrapped(['deleted' => $deleted]);

                $this->recordService->processPostWriteLogic(
                    request: $request,
                    table: $table,
                    operation: 'delete',
                    recordContext: [
                        'id'                                => $id,
                        RecordConfigService::tenantColumn() => $tenantId,
                        'deleted'                           => $deleted,
                        'force_deleted'                     => true,
                        'record'                            => $record,
                        'response_data'                     => ['id' => $id],
                        'response'                          => $response,
                    ]
                );

                return $response;
            });
        } catch (RecordNotFoundException $e) {
            return RecordApiResponseService::errorWrapped($e->getMessage(), RecordApiJsonResponseEnum::NOT_FOUND->value);
        } catch (InvalidArgumentException $e) {
            return RecordApiResponseService::errorWrapped($e->getMessage(), RecordApiJsonResponseEnum::VALIDATION_ERROR->value);
        } catch (HttpResponseException $e) {
            return $e->getResponse();
        } catch (Exception $e) {
            return RecordApiResponseService::errorFromException($e, 'An error occurred', RecordApiJsonResponseEnum::SERVER_ERROR->value);
        }
    }

    /**
     * Create or update a record based on matching criteria.
     */
    public function upsertRecord(Request $request, string $table): JsonResponse
    {
        try {
            $tableSchema = $this->resolveSchemaOrFail($table);

            if (!$this->isUpsertEndpointEnabled($tableSchema)) {
                return $this->resourceNotAvailableResponse();
            }

            $this->authorizeAction($table, 'create');
            $this->authorizeAction($table, 'update');
            $this->resolveActualTableName($table);

            [$tenantId, $tenantError] = $this->resolveTenantContext($request, $tableSchema, table: $table);
            if ($tenantError instanceof JsonResponse) {
                return $tenantError;
            }

            $matchOn = $request->query('match_on');
            if (empty($matchOn)) {
                return RecordApiResponseService::errorWrapped('match_on query parameter is required', RecordApiJsonResponseEnum::VALIDATION_ERROR->value);
            }

            $matchOn = explode(',', $matchOn);

            // See createRecord() for why the query string (match_on included) is excluded from the payload.
            $payload = $request->except(array_keys($request->query()));

            foreach ($matchOn as $col) {
                if (!array_key_exists($col, $payload)) {
                    return RecordApiResponseService::errorWrapped('Missing required matching column: ' . $col, RecordApiJsonResponseEnum::VALIDATION_ERROR->value);
                }
            }

            $result = $this->recordService->upsertRecord($request, $table, $payload, $tenantId, $matchOn);

            return RecordApiResponseService::successWrapped($result['data'], $result['meta']);
        } catch (RecordNotFoundException $e) {
            return RecordApiResponseService::errorWrapped($e->getMessage(), RecordApiJsonResponseEnum::NOT_FOUND->value);
        } catch (InvalidArgumentException $e) {
            return RecordApiResponseService::errorWrapped($e->getMessage(), RecordApiJsonResponseEnum::VALIDATION_ERROR->value);
        } catch (ValidationException $e) {
            return RecordApiResponseService::errorWrapped('Validation failed', RecordApiJsonResponseEnum::VALIDATION_ERROR->value, $e->errors());
        } catch (HttpResponseException $e) {
            return $e->getResponse();
        } catch (Exception $e) {
            return RecordApiResponseService::errorFromException($e, 'An error occurred', RecordApiJsonResponseEnum::SERVER_ERROR->value);
        }
    }

    /**
     * Send the record's version as a strong `ETag` (`"3"`) on a table with `versionColumn`,
     * so a client can send it back as `If-Match` on the update.
     *
     * @param array<string, mixed>|object $record
     */
    protected function withVersionETag(JsonResponse $response, mixed $tableSchema, mixed $record): JsonResponse
    {
        $column = $tableSchema->versionColumn ?? null;
        if (!is_string($column) || '' === $column) {
            return $response;
        }

        $version = is_array($record) ? ($record[$column] ?? null) : ($record->{$column} ?? null);
        if (null === $version || !is_scalar($version)) {
            return $response;
        }

        $response->headers->set('ETag', '"' . $version . '"');

        return $response;
    }

    /**
     * `If-Match: "3"` is the header spelling of `expected_version: 3` (a body `expected_version` wins
     * when both are well-formed). `*` and a missing or empty header add no check. Anything else
     * (a weak `W/"3"`, `"abc"`, an unquoted `3`, a list) is a precondition the server cannot honour,
     * so it refuses the write with `412` instead of dropping the check and updating blind.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     * @throws HttpResponseException 412 when the header cannot be used
     */
    protected function payloadWithIfMatch(Request $request, mixed $tableSchema, array $payload): array
    {
        $column = $tableSchema->versionColumn ?? null;
        if (!is_string($column) || '' === $column) {
            return $payload;
        }

        $header = trim((string) $request->header('If-Match', ''));
        if ('' === $header || '*' === $header) {
            return $payload;
        }

        if (1 !== preg_match('/^"(\d+)"$/', $header, $matches)) {
            throw new HttpResponseException(RecordApiResponseService::errorWrapped(
                'If-Match must be one strong ETag of the form "3" (the version you read), or *.',
                RecordApiJsonResponseEnum::PRECONDITION_FAILED->value
            ));
        }

        if (!array_key_exists('expected_version', $payload)) {
            $payload['expected_version'] = (int) $matches[1];
        }

        return $payload;
    }
}
