# Brand Voice, Style Guide & Regulatory Claim Linter

Expansion to `iikiti-content-health` and `iikiti-ai-authoring` that enforces per-site brand voice, approved terminology, regulatory claims/disclaimers, and PII/secret hygiene across human-authored and AI-authored drafts.

## Architecture

To keep `iikiti-content-health` and `iikiti-ai-authoring` independently activatable, three thin SPI interfaces live in `src/Content/Compliance/`:

- `ContentTextExtractorInterface` (`#[AutoconfigureTag('iikiti.content.text_extractor')]`) — extracts `ContentTextSegment` entries from publishable objects (ships with `PageContentTextExtractor` for `Page` objects).
- `BrandVoiceGuardrailProviderInterface` — compiles a bounded (<= 2,500 chars) system-prompt guardrail block for `iikiti-ai-authoring` and lints AI-generated candidate trees before apply.
- `ToneConsistencyAnalyzerInterface` — optional on-demand LLM tone analysis implemented by `AiToneConsistencyService` in `iikiti-ai-authoring` (fail-closed on intranet sites and requires server-side PII-redacted text).

## Database Tables

Migration: `plugins/iikiti-content-health/migrations/Version20261227000001.php`.

- `content_health_style_guides` (`SITE_SCOPED`, `TableAuditPolicy::ENABLED`) — site + optional locale voice profile and heuristic thresholds.
- `content_health_glossary_terms` (`SITE_SCOPED`, `TableAuditPolicy::ENABLED`) — banned, preferred, and case-sensitive terminology rules.
- `content_health_regulatory_rules` (`SITE_SCOPED`, `TableAuditPolicy::ENABLED`) — prohibited claims and required disclaimers (scoped by locale, content type, and path prefix).
- `content_health_compliance_overrides` (`EXCLUDED`, `TableAuditPolicy::ENABLED`) — audited, hash-bound (`content_hash`), TTL-limited approval overrides.

## Configuration (Site Settings → Content Health)

| Setting | Default | Description |
| --- | --- | --- |
| `brandLintMode` | `advisory` | `advisory`, `strict` (gates `approve`/`publish_now`/`schedule`/`reschedule`/`publish_scheduled`), or `off`. |
| `brandLintPiiEnabled` | `true` | Detects payment cards (Luhn), US SSNs, IBANs (mod-97), and private keys/API tokens with zero-leakage masking. |
| `brandLintPiiFlagEmails` | `false` | Optional warning for email addresses. |
| `brandLintPiiFlagPhones` | `false` | Optional warning for phone numbers. |
| `brandLintAllowPiiOverride` | `false` | Whether PII errors may be overridden by `ROLE_SITE_MANAGER` / `ROLE_ADMIN`. |
| `brandLintAiToneEnabled` | `true` | Enables the on-demand AI tone consistency check when `iikiti-ai-authoring` supports JSON completions and intranet mode is off. |
| `brandLintOverrideTtlHours` | `24` | Expiration TTL (1–168 hours) for compliance overrides. |

## API Endpoints

### Admin API (`/api/admin/content-health`)
- `GET /style-guide`, `PUT /style-guide` (`ADMIN_ROLES`)
- `GET /glossary`, `POST /glossary`, `PUT /glossary/{id}`, `DELETE /glossary/{id}` (`ADMIN_ROLES`)
- `GET /regulatory-rules`, `POST /regulatory-rules`, `PUT /regulatory-rules/{id}`, `DELETE /regulatory-rules/{id}` (`ADMIN_ROLES`)
- `GET /compliance-overrides`, `POST /compliance-overrides` (`OVERRIDE_ROLES`: `ROLE_SITE_MANAGER`, `ROLE_ADMIN`, `ROLE_SYSTEM`)
- `POST /brand-lint/preview` (`ROLE_EDITOR`)

### Editor API (`/api/editor/content-health`)
Protected by `#[RequiresPlugin('iikiti-content-health')]`, site activation check, `MfaAuthenticationGate::allowsFullyAuthenticatedUser()`, write permission, and strict cross-site isolation:
- `POST /lint` — returns authoritative deterministic findings and canonical `contentHash`.
- `POST /tone-check` — server-side `PiiDetector::redact()` over both segments and style guide context before calling `ToneConsistencyAnalyzerInterface::analyze()`.

## Block Editor Experience

- **Sidebar Panel:** `Brand & Compliance` dockable panel with summary pills, one-click glossary replacements (`updateBlockContent`), one-click disclaimer insertion (`insertBlock`), and on-demand **Analyze Tone with AI**.
- **Canvas Badges:** Live debounced badges on blocks with compliance/style findings.
- **Pre-Publish Modal:** Unified WCAG 2.2 AA + Brand Compliance checklist with an audited override form for authorized roles on non-PII errors.

## Visual Pipelines

- **Trigger:** `content_health.brand_lint_blocked` — fires when strict compliance checks block an approval/publish transition. Emits sanitized counts, categories, and codes only (never raw PII).
- **Action:** `content_health.run_brand_lint` — runs deterministic linting on an object ID and outputs `passed`, `error_count`, `warning_count`, `has_pii_errors`, and `content_hash`.

## Audit Actions

- `health_style_guide_update`
- `health_glossary_update`
- `health_reg_rule_update`
- `health_brand_override`
- `health_ai_tone_check`
