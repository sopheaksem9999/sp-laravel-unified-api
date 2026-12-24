---
title: "Never pass agent-typed text into the record filter language, and replace folder files only from a list taken before storing"
author: Sem
date: 2026-12-24
branch: feat/spapi-181-mcp-attachment-folders
id: l-be0f7231
scope: repo
status: active
src: agent
touches:
  - src/Mcp/Attachments/AttachmentUploadTool.php
---

## Decided
The MCP folder tools compare folder name and parent in code, not through a query filter. A folder replace_old requires the folder to exist and deletes only same-named files listed before the new file is stored.

## Tried and ruled out
- Filtering by `eq.<user text>`: the filter language reads `(a,b)` as a list and quotes as syntax, so a name matched other folders and a folder id could delete files in several folders.
- Removing every other same-named file after storing: two parallel uploads can delete each other and leave none.
- Keeping only older files by timestamp with an id tie-break: timestamps are per second and ids random, so two quick sequential uploads could keep both.

## Watch out
Record list queries return 25 rows by default; page through when every row matters (link cleanup left orphans).

In the code: src/Mcp/Attachments/AttachmentUploadTool.php, AttachmentToolSupport::allRecords; the Go and Rust ports mirror this.
