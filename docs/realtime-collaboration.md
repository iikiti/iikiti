# Real-time collaboration

The block editor supports multi-user editing on the same live page:

- **Separate blocks** (Level 1, always available): each block is a separate
  element; the editor shows per-block selection + presence cursors.
- **Real-time same-block** (Level 2): a shared Yjs document per context
  (`template:{id}` / `object:{id}`) syncs block-tree structure, non-text fields,
  and rich text via **Tiptap + y-prosemirror** (Yjs-native). Multiple cursors
  co-edit the same block.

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

- `RichTextEditor.svelte` lazy-loads Tiptap (`@tiptap/core`, `@tiptap/starter-kit`, `@tiptap/extension-link`, `@tiptap/extension-underline`, `@tiptap/extension-placeholder`, and `@tiptap/extension-collaboration` + `@tiptap/extension-collaboration-cursor` when connected) and sanitizes HTML client-side via `DOMPurify` (`sanitizeHtml.js`).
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
