# Content Health (`iikiti-content-health`)

The **`iikiti-content-health`** first-party plugin (`plugins/iikiti-content-health/`, `activation_mode: default_on`, `scope: site`) provides proactive content governance across four pillars:

## 1. Pre-Publish WCAG 2.2 AA Checks

- **Client-side block editor engine** (`assets/editor/wcag/*`):
  - **Heading-level skips & empty headings** (WCAG 1.3.1 / 2.4.6)
  - **Missing DAM alt text** honoring `content.decorative` and `source.defaultAlt` (WCAG 1.1.1)
  - **Computed color contrast** against active theme CSS custom properties (e.g., `forma-2026` light/dark tokens) with translucent ancestor alpha compositing (WCAG 1.4.3)
  - **Empty interactive elements** (buttons, links, linked images, multiple `<nav>` landmarks) (WCAG 2.4.4 / 4.1.2)
  - **Form label associations** (`iikiti-forms` input/textarea/select/range/checkbox/radio labels and fieldset legends) (WCAG 1.3.1 / 3.3.2)
- **Enforcement modes** (Site Settings → Content Health → `wcagMode`):
  - `advisory` (default): opens a pre-publish checklist modal with jump-to-block links and "Publish Anyway".
  - `strict`: blocks publishing on `error`-severity AA findings both in the editor modal and server-side via `ContentHealthPrePublishCheck` (`PrePublishCheckInterface`, HTTP 422).
  - `off`: disables pre-publish checks.

## 2. Scheduled Broken-Link Scanner

- Scans live **Pages**, **Reusable Blocks**, **Navigation Menus**, and **Custom Content Entries** under `SiteRegistry::pushSite()` + `PublishedContentContext::runLiveOnly()`.
- **Internal links** are verified in-process via `InternalLinkChecker` (zero HTTP calls).
- **External links** are verified via `ExternalLinkChecker` with strict SSRF protection (`UriHelper::parseAbsoluteAuthorityUrl`, ports 80/443 only, private/reserved/CGNAT/IPv4-mapped IPv6 blocking, DNS resolution with IP pinning, `max_redirects: 0` with manual 3-hop SSRF re-validation, and `HEAD` → streamed `GET` fallback).
- Scheduled via `ContentHealthLinkScanTask` (`#[AsPeriodicTask('1 hour', schedule: 'default')]`) + `RunLinkScanMessageHandler`.
- CLI: `php bin/console iikiti:content-health:scan-links [--site=ID] [--scope=all|internal|external]`

## 3. Content Staleness & Review-Cadence Policies

- Configure site-wide defaults (`defaultReviewCadenceDays`), per-content-type / path-prefix rules (`ContentHealthReviewPolicy`), and per-page editor overrides (`Content Health` settings tab).
- `ContentStalenessEvaluator` evaluates live `content_publishing_states` with a `LEFT JOIN content_health_review_states` (covering pre-existing live content) and starts durable `content-staleness-review` workflow instances so overdue items appear in the **Workflow Task Inbox** (`/workflows/tasks`) with transitions:
  - **Confirm Still Current** (`confirm_current`): resets `last_reviewed_at` and recalculates `next_review_due_at`.
  - **Flag for Update** (`request_update`): advances `next_review_due_at` by `updateRequestedCooldownDays` (default 14 days).
  - **Archive Content** (`archive_content`): archives the content via `ContentPublishingManager`.
- CLI: `php bin/console iikiti:content-health:check-staleness [--site=ID] [--dry-run]`

## 4. Same-Domain Referrer 404 Monitor (Low-Priority, DoS/DDoS-Hardened)

- Passively records 404 hits whose `Referer` is on the same site domain **and** resolves in-process to a valid non-404 page/route (`InternalNotFoundMonitorSubscriber` + `InternalNotFoundMonitorService`).
- **DoS/DDoS protection**: fast in-memory rejection in `KernelEvents::RESPONSE`; cache-backed per-IP rate limit (default 5/min), per-site surge circuit breaker (default 30/min → 5-minute silent cooldown), 60-second per-pair deduplication cooldown, 5-minute cached in-process referrer validation (zero self-HTTP calls), 500-row LRU cap, and daily retention pruning (`ContentHealthNotFoundPruneTask`).
- **Non-intrusive**: never creates Workflow Task Inbox items, notifications, urgent banners, or per-hit audit logs; surfaced passively under **Content Health → Visitor 404s (Low Priority)**.

## 5. Brand Voice, Style Guide & Regulatory Claim Linter

- Site-scoped style guides, terminology glossaries, regulatory claim/disclaimer rules, deterministic PII & secret detection with zero-leakage masking, hybrid inline + optional AI tone checks, `iikiti-ai-authoring` prompt guardrail injection, and optional `strict` Editorial Workflow approval gates with audited hash-bound overrides.
- See [brand-compliance-linter.md](./brand-compliance-linter.md) for full details.

## Admin API Endpoints (`/api/admin/content-health/*`)

- `GET /summary`
- `GET /broken-links`, `POST /broken-links/{id}/{ignore|reopen}`
- `GET /scans`, `POST /scans`
- `GET /policies`, `POST /policies`, `DELETE /policies/{id}`
- `GET /staleness`, `POST /staleness/evaluate`
- `GET /not-found`, `POST /not-found/{id}/{ignore|reopen|resolve}`, `DELETE /not-found`
- `POST /wcag/analyze`

## Cross-Entity Dependency & Impact Graph

`ContentHealthAdminController::summary()` now includes `openBrokenReferences` from the core `entity_references` index alongside open broken links and 404 issues. See `docs/dependency-impact-graph.md`.
