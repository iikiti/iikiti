# Global Data Export Module

The Global Data Export Module provides a unified, extensible way for authorized administrators and site managers to export structured data as **CSV**, **Excel (`.xlsx`)**, or **JSON** across core CMS objects and active first-party/third-party plugins.

## Supported Formats

| Format | Content-Type | Notes |
| --- | --- | --- |
| `csv` | `text/csv; charset=utf-8` | RFC 4180 streaming output, no UTF-8 BOM, CWE-1236 formula-injection neutralization enabled. |
| `xlsx` | `application/vnd.openxmlformats-officedocument.spreadsheetml.sheet` | Zero-dependency streaming OOXML writer (`ZipArchive` + `XMLWriter`), `inlineStr` cells, frozen bold header row, auto-filter, XML 1.0 control-char sanitization, CWE-1236 neutralization enabled. |
| `json` | `application/json; charset=utf-8` | Streaming JSON envelope (`{"exportedAt","dataset","rowCount","truncated","items":[...]}`), machine-readable field keys, native JSON types preserved (no spreadsheet apostrophe prefixing). |

All download responses set `Cache-Control: private, no-store` and `X-Content-Type-Options: nosniff`.

## Export Modes

1. **All entries (`all`)** — exports every record in the current site scope (up to the dataset's `maxRows` limit, default `50,000`).
2. **Selected rows (`selected`)** — exports only the checked row IDs from an Admin `DataTable` (or explicit `selectedIds` list, capped at `10,000`). Combined with `site_id = :siteId` on strictly site-scoped datasets, `site_id IN (0, :siteId)` on global-capable vocabularies (`taxonomies`, `taxonomy_terms`), and `EXISTS (SELECT 1 FROM digital_asset_site_grants ...)` on `digital_assets` so cross-tenant ID probing is impossible.
3. **Filtered set (`filtered`)** — uses the **Visual Conditional Editor** supporting nested `AND` / `OR` groups (up to depth `3`, max `50` rules) with typed operators and live matching-row preview.

## Built-in Datasets

### Core
- `pages` — CMS pages (`Page:read`)
- `custom_content:<slug>` — Dynamically registered for every visible `ContentTypeDefinition` (`site_id IN (0, :siteId)`, `CustomContentEntry:read`); excludes sensitive/password/secret fields.
- `users` — Global CMS user accounts (requires `SiteAccessPolicy::isGlobalAdmin()` and `ROLE_SUPER_ADMIN`, excludes password hashes, MFA secrets, and tokens)
- `taxonomies` / `taxonomy_terms` — Vocabularies and terms visible to the site (`site_id IN (0, :siteId)`, `Taxonomy:read`)
- `digital_assets` — Uploaded and external digital asset metadata scoped strictly via `digital_asset_site_grants` (`ROLE_EDITOR`)

### First-Party Plugins (auto-discovered when active on the site)
- `iikiti-events`: `events`, `event_attendees` (ticket/holder-level with `booking_only` fallback, selection keyed by `booking_id`, excludes `resource_booking` & token hashes), `event_bookings` (`ROLE_SITE_MANAGER`)
- `iikiti-ecommerce-catalog`: `products` (with variant counts & SKUs, `ROLE_SITE_MANAGER`)
- `iikiti-ecommerce-checkout`: `orders` (excludes `guest_access_token_hash`, `ROLE_SITE_MANAGER`)
- `iikiti-forms`: `form_submissions` (`submitter_user_id`, `payload`; excludes `ip_hash` & `content_hash`, `ROLE_SITE_MANAGER`)
- `iikiti-comments`: `comments` (`comment_target_id`, `comment_author_*`, `comment_body_text`; excludes `comment_ip_hash`, `ROLE_EDITOR`)

## Admin UI Walkthrough

- **Global Data Export Hub (`#/data-export`):** Accessible from the sidebar under **Data Export**. Supports deep links such as `#/data-export?dataset=events` or `#/data-export?dataset=event_attendees`.
- **In-Context DataTable Export:** Core screens (`Pages`, `Custom Content Entries`, `Users`, `Taxonomies`, `Digital Assets`, and any `GenericListPage` with `config.exportDataset`) render an **Export** toolbar button opening the `ExportModal` with **Selected / All / Filtered** modes, column picker, live preview count + 5-row sample, and CSV / Excel / JSON downloads.
- **Plugin Quick Export:** `EventsHub`, `BookingsRoster`, `ProductsPage`, and `OrdersPage` provide one-click CSV/Excel/JSON downloads plus a **Filter & Export…** link straight into the conditional editor.

## Admin REST API (`/api/admin/exports`)

Requires `ROLE_EDITOR` (plus `SiteAccessPolicy::canManageSite()` with `['ROLE_EDITOR', 'ROLE_SITE_MANAGER', 'ROLE_ADMIN', 'ROLE_SYSTEM']` for site-scoped datasets, `SiteAccessPolicy::isGlobalAdmin()` for global datasets, and each dataset's `requiredPermission`).

- `GET /api/admin/exports/datasets` — lists active, authorized datasets with field metadata and allowed operators (`sqlExpression` is never exposed).
- `POST /api/admin/exports/preview` — returns `{ dataset, label, totalMatching, maxRows, truncated, columns, sampleRows }`. Rate-limited via `limiter.admin_data_export_preview` (30 requests/min per user+site). Honors `limit` (1–20, default `5`).
- `POST /api/admin/exports/download` — streams CSV, XLSX, or JSON download. Rate-limited via `limiter.admin_data_export` (15 requests/min sliding window per user+site). Audits `data_exported` via `AuditRecorder`.

Request body fields for `/preview` and `/download`: `dataset` (string, required), `format` (`csv`|`xlsx`|`json`, download), `mode` (`all`|`selected`|`filtered`), `selectedIds` (list of positive ints, max `10,000`), `conditions` (nested AND/OR tree, max depth `3`, max `50` rules, max `50` groups), `columns` (list of field keys), `limit` (int `1..20`, preview only).

### Condition Tree JSON Schema

```json
{
  "combinator": "and",
  "items": [
    { "field": "is_published", "operator": "eq", "value": true },
    {
      "combinator": "or",
      "items": [
        { "field": "title", "operator": "contains", "value": "summit" },
        { "field": "start_at", "operator": "gte", "value": "2026-12-01" }
      ]
    }
  ]
}
```

Supported operators: `eq`, `neq`, `contains`, `not_contains`, `starts_with`, `ends_with`, `gt`, `gte`, `lt`, `lte`, `in`, `not_in`, `is_empty`, `is_not_empty` (validated per field type).

## Extending with a Custom Plugin Provider

Implement `iikiti\CMS\Export\Contract\ExportDatasetProviderInterface`. Services implementing this interface are automatically tagged `iikiti.export_dataset_provider` via `Kernel::build()` and discovered by `ExportDatasetRegistry`. Always resolve DBAL tables with `DatabaseTableNameResolver::resolve()`, enforce `site_id` scoping, batch-load `object_properties` with `secret = FALSE`, and exclude sensitive columns.
