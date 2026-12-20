# `iikiti-ecommerce-bopis` — Click-and-Collect (BOPIS) & Tablet POS

Omnichannel retail plugin unifying `iikiti-business-locations`, `iikiti-ecommerce-inventory`, `iikiti-ecommerce-checkout`, and `iikiti-ecommerce-payments` (Stripe Terminal, Square Terminal, and Cash).

## Installation & Configuration Walkthrough

1. Enable `iikiti-business-locations`, `iikiti-ecommerce-core`, `iikiti-ecommerce-inventory`, `iikiti-ecommerce-checkout`, `iikiti-ecommerce-payments`, and `iikiti-ecommerce-bopis` for the target site.
2. Run database migrations and rebuild frontend bundles (`bun run build`).
3. **Configure Store Hours:** Navigate to **Admin → Store Settings** (`#/ecommerce/settings`), set the IANA timezone, weekly hours, custom closures/holidays, and `closedBehavior` (`notice_only`, `allow_scheduled`, or `block_checkout`).
4. **Link Locations & Warehouses:** Create a `BusinessLocation` with a full address (including `addressCountry` for store-based sales tax) and `timezone`, create/update a `Warehouse` with its `businessLocationId`, then configure pickup rules under **Admin → BOPIS & Pickup → Locations & Rules** (`#/ecommerce/bopis?tab=locations`).
5. **Configure Tablet POS Terminals:** Ensure Stripe (`iikiti-ecommerce-stripe`) or Square (`iikiti-ecommerce-square`) credentials are stored via `SecretsApi`, register readers via `POST /api/admin/ecommerce/pos/terminals/discover` and `POST /api/admin/ecommerce/pos/terminals`, then open a shift in **Admin → Tablet POS** (`#/ecommerce/pos`).

## Features

1. **Store Open/Close Hours & Custom Closures (`iikiti-ecommerce-core`)**
   - Timezone-aware weekly hours (including split shifts), custom closure rules (`date_range`, `weekdays`, `nth_weekday_of_month`, `iso_weeks`, `months` with `all_day`, `before`, `after`, `between`), and fixed/floating/one-off holidays (`closed` or `modified_hours`).
   - Configurable `closedBehavior`: `block_checkout` (HTTP 423), `allow_scheduled` (enforces pickup window >= `nextOpenAt`), or `notice_only`.
   - Public API: `GET /api/ecommerce/v1/store/hours`.
   - Admin preview: `POST /api/admin/ecommerce/settings/hours/preview`.
2. **Unified Shipping vs. In-Store Pickup Checkout**
   - Order-level fulfillment selection (`shipping` vs. `pickup`) persisted on `ecommerce_carts` and `ecommerce_orders`.
   - `POST /api/ecommerce/v1/checkout/fulfillment-options` quotes live shipping rates and BOPIS location stock/slots.
   - `PUT /api/ecommerce/v1/cart/fulfillment` persists the selected mode, shipping method, or pickup location/slot.
   - Store-address tax jurisdiction is used automatically for pickup orders.
   - `OrderModificationGuardInterface` blocks self-cancel and address edits once a pickup is `ready_for_pickup` or `picked_up`.
3. **Click-and-Collect (BOPIS)**
   - Per-location configuration (`ecommerce_bopis_locations`): warehouse link, prep lead time, slot duration, slot capacity, advance days, hold days, pickup fee, and optional custom pickup hours override (`StoreScheduleDefinition`).
   - Pickup workflow (`ecommerce_pickup`): `pending` -> `preparing` -> `ready_for_pickup` -> `picked_up` (plus `expired`, `cancelled`).
   - Advisory-locked slot capacity enforcement (`pg_advisory_xact_lock`).
   - Cryptographic 8-character Crockford Base32 pickup verification code stored only as SHA-256 hash (`pickup_code_hash`).
   - Automatic unclaimed expiry sweeper (`ExpireUnclaimedPickupsTask`, every 15 minutes).
4. **Tablet POS & Cloud Terminals**
   - Server-driven terminal drivers implementing `PosTerminalDriverInterface`:
     - **Stripe Terminal** (`stripe_terminal` via `iikiti-ecommerce-stripe`)
     - **Square Terminal** (`square_terminal` via `iikiti-ecommerce-square`)
     - **Cash** (`cash` via `iikiti-ecommerce-bopis`)
   - External terminal API calls always execute **outside** DB transactions/row locks; finalization is idempotent on poll or webhook (`PaymentWebhookReceivedEvent`).
   - Shift sessions (`ecommerce_pos_sessions`) track opening/expected/counted cash for drawer reconciliation.

## API Routes

- **BOPIS Config (`ECOMMERCE_MANAGE`)**:
  - `GET /api/admin/ecommerce/bopis/locations`
  - `PUT /api/admin/ecommerce/bopis/locations/{businessLocationId}`
  - `POST /api/admin/ecommerce/bopis/locations/{businessLocationId}/slots/preview`
- **Pickup Queue (`ECOMMERCE_FULFILL`)**:
  - `GET /api/admin/ecommerce/bopis/pickups`
  - `POST /api/admin/ecommerce/bopis/pickups/{id}/{prepare|ready|handover|cancel}`
- **POS (`ECOMMERCE_MANAGE` for terminal registration; `ECOMMERCE_FULFILL` for sessions/checkout)**:
  - `GET/POST /api/admin/ecommerce/pos/terminals`, `DELETE /api/admin/ecommerce/pos/terminals/{id}`, `POST /api/admin/ecommerce/pos/terminals/discover`
  - `GET/POST /api/admin/ecommerce/pos/sessions`, `POST /api/admin/ecommerce/pos/sessions/{id}/close`
  - `GET /api/admin/ecommerce/pos/catalog?warehouseId=...&q=...`
  - `POST /api/admin/ecommerce/pos/checkout`, `GET /api/admin/ecommerce/pos/checkout/{id}/status`, `POST /api/admin/ecommerce/pos/checkout/{id}/cancel`

## Visual Pipelines Integration

- **Triggers (async, no raw pickup codes/hashes/secrets):**
  - `bopis.pickup_ready`
  - `bopis.pickup_completed`
  - `bopis.pickup_expired`
  - `pos.order_completed`
- **Actions:**
  - `bopis.mark_ready`
  - `bopis.send_pickup_reminder`
- **Context Links:** `bopis_pickup`, `pos_terminal`, `bopis_location`.

## Email Senders & Outbound Channels

- `bopis_pickup_confirmed`
- `bopis_pickup_ready`
- `bopis_pickup_completed`
- `bopis_pickup_expired`
- `pos_receipt`
