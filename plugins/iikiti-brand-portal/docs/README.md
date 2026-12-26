# Brand Portal & Expiring DAM Share Links (`iikiti-brand-portal`)

Self-service external Brand Portal and password-, expiration-, and watermark-protected DAM Collection Share & Review Links.

## Features

- **Brand Kit Pages (`/brand-portal/{slug}`):**
  - Syncs palettes, semantic tokens, typography, and WOFF2 font faces from `iikiti-design-tokens` (optional; degrades gracefully to manual overrides when inactive).
  - Exports W3C DTCG JSON at `/api/public/brand-portal/portals/{slug}/tokens.dtcg.json`.
  - Curated logo packs, featured DAM collections, preset download sizes, and XSS-safe Markdown usage guidelines.
- **Expiring DAM Share & Review Links (`/share/{token}`):**
  - SHA-256 hashed revocable tokens (raw token shown once on creation), optional Argon2id passcodes, expiration timestamps, and atomic view/download limits.
  - External agency review feedback (`comment`, `approved`, `changes_requested`).
  - Anti-enumeration `404` responses and non-overridable `Cache-Control: private, no-store`, `CDN-Cache-Control: no-store`, `X-Robots-Tag: noindex, nofollow, noarchive`, and `Referrer-Policy: no-referrer` headers.
- **On-Demand Watermarked Derivatives & ZIP Bundles:**
  - Renders raster preset sizes and text watermarks on demand via core `ImageEditRenderer` (ImageMagick CLI) with strict preset allowlisting, per-cache-key locking, and content-addressed caching separate from DAM `DigitalAssetVariant` rows.
  - Bounded `ext-zip` collection ZIP downloads (max 50 assets / 250 MiB).
- **Download-Request Approval Workflow:**
  - Anonymous email-based partner requests (name, email, company, usage reason).
  - Admin approval mints a 32-byte random grant token (SHA-256 stored, default 72h expiry, max 3 downloads) and emails the partner via `EmailSenderInterface`.
  - Download-time re-authorization verifies collection/portal membership, `!$asset->isEffectivelyPrivate()`, and site grants.

## Configuration & Activation

- Scope: `site` (`activation_mode: opt_in`).
- Admin UI: **Brand portal** (`/brand-portal`).
- Rate limiters (`config/packages/rate_limiter.yaml`): `brand_portal_unlock`, `brand_portal_download_request`, `brand_portal_feedback`, `brand_portal_derivative_render`, `brand_portal_zip_download`.

## Compliance

- Audit actions (`BrandPortalAuditActionProvider`): `brand_portal_save`, `brand_portal_delete`, `brand_share_create`, `brand_share_revoke`, `brand_download_approve`, `brand_download_reject`.
- Email senders (`BrandPortalEmailSenderProvider`): `brand_portal.download_request_admin`, `brand_portal.download_approved`, `brand_portal.download_rejected`.
- Outbound Registry channel: `brand_portal_download_notifications`.
- Privacy: declares strictly-necessary `iikiti_bp_unlock_*` session cookie in `plugin.json` and implements `DataSubjectContributorInterface`.
- DAM usage tracking: implements `AssetUsageExtractorInterface` for logo and watermark asset references.
