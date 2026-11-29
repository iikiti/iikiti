# Pages, Content Tree & Localized Variants

`Page` supports hierarchical organization (`page_parent_id`, `page_path`, `page_position` on `objects` / `object_lookup`) and site-unique multi-segment public URLs backed by `page_route_paths`.

## Path Resolution & Reserved Prefixes

- `PagePathManager` validates slug segments, rejects cycles and nesting beyond `MAX_DEPTH = 12`, rejects reserved top-level prefixes (`ReservedRoutePrefixRegistry`: `admin`, `api`, `_editor`, `_preview`, `_fragments`, `login`, `logout`, etc.), and cascades `page_path` + `page_route_paths` updates to all descendants on rename or move.
- `ObjectController` (`/{path}`) and `PublicPageRenderController` (`/api/public/render/by-path`) resolve routes through `PublicContentRouteResolver`.
- `PublishedFilterRequestSubscriber` uses slash-delimited prefix checks (`/admin` or `/admin/...`) so public pages like `/admin-handbook` stay in `live` mode.
- **CLI:** `php bin/console iikiti:pages:rebuild-paths` recomputes all page paths and `page_route_paths`.

## Localized Variants

- Per-locale dynamic block trees are stored in `dynamic_blocks_draft_locales` / `dynamic_blocks_locales` (falling back to base `dynamic_blocks`).
- Editors switch locales via `?edit&contentLocale=<locale>` or the Toolbar locale switcher; `/api/editor/save` and `/api/editor/publish` accept `contentLocale`.
- **Admin UI:** Navigate to **Content → Pages** (`/content/pages`) to create root/child pages, clone, move, add localized variants, and delete (with 409 child-reparenting guard).
