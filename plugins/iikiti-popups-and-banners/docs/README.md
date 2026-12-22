# Popups & Banners (`iikiti-popups-and-banners`)

Site-scoped, opt-in plugin providing block-editor-authored **announcement bars**, **slide-ins**, and **conversion modals** triggered via **Visual Pipelines**, gated by **`consent-management`**, and optionally integrated with **`iikiti-experiments`**.

## Activation & Installation

1. Ensure the plugin autoload namespace is registered in `composer.json` and run database migrations (`Version20261222100000`).
2. Activate `iikiti-popups-and-banners` per site in **Admin → Plugins** (or via `php bin/console iikiti:plugin:enable iikiti-popups-and-banners --site=<id>`).
3. Manage campaigns under **Admin → Popups & Banners** (`#/popups`).

## Authoring Workflow

1. Click **New Campaign** and choose a **Type** (`announcement_bar`, `slide_in`, `modal`), **Placement**, **Purpose** (`necessary` or `promotional`), schedule, and frequency cap.
2. Click **Edit Content** to open the live visual block editor at `/_editor/popups/{id}` framed for the campaign type. You can use any standard block, form, CTA button (with `data-popup-conversion="<goalKey>"`), or Reusable Block (`synced_component` / `pattern`).
3. Publish from the editor or from the **Popups & Banners** dashboard.

## Hybrid Visual Pipelines Integration

Each campaign's **Quick Trigger** (`immediate`, `scroll_depth`, `exit_intent`, `time_on_page`, `first_interaction`) compiles into a site-scoped `FRONTEND` Visual Pipeline. If you edit the generated pipeline directly in **Visual Pipelines** (`#/pipelines`), the sync service detects graph divergence via `syncedGraphHash` and refuses to overwrite it unless explicitly forced.

### Registered Triggers
- `popups.displayed` (`FRONTEND`, `ASYNC`) — `{ campaignId, slug, type, placement, variantKey, siteId, urlPath }`
- `popups.dismissed` (`FRONTEND`, `ASYNC`) — `{ campaignId, slug, type, reason, siteId, urlPath }`
- `popups.converted` (`FRONTEND`, `ASYNC`) — `{ campaignId, slug, type, goalKey, variantKey, siteId, urlPath }`

### Registered Actions (`FRONTEND`)
- `popups.show` — inputs: `in`, `campaignSlug`; outputs: `shown`, `reason`
- `popups.dismiss` — inputs: `in`, `campaignSlug`; outputs: `dismissed`
- `popups.track_conversion` — inputs: `in`, `campaignSlug`, `goalKey`; outputs: `tracked` (consent-gated: `analytics`)

## Consent Tiers & Privacy

- **Necessary (`purpose: necessary`)**: May display without marketing consent (e.g., outage or legal notices). Uses in-memory dismissal when `functional` consent is denied.
- **Promotional (`purpose: promotional`)**: Gated behind `marketing` consent when `requireMarketingConsent` is enabled (fails closed on denial or `Sec-GPC: 1`).
- **Frequency capping (`iikiti_popup_caps`)**: Stored in `localStorage` (max 64 entries, LRU eviction) only when `functional` consent is granted and GPC is inactive; otherwise fails closed to an in-memory `Map` for the current page load.
- **Conversion beacons (`/_iikiti/popups/beacon`)**: Strictly gated behind `analytics` consent and `Sec-GPC: 1` (returns `204 No Content` with no DB write when denied).

## Optional `iikiti-experiments` Integration

When `iikiti-experiments` is active on the site, campaigns can link to an experiment (`scope: popup` or `block`) for deterministic A/B variant assignment and conversion rollups. When `iikiti-experiments` is not active, the plugin operates standalone with built-in targeting rules.

## Public Endpoints & Edge Caching

- `PopupsPageRenderContributor` emits visitor-agnostic JSON (`#iikiti-popups-config`), external `popups.css`, and `popups-runtime.js`, registering `RequestCacheTagCollector` tags for inlined announcement bars so publish/unpublish purges edge-cached pages.
- `GET /_iikiti/popups/render/{slug}` returns `{ html, css }` with inline `<style>` tags stripped so the runtime applies CSS safely via `CSSStyleSheet.replaceSync()` / `document.adoptedStyleSheets`, and runs `EmbedConsentGateInterface` strictly after rendering/caching.
- `POST /_iikiti/popups/evaluate` and `POST /_iikiti/popups/beacon` enforce `Sec-Fetch-Site` same-origin checks and `Cache-Control: private, no-store`.
