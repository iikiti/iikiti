# Real-time collaboration & Editing Modes

The block editor supports two configurable editing modes across a 3-tier hierarchy (**Application default → Site override → Template/Page/ReusableBlock override**):

- **Collaborative (`collaborative`, default):** multiple users can edit the same template, page, or reusable block simultaneously in real time:
  - **Normalized Yjs block-tree CRDT** (`assets/svelte/editor/yjsTree.js`): syncs regions (`Y.Array<string>`), blocks (`Y.Map` with per-field `content`/`style`/`element`/`bindings` nested `Y.Map`s and `children` `Y.Array<string>`), and metadata (`draftVersion`, `settingsVersion`, `lastSavedHash`) over the Yjs WebSocket relay. Concurrent edits to sibling fields or different blocks merge without clobbering, and projection guards prevent cycles, duplicate bootstrap blocks, and `RootContainerRule` violations.
  - **Same-block rich text:** Tiptap + `y-tiptap` (`Y.XmlFragment`) with atomic `seededFragments` initialization guard so simultaneous openers never duplicate initial HTML.
  - **Per-user undo/redo:** `Y.UndoManager` scoped strictly to local-origin transactions (`ORIGIN_LOCAL`), disjoint from Tiptap's rich-text undo stack, so one user's Undo never reverts another collaborator's edits.
  - **Per-block selection presence:** active block selections are broadcast via Yjs awareness and rendered as colored peer outlines and name badges in `BlockView.svelte`.
- **Single-User Lock (`exclusive`):** only one user/tab may edit a target at a time:
  - Backed by the atomic PostgreSQL `editor_locks` table (`EditorLockManager` + canonical `EditorLockKey::for()`, normalizing `page => object` and aligning `contentLocale`) with a 45s heartbeat-renewed TTL and monotonic `fencing_token`.
  - Additional users (or a second tab of the same user) open in **read-only mode** with a lock banner showing the current holder. Authorized users (same user in another tab, global admins, or users with `publish` permission on the target via `EditorLockAccessPolicy`) can click **Take over lock** (`POST /api/editor/room/{contextType}/{contextId}/takeover`), which increments the fencing token, audits the takeover, and transitions the previous holder to read-only on their next heartbeat or write attempt.
  - All write endpoints (`POST /api/editor/save`, `/publish`, `/settings/save`, `/settings/publish`) enforce `X-Editor-Lock-Token` + `X-Editor-Tab-Id` in `exclusive` mode and return **HTTP `423 Locked`** if the lock is missing, expired, or stolen.
  - Best-effort release occurs on unmount/`pagehide` via `POST /api/editor/room/{contextType}/{contextId}/leave`.

## Configuration API

- `GET/PUT /api/admin/applications/{applicationId}/editor-mode` (`collaborative` | `exclusive`, global admin)
- `GET/PUT /api/site/{siteId}/editor-mode` (`inherit` | `collaborative` | `exclusive`, site admin / `Site:write`)
- `GET/PUT /api/admin/editor-mode/{contextType}/{contextId}` (`inherit` | `collaborative` | `exclusive`, target write permission)
- Also configurable in the Block Editor's **Template/Page Settings → Advanced → Editing mode** (`EditingModeSettingsHandler`, persisted after validation and `If-Match` version checks pass).

## Transport

- **In scope:** a WebSocket relay — a small Yjs WebSocket Node sidecar
  (`bun run collab:serve` / `tools/collab-server/server.mjs`). The Symfony side *admits* editors via
  `POST /api/editor/room/{contextType}/{contextId}` (authenticating via session + MFA or `X-AUTH-TOKEN` header — never query parameters — checking permissions and `content_epoch`, and issuing a 60s single-use HKDF-SHA256 `jti` ticket via `CollabTicketSigner`).
- The client connects with `Sec-WebSocket-Protocol: iikiti-ticket.<ticket>`, and the sidecar verifies the HKDF signature and enforces single-use `jti` replay protection, max frame size (256 KiB), and room/connection limits.
- **CSP:** When `COLLAB_WS_URL` is configured, `CollabCspDirectiveContributor` automatically adds its `ws://`/`wss://` origin to `connect-src`.
- **Presence/fallback:** When `COLLAB_WS_URL` is unset, `collab.js` falls back to `POST /api/editor/room/{contextType}/{contextId}/heartbeat` polling backed by `PresenceStore` (`cache.database`).
- **Plugin transports:** Redis / Mercure WebSocket are **plugin territory** via
  `CollaborationTransportInterface` (tagged `iikiti.cms.collaboration_transport`).

## Rich Text Sanitization

- `RichTextEditor.svelte` lazy-loads Tiptap (`@tiptap/core`, `@tiptap/starter-kit`, `@tiptap/extension-placeholder`, and `@tiptap/extension-collaboration` + `@tiptap/y-tiptap` `yCursorPlugin` when connected and synced) and sanitizes HTML client-side via `DOMPurify` (`sanitizeHtml.js`).
- `RichTextSanitizer` and `BlockTreeSanitizer` enforce the matching strict HTML5 allowlist on every server-side draft save, reusable-block save, live fragment preview, and Twig render (`|iikiti_sanitize_richtext`).

## Persistence

- Autosave snapshots the Yjs doc → JSON block tree → `POST /api/editor/save`
  (ETag concurrency). `Publish` → `POST /api/editor/publish` (draft → published).
- The server is the durable source of truth between autosaves; clients converge
  via Yjs between saves.

## Deploy

- Set `COLLAB_WS_URL=wss://collab.example.com` (and optionally `COLLAB_TICKET_SECRET`, defaulting to `APP_SECRET` via HKDF).
- Run the relay sidecar: `bun run collab:serve` (default `127.0.0.1:4444`, configurable via `COLLAB_HOST` / `COLLAB_PORT`).

## Epoch Rooms & Restore/Replace Notices

Collaboration rooms are versioned by site, context, `content_epoch`, and optional locale (`room/{siteId}:{type}:{id}:{epoch}[:{locale}]` via `RoomChannel::for()`). Restoring a revision or applying Search & Replace increments `content_epoch` and writes a `contentReplaced` notice in `PresenceStore`. `POST /api/editor/room/{type}/{id}` (and `/heartbeat`) checks the client's epoch and returns `409 stale_epoch` when outdated so the editor prompts **Reload latest draft** instead of merging a stale Yjs document back over the restored content.
