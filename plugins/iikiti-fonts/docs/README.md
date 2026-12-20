# iikiti Web Fonts (`iikiti-fonts`)

Self-hosted, GDPR-safe, CSP-compliant web font manager with zero external CDN requests (`fonts.googleapis.com` / `fonts.gstatic.com`).

## Features

- **Multi-format Ingestion & Auto-Detection**: Accepts `.woff2`, `.ttf`, `.otf`, `.woff`, and `.zip` font packs (max 10 MiB/file, 50 files / 50 MiB uncompressed per ZIP). Magic bytes are verified, zip-slip/symlinks/dotfiles are rejected, and OpenType/SFNT tables (`name`, `OS/2`, `head`, `fvar`) are inspected to auto-detect family name, subfamily, weight, style, stretch, and variable axes. Non-WOFF2 uploads are converted to WOFF2 via `pyftsubset`.
- **Hybrid Dynamic Loading & Subsetting**:
  - **Per-page family/variant tree shaking**: `PageFontUsageAnalyzer` inspects resolved Design Tokens, block tree `style.*.fontFamily` / `fontWeight` / `fontStyle`, and custom CSS, emitting `@font-face` and `<link rel="preload">` (max 2 per page) **only** for fonts used on the page.
  - **`unicode_range` (default)**: Pre-splits uploaded fonts into standard script slices (`latin`, `latin-ext`, `cyrillic`, `cyrillic-ext`, `greek`, `greek-ext`, `vietnamese`, `arabic`, `hebrew`, `devanagari`) so browsers natively fetch only needed glyph ranges.
  - **`page_exact` (opt-in)**: Extracts exact Unicode codepoints from rendered HTML on cacheable, non-preview, non-query-parameterized pages (capped at 4,096 unique codepoints, 64 cached subsets per variant with LRU pruning) and dispatches deduplicated async jobs (`GeneratePageFontSubsetMessage` on the `asset_processing` Messenger transport), falling back to `unicode_range` chunks on cold misses.
  - **`full`**: Serves the normalized full WOFF2 binary without splitting.
- **CSP-Safe Serving**:
  - Font binaries are stored in `AssetStorageInterface` under content-addressed `{2hex}/{64hex}.woff2` keys and served at `/plugin-assets/iikiti-fonts/f/{token}.woff2` (and `/api/public/plugin-assets/iikiti-fonts/f/{token}.woff2` for Consumer-mode parity) with `Content-Type: font/woff2`, `Cache-Control: public, max-age=31536000, immutable`, `X-Content-Type-Options: nosniff`, `Cross-Origin-Resource-Policy: same-origin`, and strong `ETag`/304 handling.
  - Compiled `@font-face` CSS is written atomically to `public/build/fonts/f.<8hex>.css` (matching `public/.htaccess` immutable caching).
  - Contributes `font-src 'self'` via `FontsCspDirectiveContributor`.
- **Block Editor Typography Widget**: Registers `FontFamilyControl.svelte` for `fontFamily` style fields, exposing self-hosted families with live previews and detected weights/styles, Design Token stacks (`var(--iikiti-dt-font-sans|serif|mono)`), and system stacks.
- **`iikiti-design-tokens` Integration**: Implements the core `SelfHostedFontCatalogInterface` SPI so Design Token Studio can select managed families and delegate `@font-face` / preload emission to `iikiti-fonts` while preserving legacy DAM WOFF2 entries.

## Privacy & GDPR

`iikiti-fonts` sets zero cookies, uses zero browser storage (`localStorage`/`sessionStorage`), and makes zero external network requests.

## Admin UI & API

- Admin UI: `/admin#/fonts` (`ROLE_EDITOR`; `global` and `site_group` scopes require `ROLE_ADMIN`).
- REST API:
  - `GET /api/admin/fonts`
  - `POST /api/admin/fonts/upload`
  - `PATCH /api/admin/fonts/{id}`
  - `POST /api/admin/fonts/{id}/reprocess`
  - `DELETE /api/admin/fonts/{id}`
  - `DELETE /api/admin/fonts/{id}/variants/{variantId}`

## Audit Actions & Visual Pipelines

- **Audit Actions** (`AuditRecorder`): `font_uploaded`, `font_updated`, `font_deleted`, `font_reprocessed`.
- **Pipeline Triggers**: `fonts.family.uploaded`, `fonts.family.deleted` (emits `family_id`, `slug`, `family_name`, `scope_type`, `scope_id`, `variant_count` — no raw storage keys or secrets).

## CLI Commands

```bash
php bin/console iikiti:fonts:rebuild-subsets [--site=ID] [--family=ID_OR_SLUG] [--dry-run]
```

## System Dependencies

`pyftsubset` (`fonttools` + `brotli`) is optional for `.woff2` uploads in `full` mode and required for TTF/OTF/WOFF conversion and `unicode_range` / `page_exact` subsetting.
