# Editorial Calendar & Planning Board

The Editorial Calendar & Planning Board extends the **Editorial Publishing** screen (`assets/svelte/admin/routes/EditorialPublishing.svelte`) with visual scheduling and workflow-stage management over existing publishing and workflow APIs.

## Views

- **Scheduled queue**: Tabular view of active and scheduled items with bulk reschedule/cancel.
- **Calendar** (`Month`, `Week`, `Agenda`): Visual calendar rendering both `publishAt` and `unpublishAt` timestamps as distinct events.
  - Drag an event onto a different day cell to reschedule (`POST /api/content/publishing/{type}/{id}/schedule`), preserving the original local time of day.
  - Every event also includes a keyboard-accessible **Reschedule…** button that opens the reschedule modal.
- **Planning board**: Five-column Kanban board grouped by `In Review`, `Approved`, `Scheduled`, `Pending Unpublish`, and `Halted`.
  - Dragging a card between columns verifies enabled transitions via `GET /api/content/publishing/{type}/{id}` and invokes `POST /api/content/publishing/{type}/{id}/transitions/{transition}` (or opens the reschedule modal when moving into `Scheduled`).

## Filters

Shared across Queue, Calendar, and Board views:
- `siteId` — site selector (site-scoped isolation enforced server-side)
- `objectType` — `page`, `customcontententry`, `digital_asset`, `template`, `shell`, `lexeme`, `site_home`
- `contentType` — custom content type slug
- `locale` — BCP 47 locale tag (matches objects whose `locale_settings` default or supported content locales include the tag)
- `releaseId` — Coordinated Content Release bundle (strictly site-scoped; cross-site release IDs return no items)
- `from` / `to` — ISO-8601 date range (capped at 100 days via `ScheduledListCriteria::MAX_RANGE_DAYS`)
- `status`, `halted`, `search`

## API

`GET /api/content/publishing/scheduled` returns `items[]` with `locale`, `contentTypeSlug`, and `releaseIds[]` (batch-loaded in a single query) alongside publishing timestamps and retry/halt metadata.
