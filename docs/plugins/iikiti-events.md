# `iikiti-events` — Events, Ticketing & Bookings Vertical

`iikiti-events` is a first-party, `opt_in`, site-scoped Symfony bundle plugin providing event calendars, RFC 5545 recurring occurrences, free/paid/deposit ticket tiers, bookable resources & appointments, advisory-locked capacity holds, `.ics` downloads/feeds, Event JSON-LD, signed QR check-in tokens, and Visual Pipelines integration.

## Standalone vs. E-Commerce Mode

- **Standalone mode** (no hard dependencies): free events, RSVPs, `.ics` downloads/feeds, Event JSON-LD, signed QR/code check-in tokens, confirmation/reminder emails, and free resource/appointment bookings work natively with PostgreSQL `pg_advisory_xact_lock` + `PESSIMISTIC_WRITE` capacity holds.
- **Commerce-enabled mode** (when `iikiti-ecommerce-checkout` and `iikiti-ecommerce-catalog` are active on the site): paid and deposit-backed ticket tiers (and paid resources) sync to backing `Product` / `ProductVariant` rows with `trackInventory = false`. `EventOccurrenceTierStock` and `events_capacity_holds` remain the single source of truth for capacity. Separate `full`, `deposit`, and `balance` variants ensure authoritative server-side pricing. Orders correlate via `events_order_links` + `OrderPlacedEvent` (`cartId`, `orderState`, filtered by `order_id IS NULL`). Tender-settled `STATE_PAID` orders settle bookings directly on `OrderPlacedEvent`; `partially_refunded` payments are audited for manual reconciliation without auto-cancelling tickets.

## Data Model

- **Core `DbObject` subtypes** (`objects` STI table, nullable `evt_*` / `evt_res_*` columns): `Event` (`#[DbObjectDiscriminator('event')]`, `#[PublishableObject]`) and `BookableResource` (`#[DbObjectDiscriminator('bookableresource')]`).
- **Standalone operational tables** (migration `Version20261219100001`): `events_slug_registry`, `events_resource_slug_registry`, `events_occurrences`, `events_ticket_tiers`, `events_occurrence_tier_stock`, `events_resource_availability`, `events_resource_blackouts`, `events_capacity_holds`, `events_order_links`, `events_bookings`, `events_tickets`, `events_checkin_logs`, `events_reminders`.

## Visual Pipelines Integration

All async triggers are dispatched post-commit via `AsyncPipelineDispatcher` with idempotency keys and never emit raw guest/check-in tokens or hashes.

### Triggers (`EventsPipelineTriggerProvider`)
- `events.booking.created`
- `events.booking.confirmed`
- `events.booking.deposit_paid`
- `events.booking.cancelled`
- `events.ticket.checked_in`
- `events.occurrence.cancelled`
- `events.capacity.low`

### Actions (`EventsPipelineActionProvider`)
- `events.cancel_booking` (`CancelBookingActionHandler`)
- `events.send_booking_reminder` (`SendBookingReminderActionHandler`, outbound email)
- `events.checkin_ticket` (`CheckinTicketActionHandler`)
- `events.sync_occurrences` (`SyncOccurrencesActionHandler`)

### Context Links
`EventsPipelineContextLinkProvider` supports `events_hub`, `event_detail`, and `events_resource`, linking to `#/pipelines?group=Events%20%26%20Bookings`.

## APIs, Feeds, Blocks & CLI

- **Public `.ics`:** `GET /events/calendar.ics`, `GET /events/{slug}.ics`, `GET /events/{slug}/occurrences/{key}.ics`, `GET /api/events/v1/bookings/{bookingNumber}.ics`.
- **Public REST API:** `GET /api/events/v1/events`, `GET /api/events/v1/events/{slug}`, `GET /api/events/v1/resources`, `GET /api/events/v1/resources/{slug}/slots`, `POST /api/events/v1/holds`, `DELETE /api/events/v1/holds/{holdId}`, `POST /api/events/v1/bookings`, `GET /api/events/v1/bookings/{bookingNumber}`, `POST /api/events/v1/bookings/{bookingNumber}/cancel`.
- **Admin REST API:** `/api/admin/events/*` (events, tiers, occurrences, resources, availability, blackouts, bookings roster, CSV/XLSX/JSON export, check-in scan/stats).
- **Global Data Export Integration:** Registers `events`, `event_attendees` (ticket/holder-level with `booking_only` fallback, selection keyed by `booking_id`, filtering on `ticket_status` intentionally excludes `booking_only` rows, `booking_balance_due_minor` computed as `max(0, total_minor - amount_paid_minor)`), and `event_bookings` datasets in `/api/admin/exports/*` and `#/data-export`. See [docs/data-export.md](../data-export.md).
- **Block Editor Widgets:** `events_calendar`, `event_card`, `event_ticket_widget`, `resource_booking_widget`.
- **Admin SPA Screens:** `/events`, `/events/resources`, `/events/bookings`, `/events/checkin`.
- **CLI Commands:**
  - `php bin/console iikiti:events:sync-occurrences [--site-id=ID]`
  - `php bin/console iikiti:events:release-expired-holds`
  - `php bin/console iikiti:events:send-reminders`
