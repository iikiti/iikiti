# GDPR / Privacy DSAR Orchestrator & Retention Policies

## Overview

iikiti separates **consent proof** (`consent-management`) from **personal data subject rights & retention orchestration**:

1. **Core Privacy SPI (`src/Privacy/`)**: `DataSubjectContributorInterface` (autoconfigured via `#[AutoconfigureTag('iikiti.privacy.data_subject_contributor')]`) and `DataSubjectContributorRegistry` allow Core CMS and every first-party or third-party plugin to declare personal data categories, export subject data, anonymize/erase subject data, and prune expired records on retention schedules.
2. **`iikiti-privacy-dsar` Plugin (`plugins/iikiti-privacy-dsar/`)**: Orchestrates GDPR Art. 15 (Access), Art. 20 (Portability), and Art. 17 (Erasure) workflows across all registered contributors, builds integrity-verified private ZIP export packages, enforces per-category retention policies, and records zero-PII compliance proof via `AuditRecorder`.

## Execution Order & Multi-Tenant Safety

- Contributors execute deterministically by `getExecutionPriority()` DESC: plugins run first (`>= 0`), `core.user` runs at `-100`, and `core.audit_log` runs last at `-200`.
- Site-scoped DSARs (`site_id > 0`) strictly filter plugin data by `site_id`. If a `User` has registrations on other sites or global (`site_id = 0`) roles, `core.user` strips only the target site's roles and memberships rather than deactivating or anonymizing the global `User`. Global (`site_id = 0`) DSARs require `ROLE_SUPER_ADMIN`.
- Public unauthenticated email intake (`POST /api/privacy/dsar/request`, `/verify`, `/download`) is fail-closed (`publicIntakeEnabled` defaults to `false`), returns generic `202 Accepted` responses without querying contributors synchronously, and never auto-expands an unauthenticated email into a global `User` account or sibling emails.

## CLI Commands

- `php bin/console iikiti:privacy:contributors:list` — list all registered contributors, priorities, and data categories.
- `php bin/console iikiti:privacy:dsar:process <request-uuid>` — process a verified/approved DSAR request synchronously.
- `php bin/console iikiti:privacy:retention:run [--site=] [--contributor=] [--dry-run]` — evaluate enabled retention policies and prune/anonymize expired data.

## Authoring a Plugin Contributor

Implement `iikiti\CMS\Privacy\DataSubjectContributorInterface` in your plugin's `src/Privacy/` directory. Because `#[AutoconfigureTag('iikiti.privacy.data_subject_contributor')]` is on the interface, Symfony automatically registers the service. Ensure `PrivacyDsarComplianceTest` passes whenever `plugin.json` declares `"privacy": { "handles_personal_data": true }`.
