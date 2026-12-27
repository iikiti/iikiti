# Translation Management & Localization Workflows (`iikiti-translation`)

Opt-in site-scoped operational translation management plugin built on iikiti's BCP 47 localization (`docs/localization.md`), `LocalizedValue` properties, per-locale block trees, and `TranslationJob` core entity.

## Features
- **Coverage & Drift Dashboard (`/translations`):** Tracks per-object, per-locale status (`missing`, `draft`, `in_review`, `current`, `drifted`) in `translation_locale_states` and updates automatically on Symfony Workflow `completed` publish transitions.
- **Side-by-Side On-Page Editor:** Toolbar button (**Translate**) opens a unit-aligned source/target drawer with inline TM fuzzy matches, Glossary Do-Not-Translate (DNT) warnings, AI draft button, and save/review/publish actions.
- **Translation Memory & Glossary:** Site-scoped (with global `site_id = 0` read fallback) TM using exact normalized SHA-256 hash + PostgreSQL `pg_trgm` fuzzy similarity search, plus per-site DNT/terminology rules.
- **XLIFF 2.1 & JSON Exchange:** XXE-hardened `XMLReader` codec (rejects non-UTF-8/BOM ambiguity, `DOC_TYPE`, and `ENTITY_REF` nodes; 10 MB / 10,000 unit caps) and versioned JSON envelope with dry-run drift checks and draft-only apply.
- **AI-Assisted Draft Translation:** Reuses `iikiti-ai-authoring`'s multi-provider LLM setup via `AiTranslationProviderInterface`. Note: `iikiti-translation` is `scope: site` while `iikiti-ai-authoring` is `scope: application`. Fail-closed on intranet sites, short-circuits exact 100% TM hits, writes strictly to draft storage, and supports routing into editorial review.
- **Modular Connectors:** Separate opt-in provider plugins `iikiti-translation-deepl` and `iikiti-translation-crowdin` implement `TranslationConnectorInterface` and `TranslationJobProviderInterface`.

## CLI Commands
```sh
php bin/console iikiti:translation:scan-drift --site=1 [--json]
```

## Registered Audit Actions, Outbound Channels & Visual Pipelines
- **Audit actions:** `translation_drift_scan`, `translation_ai_draft`, `translation_xliff_export`, `translation_xliff_import`, `translation_tm_upsert`, `translation_glossary_update`, `translation_connector_sync`.
- **Outbound channel:** `ai_draft_translation` (application-level AI Authoring LLM provider).
- **Pipeline triggers:** `translation.drift_detected`, `translation.job_completed`, `translation.import_applied`.
- **Pipeline actions:** `translation.create_job`, `translation.ai_draft`.
