---
title: "Attachment Linking API "
description: "Feature guide for linking and unlinking attachments to records using collection groups and replace-old behavior. Create, Update, Delete, List attachment links."
keywords:
  - link attachment to record
  - unlink attachment
  - collection_name
  - replace_old
  - polymorphic attachment relation
  - sp_attachment_links table
  - record_type record_id
---

# Attachment Linking

## Endpoints

- `GET /{api_prefix}/{attachment_prefix}/record/{table}/{record_id}`
- `POST /{api_prefix}/{attachment_prefix}/record/{table}/{record_id}`
- `DELETE /{api_prefix}/{attachment_prefix}/record/{table}/{record_id}/{attachment_id}`

`GET` needs the `view:attachment` permission, the same as listing attachments. A caller without it gets `403 Forbidden` (`401` when unauthenticated). The `record_authorizer` check still applies on top of it.

The file-serving functions `GET .../{id}/view` and `GET .../{id}/download` need `view:attachment` too (`403 Forbidden` without it, before any lookup or file read). `GET .../{id}/preview` is not affected: it stays public and is protected by its signed URL.

The upload functions need `create:attachment`: `upload`, `clone-temp`, `create-upload-url`, `complete-upload` and the four multipart functions (`create-multipart-upload`, `sign-multipart-part`, `complete-multipart-upload`, `abort-multipart-upload`). When `replace_old=true` is sent, `delete:attachment` is needed as well. A caller without the permission gets `403 Forbidden` (`401` when unauthenticated) before any validation, query or storage call.

Direct upload applies the same type block as the `upload` action (`attachments.blocked_extensions`, `attachments.allowed_extensions` and the executable and script types, with the declared type normalised): `create-upload-url` and `create-multipart-upload` refuse a blocked filename extension or content type with `422 File type not allowed for upload` before anything is presigned. `complete-upload` and `complete-multipart-upload` check the stored object's key extension and what its bytes sniff as; a blocked object is deleted from storage, no attachment row is created and the same `422` is returned. The MCP attachment tools use the same check.

The display `filename` sent to the complete functions is checked as well. Known limits: the stored object is checked in place, and the presigned PUT URL stays valid until `attachments.direct_upload.presign_ttl_seconds`, so a client can overwrite the object after the check (the MCP tools copy to a fresh key to avoid this; HTTP does not yet). If the stored object's bytes cannot be read, the content sniff is skipped and only the extensions are checked.

Folder and link functions follow the generic `sp_attachment_folders` and `sp_attachment_links` endpoints (permission names use the `attachment` resource): `GET .../folders` needs `view:attachment`, `POST .../folders` and `POST .../record/{table}/{record_id}` need `create:attachment`, `PUT/PATCH .../folders/{id}` needs `update:attachment`, and `DELETE .../folders/{id}` and `DELETE .../record/{table}/{record_id}/{attachment_id}` need `delete:attachment`. The `record_authorizer` still applies to link and unlink on top of the permission.

## Link Model

Links are stored in `sp_attachment_links` using:

- `attachment_id`
- `record_id`
- `record_type`
- `collection_name`

## Behavior

- `collection_name` defaults to `default`.
- Upload and clone flows can auto-link when `record_id` and `record_type` are provided.
- `replace_old=true` removes older links in the same collection. Old attachment files/rows are deleted only when no other link still references that attachment.

## Optional Target Record Checks

By default, linking keeps legacy behavior and does not validate the target record. To make attachment links stricter:

- `attachments.access.validate_record_exists=true` checks that the target record exists when the table is registered.
- `attachments.access.record_authorizer` may be set to a callable to enforce application-specific read/link/unlink rules for the target record.

## Example: Upload Multiple Files and Link to an Invoice

This shows two common patterns for attaching multiple files to a record like an invoice.

### Option A: Upload First, Then Link (Recommended)

1) Upload each file (multipart):

```bash
curl -X POST "http://your-api.test/{api_prefix}/{attachment_prefix}/upload" \
  -H "Authorization: Bearer <TOKEN>" \
  -F "file=@/path/to/a.png" \
  -F "visibility=private"
```

```bash
curl -X POST "http://your-api.test/{api_prefix}/{attachment_prefix}/upload" \
  -H "Authorization: Bearer <TOKEN>" \
  -F "file=@/path/to/b.pdf" \
  -F "visibility=private"
```

Each upload returns an attachment `id`. Collect them (example):

- `a_id`
- `b_id`

2) Link them to an invoice (example invoice ID: `INV-1001`):

```bash
curl -X POST "http://your-api.test/{api_prefix}/{attachment_prefix}/record/invoices/INV-1001" \
  -H "Authorization: Bearer <TOKEN>" \
  -H "Content-Type: application/json" \
  -d '{
    "attachment_ids": ["a_id", "b_id"],
    "collection_name": "invoice_files"
  }'
```

`attachment_ids` links many attachments in one call and is idempotent per id (an existing link is returned, not duplicated); the response `data` is the list of links. If any id does not exist the call answers `404` (`Attachment not found`) and links none. The single-id body `{"attachment_id": "a_id"}` is still accepted and answers with one link.

### Option B: Upload and Auto-Link Per File

Upload each file and include `record_type`, `record_id`, and optionally `collection_name`:

```bash
curl -X POST "http://your-api.test/{api_prefix}/{attachment_prefix}/upload" \
  -H "Authorization: Bearer <TOKEN>" \
  -F "file=@/path/to/a.png" \
  -F "visibility=private" \
  -F "record_type=invoices" \
  -F "record_id=INV-1001" \
  -F "collection_name=invoice_files"
```
