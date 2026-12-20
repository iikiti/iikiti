
## Cross-Entity Dependency & Impact Graph

Registers `FormReferenceContributor` and `FormEntityDescriptorResolver` (`sourceType`/`targetType`: `form`) to track confirmation redirect URLs (including DBAL-backed `form_confirmations`), `object_mappings`, and inbound form embeds/pipelines. `FormDefinitionAdminController::delete()` and `update()` (only on manual `active` -> `paused`/`archived` transitions; autosaves excluded) enforce HTTP `409 Conflict` impact guards with `?force=1`. The Admin UI displays a **Used By** modal and `BrokenReferencesBanner` via `@iikiti/ui`. See `docs/dependency-impact-graph.md`.
