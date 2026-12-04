---
title: Pun and Rector target the approved PHP 8.3 minimum
author: Sem
date: 2026-12-04
branch: codex/spapi-94-pun
id: l-71695173
scope: repo
status: active
src: agent
touches:
  - composer.json
  - rector.php
  - ".github/workflows/tests.yml"
---

## Decided
SPAPI-94 raises the Laravel API package minimum to PHP 8.3 with the owner's approval. The last stable PHP 8.2 release at the time of the change was 1.2.6. Pun 0.4.7 checks PSR-12 formatting and lint alongside Rector and PHPStan.

## Tried and ruled out
The Laravel preset flagged more files and had internal formatter errors. The PSR-12 preset changed 183 files and their PHP syntax trees matched the originals, including comments.

## Watch out
Keep redundant-cast and empty-array comparison lint rules disabled to match the existing Rector skips. The Passport test stub uses the Laravel namespace and is loaded directly by McpOAuthTest. Exclude it from Composer's optimized classmap.
