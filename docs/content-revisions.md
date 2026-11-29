# Content Revision History, Diff, Restore & Search/Replace

iikiti records an append-only, timestamped history of editable content (`template` block trees + settings, `object` dynamic block trees + settings, `site_home` settings, and plugin-registered targets) in `content_revisions`. Older revisions are never mutated; restoring a revision or running Search & Replace always creates a **new** revision.

## Concepts & Capture Rules

- **Snapshots:** Every revision stores a full snapshot (`blocks` + `settings`, `content_hash` SHA-256, `kind`, `state`, `author_id`, `author_label`, `change_note`, `metadata`, `created_date`).
- **Revision kinds:** `autosave`, `checkpoint`, `publish`, `settings_publish`, `restore`, `replace`, `import`.
- **Coalesced autosaves:** Before a draft save overwrites an uncaptured non-empty draft, `RevisionRecorder` snapshots the *pre-save* draft as `autosave` only when the author changes or the target's latest revision (or `draft_last_saved_at`) is older than `CONTENT_REVISIONS_AUTOSAVE_WINDOW` (default `600` seconds).
- **Mandatory captures:** Publish, settings publish, restore, Search & Replace, and explicit checkpoints always capture any uncaptured draft first and then record their own revision.
- **Deduplication:** Identical consecutive snapshots for the same `state` are skipped, except noted checkpoints which are always recorded.
- **Immutability triggers:** PostgreSQL `BEFORE INSERT/UPDATE/DELETE` triggers enforce that:
  - `site_id` matches `object_identity.site_id` on insert;
  - `UPDATE` is rejected except for author redaction (`author_id`/`author_label` → `NULL`) or site relocation matching `object_identity.site_id`;
  - `DELETE` is rejected except for `kind = 'autosave'` pruning, target-deletion cascade, or row movement during site relocation.

## Partitioning & Relocation

`content_revisions` uses the same `LIST (site_id)` → `RANGE (created_date)` quarterly partitioning layout as `objects`:

- Pre-create current + 3 upcoming quarters for both `objects` and `content_revisions` with:
  ```sh
  php bin/console iikiti:objects:ensure-partitions
  ```
- Partition DDL (`SitePartitionManager::ensurePartition()`) runs outside `ContentTargetLock`'s transaction so table locks autocommit immediately.
- Revision numbers are allocated atomically per target via `content_revision_heads` (`INSERT … ON CONFLICT DO UPDATE`).
- **Moving content between sites:** `RevisionSiteRelocationListener` detects `site` changes on `DbObject` and relocates revisions to the new site's partitions in the same transaction. Planned moves should call `RevisionSiteRelocator::prepare($target, $newSiteId)` before opening a transaction.
- **Site removal:** Removing a `DbObject` cascades through `object_identity` across all quarter partitions. Dropping an empty `content_revisions_site_<id>` partition afterward is an optional manual cleanup step.

## Workflows (Editor & Admin UI)

- **Editor History panel:** Click the **History** button in the editor toolbar to inspect the timeline, save a noted checkpoint, compare any two revisions (or revision vs current draft) with structured + word-level diffing and sandboxed side-by-side HTML previews, or restore with scope (`both`, `blocks`, `settings`) and optional immediate publish.
- **Collaboration safety:** Restore and Search & Replace increment `content_epoch` on the target, moving the collaboration channel to `room/{type}:{id}:{epoch}` and posting a `contentReplaced` notice so open collaborators see a **Reload latest draft** banner instead of overwriting the restored content.
- **Admin SPA:**
  - **Revisions (`/content/revisions`)**: Pick a `template`, `object`, or `site_home` target to browse, diff, preview, and restore revisions.
  - **Search & Replace (`/content/search-replace`)**: Run a required dry-run preview (site-wide or single target, literal with case/whole-word options or bounded opt-in regex, optional locale filter), select individual matches or all, and apply (creating `replace` revisions; runs > 25 targets execute asynchronously via the Batch system).

## API Reference (`/api/content/*`)

All endpoints require `X-AUTH-TOKEN` (`IS_AUTHENTICATED_FULLY`) and enforce per-target permissions + site scoping (cross-site targets return `404`; global `site_id = 0` templates remain accessible). All routes are automatically exposed in the MCP catalog (`iikiti.api_list` / `iikiti.api_describe` / `iikiti.api_request`).

| Method & Path | Purpose |
|---|---|
| `GET /api/content/revisions/{type}/{id}` | Cursor-paginated metadata list (`kind`, `state`, `before`, `limit`) |
| `GET /api/content/revisions/{type}/{id}/{number}` | Full revision snapshot |
| `GET /api/content/revisions/{type}/{id}/diff?from=&to=` | Structured diff (`from`/`to` accept number, `draft`, `published`) |
| `GET /api/content/revisions/{type}/{id}/{number}/preview` | JSON `{ "html": "..." }` for sandboxed iframe rendering |
| `POST /api/content/revisions/{type}/{id}/checkpoints` | Create a checkpoint (`{ "note": "..." }`) |
| `POST /api/content/revisions/{type}/{id}/{number}/restore` | Restore (`{ "scope", "note", "publish", "ifMatch" }`) |
| `POST /api/content/search-replace/preview` | Rate-limited dry-run preview |
| `POST /api/content/search-replace/apply` | Rate-limited apply (`selection`, `replacement`, `note`, `publish`) |
| `GET /api/content/search-replace/{runId}` | Run status / batch link |

## CLI Reference

```sh
php bin/console iikiti:content:revisions:list template 1 --as-user=1
php bin/console iikiti:content:revisions:show template 1 3 --as-user=1 --json
php bin/console iikiti:content:revisions:diff template 1 2 draft --as-user=1
php bin/console iikiti:content:revisions:restore template 1 2 --as-user=1 --scope=both --note="Rollback" --publish
php bin/console iikiti:content:search-replace --site=1 --search="Old" --replace="New" --as-user=1 --apply
php bin/console iikiti:content:revisions:prune --older-than=90d --dry-run
```

## Configuration & Retention

- `CONTENT_REVISIONS_AUTOSAVE_WINDOW` (default `600` seconds): minimum interval between coalesced autosave snapshots for the same author.
- `CONTENT_REVISIONS_AUTOSAVE_RETENTION_DAYS` (default `null` / disabled): default age for `iikiti:content:revisions:prune`. Publish, restore, replace, and checkpoint revisions are retained indefinitely.
- Scheduled pruning is available via the `content_revision_prune` `ScheduledTaskProvider`.

## Plugin Extension (`RevisionTargetProviderInterface`)

Plugins can version custom `DbObject` targets by implementing `iikiti\CMS\Content\Revision\Target\RevisionTargetProviderInterface` (autoconfigured via `#[AutoconfigureTag('iikiti.cms.revision_target')]`). All `SaveWorkflowInterface` implementations are automatically wrapped by `RecordingSaveWorkflow` inside `SaveWorkflowRegistry`.
