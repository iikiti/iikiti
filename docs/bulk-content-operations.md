# Bulk Content Operations

Transactional, permission-checked bulk operations for **Pages** (`page`) and **Custom Content Entries** (`customcontententry`).

## Endpoint

`POST /api/admin/content/bulk` (`IS_AUTHENTICATED_FULLY`)

```json
{
  "action": "publish",
  "items": [
    { "objectType": "page", "objectId": 12 },
    { "objectType": "customcontententry", "objectId": 45 }
  ],
  "params": {},
  "atomic": true,
  "dryRun": false
}
```

### Supported Actions (`BulkContentAction`)

| Action | Required Permission | Parameters |
|---|---|---|
| `publish` | `publish` | — (invokes `publish_now` transition) |
| `unpublish` | `publish` | — (invokes `unpublish` transition) |
| `archive` | `publish` | — (invokes `archive` or `archive_draft`) |
| `transition` | `publish` or `write` (per transition) | `transition` (string), optional `payload` |
| `assign_terms` | `write` | `mode` (`add` \| `remove` \| `replace`), `termIds` (`int[]`) |
| `set_author` | `write` | `authorId` (`int`, must belong to active site or hold global role) |
| `set_locale` | `write` | `locale` (BCP 47), optional `supportedContentLocales` |
| `create_translation_jobs` | `write` | `targetLocales` (`string[]`), optional `sourceLocale`, `providerKey` |

## Transaction & Side-Effect Semantics

- **Pre-flight validation (`dryRun: true`)**: Validates all items, permissions, site scoping, and enabled workflow transitions without mutating the database.
- **Atomic mode (default, `atomic: true`)**: Wraps all updates and the batch summary audit entry in a single Doctrine transaction. Any failure rolls back all DB changes and per-item audit entries.
- **Partial mode (`atomic: false`)**: Executes each valid item in its own transaction, resetting the EntityManager and reloading the actor if a database error closes the manager.
- **Post-commit side effects (`BulkOperationContext`)**: Cache invalidations (`CacheInvalidationSubscriber`), search index updates (`SearchIndexListener`), and Messenger dispatches (`TranslationJobCreatedMessage`) are buffered during the transaction and flushed once after commit (or discarded on rollback with an idempotent cache generation bump).
- **Audit logging**: Records one batch summary entry under action `bulk_content_operation` via `AuditRecorder` (with item list capped at 25 entries).

## Translation Jobs

- `TranslationJob` (`DbObject` STI, discriminator `translationjob`) stores site-scoped translation requests (`site_id` copied from the source object).
- Creation is idempotent on open (`pending` / `in_progress`) jobs for `(siteId, objectType, objectId, targetLocale)`.
- Dispatches `TranslationJobCreatedMessage` to the `batch_processing` Messenger transport after commit.
- Plugins implement `iikiti\CMS\Content\Translation\TranslationJobProviderInterface` (autoconfigured tag `iikiti.translation_job_provider`).
- Admin endpoints: `GET /api/admin/translation-jobs` and `POST /api/admin/translation-jobs/{id}/cancel`.
