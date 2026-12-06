# Navigation Menus

`NavigationMenu` (`#[DbObjectDiscriminator('navigationmenu')]`) and `NavigationMenuItem` (`#[DbObjectDiscriminator('navigationmenuitem')]`) provide site-scoped (`site_id > 0`) and global (`site_id = 0`) hierarchical navigation menus stored in `objects` (`DbObject` STI) with live-on-save editing, named locations, localization, and strict target publish/access enforcement.

## Schema & Uniqueness

- `navigation_menu_slug_registry` enforces `(site_id, slug)` uniqueness for menus.
- `navigation_menu_location_registry` enforces at most one menu assigned per `(site_id, location)`.
- Lookups by `slug` or `location` use site-over-global precedence (`site_id = $siteId` first, then `site_id = 0`).
- Hierarchy nesting is cycle-checked and capped at `MAX_DEPTH = 6` (default `4`).

## Menu Item Types

| Type | Behavior |
|---|---|
| `object` | Links to a CMS `Page`, `CustomContentEntry`, or `TaxonomyTerm` by ID; dynamically resolves current path/title and omits unpublished or access-restricted targets. |
| `custom_url` | Links to a validated URL (`https://`, `http://`, `/...`, or `#...`); rejects `javascript:`, `data:`, `vbscript:`, protocol-relative `//`, and control characters. |
| `heading` | Renders a non-clickable section label or group divider. |
| `page_tree` | Dynamically expands published, accessible child `Page`s (starting from `targetId` or root pages) bounded by `maxDepth` (1–4), `maxItems` (1–100), and `MAX_RESOLVED_NODES = 250`. |
| `taxonomy_terms` | Dynamically expands `TaxonomyTerm` hierarchy for a `Taxonomy` using a validated `urlPattern` (default `/{taxonomy_slug}/{term_path}`). |

## Named Locations & Extensibility

Core registers `primary`, `footer`, `sidebar`, and `utility` via `CoreMenuLocationProvider`. Themes and plugins can register additional named locations by implementing `iikiti\CMS\Web\Navigation\MenuLocationProviderInterface` (auto-tagged with `iikiti.cms.menu_location_provider`).

## Rendering (Block Editor & Twig)

- **Navigation Block (`navigation`)**: Add a **Navigation Menu** block inside any Layout Shell (header, footer, sidebar) or page, selecting a menu by `menuSlug` or `location`, with configurable `orientation` (`horizontal`/`vertical`), `maxDepth`, `ariaLabel`, and `showIcons`.
- **Twig Helpers**:
  - `iikiti_menu(identifier, { by: 'slug'|'location'|'auto', maxDepth: 4, locale: null })` returns a `ResolvedNavigationMenu` DTO (or `null`) and records cache tags / personalization metadata on both the active fragment collector and request collector.
  - `iikiti_render_menu(identifier, options)` renders `templates/blocks/navigation.twig` directly.

## Admin API, UI & Headless Delivery

- **Admin UI**: Navigate to **Content → Menus** (`/content/menus`, requires `NavigationMenu:read`).
- **Admin API**: `/api/admin/menus`, `/api/admin/menus/{id}`, `/api/admin/menus/{id}/items`, `/api/admin/menus/{id}/items/{itemId}`, `/api/admin/menus/{id}/items/reorder`, and `/api/admin/menus/targets`.
- **Headless Delivery API**: `GET /api/delivery/v1/menus`, `GET /api/delivery/v1/menus/{slug}`, `GET /api/delivery/v1/menus/location/{location}`, plus read-only GraphQL queries (`DeliveryMenu`). Always resolves in strict public-only mode.
