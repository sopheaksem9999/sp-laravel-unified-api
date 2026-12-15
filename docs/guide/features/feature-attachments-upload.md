---
title: "Attachment Upload API"
description: "Feature guide for multipart upload, image resize inputs, temp visibility controls, timeout options, and clone-temp flow. Create, Update, Delete, List attachments."
keywords:
  - upload attachment api
  - multipart file upload
  - image resize
  - size_name
  - temp_timeout_minutes
  - temp_timeout_at
  - clone temp endpoint
  - as_temp flag
  - attachment visibility
---

# Attachment Upload

## Endpoint

- `POST /{api_prefix}/{attachment_prefix}/upload`

## Key Inputs

- `file` (required)
- `size_name`, `w`, `h`, `fit` for image resizing
- `visibility` (`private|public|temp_private|temp_public`)
- `as_temp` to force temp visibility
- `temp_timeout_minutes` or `temp_timeout_at`

## Clone Temp Endpoint

- `POST /{api_prefix}/{attachment_prefix}/clone-temp`

Clone creates a new attachment record and copies the source asset into a new path, with optional temp-specific timeout.

## Notes

- Temp timeout resolves in this order: `temp_timeout_at` -> `temp_timeout_minutes` -> `attachments.temp_lifetime` fallback.
- `temp_timeout_at` and `temp_timeout_minutes` are both capped by `attachments.max_temp_timeout_minutes`.
- Disk mapping is visibility-driven (`public`/`temp_public` on public disk; others on local disk).

## Trash (soft deletes)

Soft deletes are detected per table, with no config flag. When `sp_attachments` (or `sp_attachment_folders`) has a `deleted_at` column, the table is treated as soft-deleting; a table without the column behaves exactly as before (hard delete, file removed).

With `deleted_at` present:

- Trashed rows are hidden from every active read: the generic list and show routes, `folders` and `folders/{id}`, record-linked lists (`record/{table}/{record_id}` drops a link whose attachment is trashed), `{id}/view`, `{id}/download`, `{id}/preview` (404), and the MCP attachment list, get and read tools. Linking a trashed attachment to a record answers 404.
- `DELETE` only trashes the row and keeps the stored file, so `POST /{table}/{id}/restore` brings the attachment back intact. The file is removed only on a permanent delete (`DELETE ...?force=true`).
- Internal permanent removals leave no tombstone: `sp-api:clean-temp-attachments` deletes expired temp rows for good, and `replace_old` force-deletes the attachments (and files) it replaces.
- Use `with_trashed=true` or `only_trashed=true` on the generic list for a trash view.
- Links (`sp_attachment_links`) have no trash column; a link is hidden because its attachment is.
