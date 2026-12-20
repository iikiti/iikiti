# iikiti Experiments (`iikiti-experiments`)

Privacy-safe A/B testing and edge-compatible personalization for iikiti CMS.

## Features

- **Block-level & Page-level Experiments**: Test block variants via the `experiment_slot` Block Editor container or page-level variants (`swap` / `redirect`).
- **Personalization Rules**: Target visitors by `UserGroup`, BCP 47 `locale`, UTM attribution parameters, and soft-coupled e-commerce customer segments (`has_placed_order`, `order_count`, `lifetime_spend_minor`, `has_active_cart`, `has_active_subscription`).
- **Hybrid Edge-Compatible Delivery**: Anonymous edge-cached pages render the Control variant in SSR HTML and emit a strictly visitor-agnostic `#iikiti-experiments-config` JSON block + external ES module runtime (`experiments-runtime.js`), preserving CDN hit rates and CSP hash mode. Gated (`user_group` / `ecommerce`) variants are never embedded in anonymous HTML and evaluate server-side via `POST /_iikiti/experiments/evaluate` (`Cache-Control: private, no-store`).
- **Automatic `ConsentGateInterface` Enforcement**:
  - **Cookieless (unconsented / `Sec-GPC: 1`)**: Zero cookies, zero `localStorage`, ephemeral daily-salted bucketing, aggregate-only counters.
  - **Consented (`analytics` granted)**: First-party `iikiti_exp_id` cookie (90-day TTL, cleared immediately on revocation) for sticky cross-session assignment and multi-page conversion attribution.
- **Conversion Goals**: Form Submit (`FormSubmissionEvent::SUBMISSION_SUCCEEDED_AFTER`), CTA Click (delegated client beacon), Checkout Order (`OrderPlacedEvent`), and Page View.
- **Frequentist Statistics & Lifecycle**: Pooled two-proportion z-test, two-tailed p-value, 95% Wilson score confidence intervals, minimum sample size guardrail, Sample Ratio Mismatch (SRM) chi-squared alert, and manual Promote Winner with `AuditRecorder` logging.

## Installation & Configuration

1. Enable `iikiti-experiments` for a site via Admin → Plugins or `php bin/console iikiti:plugin:enable iikiti-experiments --site=<id>`.
2. Run migrations: `php bin/console doctrine:migrations:migrate`.
3. Schedule `php bin/console iikiti:experiments:sync-schedule` periodically to activate scheduled experiments, complete expired experiments, and prune expired deduplication keys.

## Admin API (`/api/admin/experiments`, `ROLE_SITE_MANAGER`)

- `GET /api/admin/experiments` — List experiments
- `POST /api/admin/experiments` — Create experiment
- `GET /api/admin/experiments/{id}` — Get experiment detail
- `PUT /api/admin/experiments/{id}` — Update experiment (paused/draft only)
- `DELETE /api/admin/experiments/{id}` — Delete draft/archived experiment
- `POST /api/admin/experiments/{id}/transition` — Transition lifecycle status
- `POST /api/admin/experiments/{id}/promote-winner` — Promote winning variant
- `GET /api/admin/experiments/{id}/report` — Statistical report + daily rollups + SRM + consent breakdown
- `GET /api/admin/experiments/segments-catalog` — Available `UserGroup`, UTM, locale, and active e-commerce segment fields
