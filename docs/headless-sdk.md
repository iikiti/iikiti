# Headless TypeScript SDK & Visual Editing Bridge

The iikiti monorepo provides four publishable packages under `packages/*`:

- **`@iikiti/sdk`** — zero-dependency typed REST/GraphQL client, `postMessage` visual editing bridge (`iikiti.bridge.v1`), CSS/URL sanitizers (`@iikiti/sdk/styles`), and Standard Webhooks HMAC-SHA256 verifier (`@iikiti/sdk/webhooks`).
- **`@iikiti/svelte`** — Svelte 5 block renderers (`IikitiBlocks`, `IikitiBlock`, `IikitiVisualEditing`) and SvelteKit preview handler (`@iikiti/svelte/sveltekit`).
- **`@iikiti/astro`** — Zero-JS-by-default Astro 4/5 block renderers and `createAstroStaticPaths` helper (`@iikiti/astro/static-paths`).
- **`@iikiti/next`** — Next.js App Router React Server Components, `IikitiLivePreview` client island, `createDraftModeHandler`, and `createRevalidateHandler` (`@iikiti/next/server`).

## Quick Start

```ts
import { createIikitiClient } from '@iikiti/sdk';

const client = createIikitiClient({
  baseUrl: 'https://cms.example.com',
  token: process.env.IIKITI_DELIVERY_TOKEN,
  defaultLocale: 'en',
});

const page = await client.getContentByPath('about', { include: ['assets'] });
```

## Visual Editing Bridge (`iikiti.bridge.v1`)

1. Configure `previewOrigins` and `previewUrlTemplate` in **Delivery Settings** (`PUT /api/site/{siteId}/delivery-settings`).
2. Load your preview route using the canonical signed token format `prv_<tokenId>.<expiration>.<hash>` sent via `Authorization: Bearer prv_...` or `X-Iikiti-Preview-Token` to `GET /api/delivery/v1/preview`.
3. Mount `IikitiVisualEditing` (Svelte/Astro) or `IikitiLivePreview` (Next.js) with your exact CMS origin. When opened inside iikiti Studio's sandboxed iframe, `postMessage` validates both `event.origin` and the per-session 128-bit `sessionNonce`. When opened standalone (`window.self === window.top`), an isolated Shadow DOM toolbar deep-links back to iikiti Studio.
4. In non-preview production builds, `getEditAttributes()` returns `{}` for zero `data-iikiti-*` HTML footprint.

## Workspace Scripts

```bash
bun run sdk:typecheck
bun run sdk:build
bun run sdk:test
```
