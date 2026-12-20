# Unified Visual Pipelines System

`iikiti` ships a first-class, **typed-socket DAG Pipelines system** inspired by 3D shader/compositor node graphs. A **Trigger** feeds an arbitrary Directed Acyclic Graph of **Actions**, **Conditions/Gates**, **Data Utilities**, and **Flow-Control (Splitter/Combiner/Merge)** nodes connected via color-coded, type-checked input and output sockets.

## Execution Modes

| Mode | Runtime | Use Cases |
|---|---|---|
| `interactive` | `InteractivePipelineRunner` + `PipelineSessionStorage` (session-only, never persists OTP/secrets to DB) | Login & MFA progression (`core.login_mfa`), multi-page forms (`iikiti-forms`), checkout wizards (`iikiti-ecommerce-checkout`) |
| `async` | `AsyncPipelineDispatcher` → `pipelines_async` Messenger transport → `ExecutePipelineRunHandler` | Form notifications, webhooks, CRM/Chat/Accounting connectors, CDN purges, e-commerce order lifecycle, DSAR fulfillment |
| `frontend` | CSP-safe, zero-`eval` browser runtime (`assets/js/pipeline-runtime.ts`) reading `/api/pipelines/frontend-manifest` | Cart add/remove, form start, first user interaction, scroll depth, consent-gated storage/analytics, UI toasts/modals |

> **Boundary with `src/Workflow/`:** `src/Workflow/` (Symfony Workflow) remains dedicated to long-lived stateful entity lifecycles (`content_publishing*`) and human-task approval inboxes. Pipelines bridge into `src/Workflow/` via `core.workflow.transitioned`, `core.workflow.task_assigned`, `core.workflow.apply_transition`, and `core.workflow.start_instance`.

## Built-In Utility, Flow-Control & Conditional Gate Nodes

Available consistently across `interactive`, `async`, and `frontend` modes:

- **Conditions & Gates:** `core.condition.if`, `core.condition.switch`, `core.condition.gate` (**continue**, **stop silently** without triggering retries/alerts, or **throw structured error**), `core.condition.consent_check` (`ConsentGateInterface`), and `core.flow.stop`.
- **String Utility (`core.util.string`):** `concat`, `template`, `split`, `join`, `replace`, `regex_extract` (ReDoS-bounded), `trim`, `lower`, `upper`, `slugify`, `truncate`, `url_encode`, `base64_encode`/`decode`.
- **Number Utility (`core.util.number`):** `add`, `subtract`, `multiply`, `divide` (div-by-zero guarded), `modulo`, `round`, `floor`, `ceil`, `abs`, `min`, `max`, `clamp`, `format_number`, `format_currency`.
- **Array Utility (`core.util.array`):** `filter`, `map_field`/`pluck`, `find`, `slice`, `sort`, `unique`, `flatten`, `concat`, `length`, `includes`, `first`, `last`.
- **Splitter & Combiner:** `core.flow.split` (capped at 500 items `async` / 100 items `interactive`/`frontend`; nested splits prohibited by `PipelineGraphCompiler`) and `core.flow.combine` (`collect_list`, `merge_object`, `join_string`, `sum`, `count`).

## Ownership, Locking & Security Invariants

- **Pipeline-level locks:** `deletable`, `editable`, `disableable`, `duplicatable`.
- **Node-level locks:** `lockedDelete`, `lockedEdit`, `lockedConnections`, `lockedPosition`.
- **Edge-level locks:** `locked: true` (prevents wiring around security gates such as `core.mfa.proof_gate`).
- **MFA Proof Gate Validator:** `MfaPipelineProofValidator` verifies via graph path exploration that no path reaches `core.auth.complete_session` without passing through `core.mfa.proof_gate`.
- **Secret Hygiene:** `PipelineGraphCompiler` rejects raw plaintext secrets in `secretReferenceFields` (must use `cred:<id>`, `account:<id>`, or `secret:<id>`). `PipelinePayloadRedactor` masks sensitive keys/sockets before persisting `pipeline_runs` / `pipeline_run_steps`.
- **Multi-Tenant Isolation:** `ExecutePipelineRunHandler` establishes `SiteRegistry::pushSite()` and `PublishedContentContext::runLiveOnly()` inside `try/finally`. Site-scoped pipelines with matching `definition_key` shadow global (`site_id = 0`) defaults.

## Visual Editor & Dual Access

- **Global Admin Section:** `#/pipelines` (`assets/svelte/admin/routes/Pipelines.svelte`) with App (Global) vs Site scope switcher, grouping by **Plugin**, **Action**, or **Category**, and a custom zero-dependency Svelte 5 3D-modeler-style grid canvas (`PipelineCanvas.svelte`).
- **Contextual Embedding:** Import `PipelineLinkCard` from `@iikiti/admin` to embed direct pipeline editor links inside any feature or plugin admin screen, paired with `PipelineContextLinkProviderInterface`.

## Plugin Developer Guide

Plugins register triggers, actions, custom socket types, built-in pipelines, graph validators, and context links via Symfony `#[AutoconfigureTag]` interfaces in `src/Pipeline/Contract/`:

- `PipelineTriggerProviderInterface` (`iikiti.pipeline.trigger_provider`)
- `PipelineActionProviderInterface` (`iikiti.pipeline.action_provider`)
- `PipelineSocketTypeProviderInterface` (`iikiti.pipeline.socket_type_provider`)
- `PipelineDefinitionProviderInterface` (`iikiti.pipeline.definition_provider`)
- `PipelineGraphValidatorInterface` (`iikiti.pipeline.graph_validator`)
- `PipelineContextLinkProviderInterface` (`iikiti.pipeline.context_link_provider`)

## Advanced Form Extensions (`iikiti-forms`)

`FormPipelineProvider` (`plugins/iikiti-forms/src/Pipeline/FormPipelineProvider.php`) registers:

- **Triggers (`ASYNC`, `PUBLIC`):** `forms.draft_saved`, `forms.draft_resumed`, `forms.payment_completed`, `forms.payment_failed`.
- **Action (`ASYNC`):** `forms.generate_pdf` (`GenerateFormPdfActionHandler`) accepting `submission` (`core.form_submission`) and returning `{ document_uuid, template_key, filename, size_bytes, sha256 }` (never raw tokens or PDF bytes).
- **Interactive Snapshot/Resume:** `InteractivePipelineRunner::snapshotState()` and `resumeFromSnapshot()` persist and restore `PUBLIC` interactive form pipelines across sessions via `form_drafts`. See `plugins/iikiti-forms/docs/advanced-extensions.md`.
