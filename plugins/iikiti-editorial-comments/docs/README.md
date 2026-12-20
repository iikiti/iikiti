# Inline Editorial Annotations & Review Threads (`iikiti-editorial-comments`)

`iikiti-editorial-comments` adds private, block-anchored review threads (`@mentions`, replies, resolve/reopen states, real-time co-editor refresh, configurable pre-publish gating, and `WorkflowTaskSynchronizer` integration during `in_review`).

It is strictly separate from public `iikiti-comments`: editorial review threads are never rendered on public routes, `/api/public/*`, or shareable `/_preview/*` links, and all three plugin tables are excluded from Site Transfer (`TableExportPolicy::EXCLUDED`).

---

## Configuration (Per Site)

Navigate to **Admin → Editorial comments** (`/editorial-comments`, `ROLE_SITE_MANAGER`) or call:

- `GET /api/admin/plugins/iikiti-editorial-comments/settings`
- `PUT /api/admin/plugins/iikiti-editorial-comments/settings`

| Setting | Default | Description |
| --- | --- | --- |
| `unresolvedPublishPolicy` | `warn` | `off` (ignore), `warn` (editor confirmation modal), or `block` (enforced server-side via `PrePublishCheckInterface` on `approve`, `publish_now`, `schedule`, and `reschedule`; skips cron-time `publish_scheduled`). |
| `notifyMentionsEmail` | `true` | Send mention/reply notifications via `EmailSenderInterface` (`editorial_comments.mention`, `editorial_comments.reply`). |
| `syncReviewTasks` | `true` | Create idempotent supplemental tasks in the Workflow Task Inbox for `@mentioned` users during `in_review`, completing/cancelling them on thread resolve or workflow exit. |
| `autoResolveOnPublish` | `false` | Automatically resolve remaining open threads when content is published. |

---

## Editor Workflow

- **Comments button** in the top editor toolbar (works in read-only mode under exclusive editing locks).
- **Block badges** in the top-left of any block with open threads; click to filter the sidebar panel to that block.
- **Right-click context menu** → **Add review comment** to anchor a new thread directly to a block.
- **`@mention` autocomplete** queries only users registered to the current site (or global admins) and returns strictly `{ id, username, displayName }`.
- **Deep links** such as `?panel=editorial-comments&thread=<id>&block=<id>` open directly to the panel and highlight the referenced thread/block.
- **Co-editor updates** use the lightweight Yjs `meta.signals` channel (`ORIGIN_META`) when WebSocket collaboration is active, with automatic panel-open/focus refresh and 15-second visibility-aware polling fallback when disconnected or in `exclusive` mode.

---

## REST API

All routes require authentication, active site context, and `#[RequiresPlugin('iikiti-editorial-comments')]`:

- `GET /api/editor/editorial-comments/{contextType}/{contextId}` (`?status=open|resolved|all&blockId=&locale=`)
- `POST /api/editor/editorial-comments/{contextType}/{contextId}/threads`
- `POST /api/editor/editorial-comments/threads/{threadId}/replies`
- `PATCH /api/editor/editorial-comments/comments/{commentId}`
- `DELETE /api/editor/editorial-comments/comments/{commentId}`
- `POST /api/editor/editorial-comments/threads/{threadId}/resolve`
- `POST /api/editor/editorial-comments/threads/{threadId}/reopen`
- `GET /api/editor/editorial-comments/mentionable-users` (`?q=`)
