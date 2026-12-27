# AI Prompt Page & Block Authoring (`iikiti-ai-authoring`)

`iikiti-ai-authoring` is an **opt-in**, first-party Symfony bundle plugin that fulfills iikiti's **AI Prompt Site Building** vision. It generates or refactors valid block trees from natural-language prompts directly into a **draft** — **never auto-publishing**.

## Features

- **Multi-provider LLM support:** OpenAI, Google Gemini, Anthropic (Claude, with forced `emit_block_layout` tool-use JSON), and local Ollama.
- **Grounded in iikiti's architecture:**
  - Active site-filtered `BlockTypeRegistry` schemas (`CoreBlockTypeProvider` + active plugin block types).
  - Active theme CSS custom properties (`--forma-*` / `--ik-*`), supported safely via `BlockRenderer::normalizeCssValue()` so AI-generated blocks adapt automatically to light and dark mode.
  - Compact catalog of site-accessible **Synced Reusable Blocks** (`synced_component`), excluding self and transitive ancestors when editing a `reusable_block`.
- **Server-side validation & bounded self-repair:** Every generated layout is normalized against active schemas, validated via `RootContainerRule`, `BlockTreeValidatorInterface`, and `ContextAwareBlockTreeValidatorInterface` (including `SyncedComponentTreeValidator`), and sanitized via `BlockTreeSanitizer` / `RichTextSanitizer`. Up to 2 automatic self-repair attempts feed exact violations back to the model.
- **Preview, diff & pre-apply checkpoint:** Returns a sandboxed HTML preview (`RevisionPreviewRenderer`, `<iframe sandbox="">`) and structured diff (`BlockTreeDiffer`). Applying a proposal automatically creates a `RevisionKind::Checkpoint` (for non-localized targets) and saves **only to draft**.

## Activation & Configuration

1. Enable the opt-in plugin:
   ```bash
   php bin/console iikiti:plugin:enable iikiti-ai-authoring
   ```
2. Open **Admin → AI Authoring** (`/ai-authoring`, requires `ROLE_SUPER_ADMIN`).
3. Toggle **Enable AI Page & Block Authoring**, select a provider (**OpenAI**, **Google Gemini**, **Anthropic (Claude)**, or **Ollama**), enter an API key (stored encrypted via `SecretsApi`, or fall back to `OPENAI_API_KEY` / `GEMINI_API_KEY` / `ANTHROPIC_API_KEY`), and click **Test Connection**.
4. For self-hosted private-network endpoints (beyond Ollama loopback `127.0.0.1` / `::1` / `localhost`), set `AI_AUTHORING_ALLOW_PRIVATE_ENDPOINTS=1` in your environment.

## On-Page Block Editor Walkthrough

1. Open any editable Page, Template, Site Home, or Reusable Block with `?edit`.
2. Click **AI Author** in the top toolbar, or right-click any block and choose **Refactor with AI…** / **Generate section with AI…**.
3. Choose a mode (**Append to region**, **Replace region**, or **Refactor selected block**), enter a prompt, and click **Generate Preview**.
4. Inspect the **Visual Preview** and **Structured Diff** tabs, optionally enter a refinement note and click **Regenerate**, or click **Apply to Draft (creates checkpoint)**.
5. The editor cancels any pending autosave, updates the Yjs CRDT in a single transaction, broadcasts the new draft version to connected peers, and leaves publication under human editorial control.

## API Reference

All endpoints require the `iikiti-ai-authoring` plugin to be enabled:

| Method & Path | Access | Purpose |
|---|---|---|
| `POST /api/editor/ai-authoring/generate` | Authenticated + MFA + target `write` ACL | Generate/refactor candidate tree, diff, sandboxed preview HTML, and single-use `proposalId`. |
| `POST /api/editor/ai-authoring/apply` | Authenticated + MFA + target `write` ACL + `If-Match` + `X-Editor-Lock-Token`/`X-Editor-Tab-Id` | Create pre-apply checkpoint (non-localized targets) and save validated candidate tree to **draft only**. |

## Brand Voice & Compliance Integration

When `iikiti-content-health` is active for a site, `AiAuthoringService` automatically injects the site's compiled style guide, terminology glossary, and regulatory guardrails into `LayoutPromptBuilder` system prompts, runs post-generation compliance linting on proposals (`complianceFindings`), and exposes `AiToneConsistencyService` (`ToneConsistencyAnalyzerInterface`) for on-demand, PII-redacted tone checks (fail-closed on intranet sites). See `plugins/iikiti-content-health/docs/brand-compliance-linter.md`.
| `GET /api/admin/ai-authoring/config` | `ROLE_SUPER_ADMIN` | Fetch redacted configuration (never exposes raw API key). |
| `PUT /api/admin/ai-authoring/config` | `ROLE_SUPER_ADMIN` | Update provider, model, endpoint, guardrails, and encrypted API key. |
| `POST /api/admin/ai-authoring/test-connection` | `ROLE_SUPER_ADMIN` | Verify provider connectivity. |
