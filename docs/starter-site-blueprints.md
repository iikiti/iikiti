# Starter Site Blueprints ("Create Site from Template")

Starter Site Blueprints let administrators create fully populated sites from curated **SiteTransfer v1 NDJSON** bundles in one click—eliminating the blank-canvas experience on new installations.

## Curated Blueprints

Blueprints live under `config/blueprints/{slug}/`, each containing:

- `blueprint.json` — Metadata descriptor (name, tagline, category, highlights, `recommendedPlugins`, `tourStepsAdmin`, `tourStepsEditor`).
- `bundle.ndjson` — Self-contained SiteTransfer v1 manifest (`{"kind":"manifest",...}` followed by parent-first `{"kind":"record",...}` lines).

| Slug | Name | Category | Highlights |
| --- | --- | --- | --- |
| `blog` | Publication & Blog | `editorial` | Home, About, Contact; `post` content type + 3 sample posts; `category` & `tag` taxonomies; Primary & Footer menus; Author Bio block |
| `corporate` | Corporate & Marketing | `marketing` | Nested Services hierarchy, Case Studies, About, Contact; `case_study` type + 2 samples; `industry` taxonomy; CTA Banner & Testimonial blocks |
| `intranet` | Company Intranet | `internal` | Authenticated intranet access (`IntranetSiteConfig`), HR/Onboarding/Time Off/IT pages, `announcement` type + 2 samples, `department` taxonomy |
| `storefront` | E-Commerce Storefront | `commerce` | Home, Shop, Shipping & Returns, FAQ, Contact; `collection_highlight` type + 2 samples; `product_category` taxonomy; Promo Bar & Trust Badges blocks |
| `docs-portal` | Documentation Portal | `documentation` | Nested Getting Started & Guides trees, API Reference, Changelog; `doc_article` type + 2 samples; `doc_section` taxonomy; Top Nav & Sidebar menus |

## Admin SPA Wizard

1. Navigate to **Sites** (`#/sites`) or click the quick-action card on the **Dashboard** (`#/sites?wizard=blueprint`).
2. Click **Create Site from Blueprint** (requires `ROLE_SUPER_ADMIN` or `ROLE_SYSTEM`).
3. **Step 1:** Choose a starter blueprint card.
4. **Step 2:** Enter the new **Site Name**, **Domain**, and choose which installed recommended plugins to activate (uninstalled plugins are listed as informational badges and skipped gracefully).
5. **Step 3:** Review imported record counts, activated/skipped plugins, and warnings. Then click:
   - **Start Guided Tour** — launches the Admin SPA onboarding tour (`window.iikiti.tour`) spotlighting `Pages`, `Content Types`, `Menus`, `Plugins`, and `Settings`.
   - **Open in Front-End Editor** — opens the new site with `?tour=blueprint:<slug>`, which automatically launches the editor-side guided tour and strips the query parameter.

## Admin REST API

| Method | Path | Auth | Description |
| --- | --- | --- | --- |
| `GET` | `/api/admin/site-blueprints` | `ROLE_ADMIN` | List curated blueprints with record counts and live plugin availability. |
| `GET` | `/api/admin/site-blueprints/{slug}` | `ROLE_ADMIN` | Inspect blueprint details, content outline, and tour steps. |
| `POST` | `/api/admin/site-blueprints/{slug}/create-site` | `ROLE_SUPER_ADMIN` / `ROLE_SYSTEM` + `IS_AUTHENTICATED_RECENTLY` | Synchronously create a site from the blueprint. Returns `201 Created`, `409 Conflict` (duplicate domain or lock contention), or `422 Unprocessable Entity` (validation error). |

## CLI Commands

```bash
# List curated blueprints and plugin availability
php bin/console iikiti:blueprint:list
php bin/console iikiti:blueprint:list --json

# Create a new site from a blueprint
php bin/console iikiti:site:create-from-blueprint blog "My Blog" blog.example.com --creator=admin

# Disable recommended plugin activation or pick specific plugins
php bin/console iikiti:site:create-from-blueprint storefront "My Shop" shop.example.com --no-plugins
php bin/console iikiti:site:create-from-blueprint corporate "Corp" corp.example.com --plugin=iikiti-forms
```

## Security & Architecture Notes

- Blueprint provisioning uses `SiteTransferImporter::importRecordDirect()` synchronously in-process—no Messenger worker is required.
- Direct blueprint imports **fail closed**: `UploadedDigitalAsset` records (which require remote download credentials) and `TableExportPolicy::GLOBAL` tables are rejected.
- Blueprint slugs are strictly validated (`^[a-z0-9-]{1,64}$`) and resolved strictly within `%kernel.project_dir%/config/blueprints`.
- Duplicate domain checks run an uncached DBAL query under a per-domain creation lock (`LockFactory`).
- If any record import fails, `SiteBlueprintProvisioner` cleans up all imported objects, properties, route/slug registries, taxonomy links, `content_revisions` (including `site_home` rows under `site_id = 0`), transfer maps, and the `Site` row.
- Recommended plugins are activated via `PluginManager::activateForSites()` so flushing, discriminator/symlink sync, and container rebuild rollback are preserved. Per-plugin conflicts or dependency errors are reported in `skippedPlugins` without aborting site creation.
- Site creation is recorded via `AuditRecorder` with action `site_created_from_blueprint`.

## Creating Custom Blueprints

1. Create a folder under `config/blueprints/<your-slug>/`.
2. Add `blueprint.json` with `slug` matching the folder name, `name`, `tagline`, `description`, `category`, `icon`, `recommendedPlugins`, `highlights`, and optional `tourStepsAdmin`/`tourStepsEditor`.
3. Add `bundle.ndjson` starting with a `{"kind":"manifest","version":1,"sourceInstanceId":"...","sourceSiteId":"1",...}` line followed by parent-first `{"kind":"record",...}` lines (or export from a reference site via `SiteTransferExportService`).
4. Run `vendor/bin/phpunit tests/Unit/Transfer/Blueprint/SiteBlueprintRegistryTest.php` to verify structure and safety constraints.
