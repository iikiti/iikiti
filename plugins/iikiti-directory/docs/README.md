# iikiti-directory — Form-to-Content Submissions & Faceted Directory Builder

## Overview

`iikiti-directory` bridges **`iikiti-forms`**, **Core Custom Content Types (`CustomContentEntry`)**, **Taxonomies (`TaxonomyService`)**, **Editorial Workflows**, **`iikiti-spam-akismet`**, and **`iikiti-malware-scan`** to provide:

- **Unmistakable `content_intake` mode** on `FormDefinition` (distinct from `standard` inbox-only submissions), enforced at DB, API (`409 Conflict` on legacy `/api/forms/public/{slug}/bootstrap` and `/submit`), and UI layers.
- **Declarative mapping** (`DirectorySubmissionProfile`) of form fields, taxonomy terms, malware-scanned media uploads (`UploadedDigitalAsset`), and geo coordinates into draft `CustomContentEntry` records routed to Editorial Review (`in_review`).
- **Signed owner-edit tokens** (`dir_edit1.<tokenId>.<exp>.<sig>`) and authenticated member self-service with configurable `edit_policy`:
  - `remoderate` (default): Stages edits on published/approved entries in `directory_submission_links.pending_edit_payload` without mutating live `ObjectProperty` rows until moderator approval.
  - `live_update`: Applies updates immediately, refreshes `directory_entry_index`, and invalidates edge cache tags.
  - `draft_only`: Locks published/archived entries against owner edits (`403`).
- **Composable, edge-cache-safe directory blocks**: `directory_facets`, `directory_table`, `directory_grid`, `directory_map` (pluggable `DirectoryMapProviderInterface` SPI with consent-gated `OsmLeafletMapProvider` default), and `directory_submission_form`.

## Setup & Configuration

1. Enable plugin `iikiti-directory` for the target site.
2. Run database migrations: `php bin/console doctrine:migrations:migrate` (and `composer test:db:migrate` for `root_test`).
3. Optional encryption keyring for storing submitter emails (hash-only fallback when unset):
   - `IIKITI_DIRECTORY_ENCRYPTION_KEYS` (JSON map of key ID to base64 32-byte key)
   - `IIKITI_DIRECTORY_ENCRYPTION_ACTIVE_KEY_ID`
4. Optional token signing secret rotation (defaults to `%kernel.secret%`):
   - `IIKITI_DIRECTORY_TOKEN_SIGNING_SECRET` (comma-separated secrets; first signs, all verify)
5. Rebuild the denormalized index anytime with:
   ```bash
   php bin/console iikiti:directory:reindex [--site=<id>] [--directory=<slug>]
   ```

## Visual Pipelines

- **Triggers** (no raw tokens emitted):
  - `directory.submission_created`
  - `directory.entry_owner_updated`
  - `directory.entry_published`
- **Actions**:
  - `directory.revoke_owner_edit_tokens`
  - `directory.reindex_entry`
