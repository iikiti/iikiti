# Related Content & Recommendations (`iikiti-related-content`)

`iikiti-related-content` is an opt-in, site-scoped foundation plugin (`scope: site`, `activation_mode: opt_in`) that delivers zero-query **related** (similar) and **goes with** (complementary) recommendations through a drop-in block, a server/browser fragment provider, and a public JSON API.

## Architecture

- **SPI contracts** (`src/Contract/`):
  - `RelatedItemsProviderInterface` (tag `iikiti.related_content.provider`)
  - `RelatedCandidateRankerInterface` (tag `iikiti.related_content.ranker`)
  - `RelatedItemPresenterInterface` (tag `iikiti.related_content.presenter`)
- **Providers shipped across plugins (no hard `plugin.json` dependencies):**
  - `CuratedLinksProvider` (`iikiti-related-content`, priority `1000`, `related` + `goes_with`)
  - `VectorSimilarityProvider` (`iikiti-semantic-search`, priority `50`, `related`)
  - `TermComplementRulesProvider` (`iikiti-related-content`, priority `40`, `goes_with`, optionally re-ranked by `VectorCandidateRanker`)
  - `CoPurchaseProvider` (`iikiti-ecommerce-bundles`, priority `30`, `goes_with`, `product` sources only)
  - `SharedTermsFallbackProvider` (`iikiti-related-content`, priority `10`, `related`)
- **Presenters:** `page`, `customcontententry`, `uploadeddigitalasset`, `externaldigitalasset` (foundation), `product` (`iikiti-ecommerce-catalog`), `event` (`iikiti-events`).

## Security, Live Publishing & Caching

- **Viewer-independent candidate cache:** `RelatedCandidateCache` stores up to 60 `{id, type, source, score}` entries on `cache.database` keyed by `site_id`, constant `'live'`, source, kind, allowed types, provider keys, and generation counters (`DbObject`, `ObjectProperty`, `RelatedContentLinkGenerationMarker`, `RelatedTermRuleGenerationMarker`, `CoPurchasePairGenerationMarker`, `EmbeddingsGenerationMarker`). Malformed payloads are discarded and recomputed.
- **Request-time hydration:** Every request runs under `PublishedContentContext::runLiveOnly()` and applies `RelatedSiteScope` (DAM assets require `digital_asset_site_grants` + public non-expired visibility; all other types require strict `objects.site_id === $siteId`), presenter `isEligible()`, and batched viewer ACL (`RelatedItemAccessFilter`, O(1) queries per request).
- **Fragment cache tags:** `RelatedContentFragmentProvider` tags anonymous live renders with `related_content.object.{id}` and caps max-age to the candidate cache TTL; authenticated, intranet, preview, and `as_of` renders call `markUncacheable()`.
- **Symmetric vs directional links:** `related` links are stored as two directed rows written in one transaction (`INSERT ... ON CONFLICT DO NOTHING`); `goes_with` and `exclude` are directional.

## Block & Client Hydration

Add the **Related Content** block (`related_content`) to any page or template. On pages/entries without a routed `object` context (such as storefront products or events), use:

```html
<div data-iikiti-related data-object-id="42" data-kind="goes_with" data-limit="6"></div>
```

and include `assets/frontend/related-content.js` to hydrate via `window.iikiti.fragments.load()`.

## APIs

| Endpoint | Auth | Description |
|---|---|---|
| `GET /api/related-content/v1/objects/{id}?kind=&limit=&types[]=` | Public (rate-limited) | Returns public `RelatedItemView` JSON (no attribution/scores). |
| `GET/PUT /api/admin/related-content/objects/{id}/links` | `ROLE_ADMIN` | Read/replace curated links (`related`, `goes_with`, `exclude`) with `If-Match` ETag locking. |
| `GET /api/admin/related-content/objects/{id}/preview` | `ROLE_ADMIN` | Preview results with internal attribution and scores. |
| `GET /api/admin/related-content/candidates?q=&types[]=` | `ROLE_ADMIN` | Picker search (limit 20). |
| `GET/POST/PUT/DELETE /api/admin/related-content/term-rules` | `ROLE_ADMIN` | Manage category complement rules. |
| `GET /api/admin/related-content/suggestions` | `ROLE_ADMIN` | List pending/approved/dismissed suggestions. |
| `POST /api/admin/related-content/suggestions/{id}/approve\|dismiss` | `ROLE_ADMIN` | Approve (re-validates `RelatedSiteScope`) or dismiss a suggestion. |
| `POST /api/admin/related-content/objects/{id}/suggestions/ai` | `ROLE_ADMIN` | Generate AI goes-with suggestions (`iikiti-ai-authoring`; `409 feature_unavailable` if provider lacks JSON completion). |

## Pipelines, References & Audit

- **Pipeline triggers:** `related_content.links_changed`, `related_content.suggestion_created`, `related_content.suggestion_decided`.
- **Pipeline action:** `related_content.add_link` (`AddRelatedLinkActionHandler`).
- **Context link provider:** `RelatedContentPipelineProvider` (`related_content` → `/related-content?objectId={id}`).
- **Dependency references:** `RelatedContentReferenceContributor` indexes outgoing `related_content_links` edges in `entity_references`.
- **Audit actions:** `related_links_set`, `related_rule_saved`, `related_rule_deleted`, `related_sugg_decided`, `related_ai_suggest`.
- **Admin UI:** Built via `assets/build/esm-entries.json` into `plugins/iikiti-related-content/public/dist/admin.js` (`RelatedContent.svelte` 3-tab hub + reusable `ObjectPicker.svelte` registered as `object_picker`).
