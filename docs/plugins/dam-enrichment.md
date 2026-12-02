# AI DAM Enrichment Processor (`iikiti-dam-enrichment`)

`iikiti-dam-enrichment` is an optional, first-party opt-in plugin (`scope: application`, `activation_mode: opt_in`) implementing `DigitalAssetProcessorInterface` (`ai_dam_enrichment`). It automatically generates localized WCAG 2.2 alt text, descriptions, normalized tags, and hybrid OCR text for uploaded images and PDFs, routing every AI proposal through the **Workflow Task Inbox** (`dam-enrichment-review`) before updating the asset.

## Features

- **Localized WCAG 2.2 Alt Text & Descriptions:** Generates concise (`<= 150` chars) factual `default_alt` and `description` `LocalizedValue` translation maps for target BCP 47 locales derived from the asset's granted Sites (falling back to Application locales, or explicit plugin overrides).
- **Normalized Tags:** Suggests descriptive tags normalized via `DigitalAssetTag::slugify()` in a configurable namespace (default `asset`).
- **Hybrid OCR (PDFs & Images):**
  - PDFs with an existing text layer (`>= scannedPdfMinChars`) skip OCR and pass a bounded excerpt to the AI prompt.
  - Scanned PDFs render pages via `pdftoppm` and run **local `tesseract`** by default, or **Vision LLM OCR** when `ocrMode = vision_llm`.
  - Raster images support local `tesseract` or multimodal Vision LLM OCR.
- **Workflow Task Inbox Review:** Stages all outputs in `dam_enrichment_proposals` and creates a durable `dam-enrichment-review` workflow instance with **Approve**, **Approve & Publish**, and **Reject** transitions, plus a side-by-side `/dam-enrichment/review/:id` editor.
- **Optional Publish Gate:** When `requireReviewBeforePublish` is enabled, `EnrichmentPublishGuard` (`DigitalAssetPublishGuardInterface`) blocks setting `visibility = public` (`409 Conflict`) while an active enrichment review is pending.

## Installation & Activation

1. Enable the plugin and run migrations + workflow sync:

```sh
php bin/console iikiti:plugin:enable iikiti-dam-enrichment
php bin/console doctrine:migrations:migrate --no-interaction
php bin/console iikiti:workflow:sync-definitions
php bin/console cache:clear
```

2. Configure the AI provider in **Admin → AI DAM Enrichment** (`/dam-enrichment`, requires `ROLE_SUPER_ADMIN` + Sudo Mode) or via environment variables:

| Variable | Default | Purpose |
| --- | --- | --- |
| `DAM_ENRICHMENT_PROVIDER` | `openai` | Provider (`openai`, `gemini`, `ollama`). |
| `DAM_ENRICHMENT_ENDPOINT` | *(preset)* | Custom OpenAI-compatible, Gemini, or Ollama base URL. |
| `DAM_ENRICHMENT_MODEL` | *(preset)* | Vision/multimodal model (`gpt-4o-mini`, `gemini-2.5-flash`, `llava`). |
| `DAM_ENRICHMENT_API_KEY` | *(empty)* | Fallback API key when not stored in encrypted `SecretsApi`. |
| `DAM_ENRICHMENT_TIMEOUT_SECONDS` | `30` | HTTP request timeout (`5..120` seconds). |
| `DAM_ENRICHMENT_ALLOW_PRIVATE_ENDPOINTS` | `false` | Set `true` to permit `http://` or loopback/LAN endpoints (e.g. Ollama). |

3. Enable the seeded `ai-dam-enrichment` asset workflow definition under **Workflows → Definitions** when ready to process uploads automatically.

## CLI Diagnostics

```sh
php bin/console iikiti:dam-enrichment:status
```

## Admin API Endpoints

- `GET/PUT /api/admin/plugins/iikiti-dam-enrichment/config` (`ROLE_SUPER_ADMIN`; `PUT` requires Sudo Mode)
- `POST /api/admin/plugins/iikiti-dam-enrichment/test` (`ROLE_SUPER_ADMIN` + Sudo Mode)
- `GET /api/admin/plugins/iikiti-dam-enrichment/proposals` (`ROLE_ADMIN`, scoped by `DigitalAssetAccessPolicy`)
- `GET/PUT /api/admin/plugins/iikiti-dam-enrichment/proposals/{id}`
- `GET /api/admin/plugins/iikiti-dam-enrichment/proposals/by-instance/{instanceId}`
- `POST /api/admin/plugins/iikiti-dam-enrichment/assets/{assetId}/enrich`
