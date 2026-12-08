# Unified Core & Plugin Settings Platform

iikiti provides a unified, concurrency-safe settings and preferences platform (`src/Settings/`) covering **Application** settings, **Site** settings, **User** preferences, and **all plugin settings**.

## Key Capabilities

- **3-Tier Editing Modes:** Real-time Yjs CRDT collaboration (`collaborative`) or atomic single-user exclusive locks (`exclusive` via `editor_locks` with monotonic fencing tokens and takeover), resolved via `EditingModeResolver::resolveForOverride()`.
- **Optimistic Concurrency & Row Locking:** Every write serializes on `settings_state_meta (scope, target_id, namespace) FOR UPDATE` (and `object_identity FOR UPDATE` for `DbObject`-backed settings so sibling namespaces on the same `Site`/`Application`/`User` never clobber each other), enforcing `If-Match` ETag (`428 Precondition Required` / `409 version_conflict`) and `epoch` (`409 stale_epoch`).
- **Append-Only Revisions & Rollback:** `settings_revisions` + `settings_revision_heads` record immutable snapshots (guarded by PostgreSQL `BEFORE UPDATE OR DELETE` triggers) with structured diffing, noted checkpoints, coalesced autosaves, and one-click rollback that bumps `content_epoch` and notifies open collaborators.
- **Secret Protection (`SettingsSecretFilter`):** Fields marked `sensitive: true` or `type: 'secret'` are never stored in `settings_revisions`, diffs, audit logs, or Yjs payloads, and live secrets are preserved untouched on revision rollback unless explicitly rotated.
- **Standardized Plugin Schema Declaration:** Plugins declare settings via `SettingsSchemaProviderInterface` (`#[AutoconfigureTag('iikiti.cms.settings_schema')]`) or a static `"settings"` block in `plugin.json` — automatically gaining typed validation, secret masking, revisions, concurrency, auditing, and the auto-generated `SettingsCenter.svelte` UI.

## REST API (`/api/admin/settings`)

- `GET /api/admin/settings/schemas?scope={application|site|user}`
- `GET /api/admin/settings/{scope}/{targetId}/{namespace}` (returns `ETag`)
- `PUT /api/admin/settings/{scope}/{targetId}/{namespace}` (`If-Match`, optional `X-Editor-Lock-Token` + `X-Editor-Tab-Id`)
- `PUT /api/admin/settings/{scope}/{targetId}/{namespace}/editing-mode`
- `POST /api/admin/settings/{scope}/{targetId}/{namespace}/room` (+ `/heartbeat`, `/takeover`, `/leave`)
- `GET /api/admin/settings/{scope}/{targetId}/{namespace}/revisions` (+ `/{number}`, `/diff`, `POST /checkpoints`, `POST /{number}/restore`)
