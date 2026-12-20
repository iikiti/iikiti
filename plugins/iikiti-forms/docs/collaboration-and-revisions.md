# Forms Collaboration, Concurrency, Revisions & Auditing (`iikiti-forms`)

`FormDefinition` supports full multi-user editing parity with Pages, Templates, and Reusable Blocks:

- **3-Tier Editing Mode:** Application → Site → Form override (`inherit` | `collaborative` | `exclusive`), supporting Yjs CRDT real-time sync (`yjsForm.ts` + `tools/collab-server/server.mjs`) and exclusive locks (`editor_locks` with takeover).
- **Optimistic Concurrency:** `GET /api/admin/plugins/iikiti-forms/forms/{id}` returns an `ETag` (`W/"form-{id}-v{version}-e{epoch}"`). `PUT` updates and revision restores require `If-Match` (`428 Precondition Required` if omitted, `409 version_conflict` if stale) and exclusive-lock headers (`423 Locked`) when in `exclusive` mode.
- **Append-Only Revisions:** `form_revisions` + `form_revision_heads` with PostgreSQL immutability triggers record `create`, `save`, coalesced `autosave`, `checkpoint`, `restore`, and `import` snapshots. Restoring a revision bumps `content_epoch` and posts a `contentReplaced` notice so open editors reload instead of merging stale Yjs state.
- **Auditing:** All form, confirmation, delivery, transfer, revision, and lock-takeover events are recorded via `AuditRecorder` with explicit `siteId` and structured `details`.

## Endpoints

- `GET/PUT /api/admin/plugins/iikiti-forms/forms/{id}`
- `PUT /api/admin/plugins/iikiti-forms/forms/{id}/editing-mode`
- `POST /api/admin/plugins/iikiti-forms/forms/{id}/room` (+ `/heartbeat`, `/takeover`, `/leave`)
- `GET /api/admin/plugins/iikiti-forms/forms/{formId}/revisions` (+ `/{number}`, `/diff`, `POST /checkpoints`, `POST /{number}/restore`)
- CLI pruning: `php bin/console iikiti:forms:prune --prune-autosaves-days=90`
