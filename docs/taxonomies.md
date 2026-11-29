# Taxonomies (Categories & Tags)

`Taxonomy` (`#[DbObjectDiscriminator('taxonomy')]`) and `TaxonomyTerm` (`#[DbObjectDiscriminator('taxonomyterm')]`) provide site-scoped (`site_id > 0`) and global (`site_id = 0`) hierarchical categories and flat tag vocabularies.

## Schema & Uniqueness

- `taxonomy_slug_registry` enforces `(site_id, slug)` uniqueness for taxonomies.
- `taxonomy_term_slug_registry` enforces `(site_id, taxonomy_id, slug)` uniqueness for terms.
- `object_taxonomy_terms` is the normalized `(object_id, term_id)` join table linking any `DbObject` to its assigned terms.
- Hierarchical taxonomies validate parent ownership, reject cycles, enforce `MAX_DEPTH = 8`, and maintain materialized `term_path` values (`news/tech/ai`).

## Query Builder & Template Rules

- **Query Filters:** `ObjectsQuerySource` supports `taxonomy:<slug>` filters with `in` (exact term slugs) and `descendants_of` (matching `term_path` and all nested child terms).
- **Field Function:** `fn:taxonomy:<slug>` (`TaxonomyQueryFieldFunction`) formats an object's assigned terms as a comma-separated list.
- **Template Rule:** `taxonomy_term` (`TaxonomyTermRule`) matches objects tagged with a specific `term_id` or `term_slug`.
- **Admin UI:** Navigate to **Content → Taxonomies** (`/content/taxonomies`).
