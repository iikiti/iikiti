# Headless Delivery API

The Headless Delivery API provides read-only REST/JSON-LD (`/api/delivery/v1/*`) and read-only GraphQL (`/api/graphql`) access to publicly live content, normalized block trees, responsive DAM asset manifests, and taxonomies.

## Authentication & Scoping

- **Site-scoped Delivery Tokens (`dlv_*`)**: managed by `ROLE_SITE_MANAGER` via `GET|POST /api/site/{siteId}/delivery-tokens` and `DELETE /api/site/{siteId}/delivery-tokens/{tokenId}`. Only the SHA-256 hash is stored; the raw token is shown once on creation.
- Send as `Authorization: Bearer dlv_...`. `ApiTokenAuthenticator` restricts `dlv_*` tokens to `GET`/`HEAD` on `/api/delivery/v1/*` and `GET`/`HEAD`/`POST` on `/api/graphql` for the matching site only, and assigns `DeliveryApiUser` with `ROLE_NON_MEMBER` only.
- **Anonymous access**: off by default; enable per site via `PUT /api/site/{siteId}/delivery-settings` (`{"anonymousAccess": true}`). Intranet sites are always denied.

## Resources

- `GET /api/delivery/v1/site` — site metadata and supported content locales.
- `GET /api/delivery/v1/content` & `GET /api/delivery/v1/content/{id}` — publicly live `Page` and `CustomContentEntry` (`type=ct_<slug>`) records, normalized block trees (`DeliveryBlockTreeNormalizer` allowlists declared `contentFields` by `key`, `style`, and `element`, supports `#[AsDeliveryBlockSerializer('type')]`, and expands `synced_component`/`query` with cycle guards), region maps (`regions`), SEO metadata (`seo`), cursor pagination (`cursor`, `limit`, `X-Iikiti-Next-Cursor`), filters (`path`, `type`, `parent`, `term`, `updatedSince`), and `?include=assets`.
- `GET /api/delivery/v1/preview` — signed draft/revision/scheduled preview delivery accepting `Authorization: Bearer prv_<tokenId>.<expiration>.<hash>`, `X-Iikiti-Preview-Token`, or `?tokenId=...&_expiration=...&_hash=...` (always forces non-overridable `no-store`/`noindex`/`no-referrer` headers via `_iikiti_preview_response`).
- `GET /api/delivery/v1/assets` (`?ids=1,2,3`, max 50) & `GET /api/delivery/v1/assets/{id}` — public DAM asset metadata and responsive image manifest (`sources[]`, `srcset`, `sizes`, immutable `?v=` URLs).
- `GET /api/delivery/v1/taxonomies` & `GET /api/delivery/v1/taxonomies/{slug}` — site taxonomies.
- `GET /api/delivery/v1/menus`, `GET /api/delivery/v1/menus/{slug}`, & `GET /api/delivery/v1/menus/location/{location}` — resolved publicly live navigation menus (localized via `?locale=`, omitting unpublished/restricted targets and authenticated-only items).

## Locales, GraphQL & Caching

- Pass `?locale=<BCP-47>` (validated against the site's supported content locales); `Accept-Language` is never used.
- GraphQL exposes **only** read-only Delivery queries (zero mutations, zero non-Delivery resources; GraphiQL and introspection disabled; `max_query_depth: 10`, `max_query_complexity: 250`).
- Anonymous REST delivery responses using allowlisted query params (`locale`, `path`, `type`, `parent`, `limit`, `include`) are edge-cacheable with the same cache tags. High-cardinality params (`term`, `updatedSince`, `cursor`), token-authenticated, preview, and GraphQL responses are never edge-cached.

See also [headless-sdk.md](headless-sdk.md) and [static-export.md](static-export.md).
