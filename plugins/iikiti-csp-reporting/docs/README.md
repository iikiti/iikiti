# iikiti CSP Reporting (`iikiti-csp-reporting`)

Collects browser Content-Security-Policy violation reports and aggregates normalized third-party origin telemetry for security review and automated consent drift correlation.

## Ingestion Endpoint

- `POST /api/internal/csp-reports` (unauthenticated, rate-limited via `core:csp-reports`: 30 req / 60s per IP, max payload 32 KiB).
- Supports **legacy CSP2** (`{"csp-report": {...}}` or flat JSON object) and **W3C Reporting API v1** (`application/reports+json` array of `{"type": "csp-violation", "body": {...}}`, capped at 20 items per batch).
- Derives `site_id` strictly from `SiteRegistry` (never trusting `document-uri` host).
- Normalizes `blocked_origin` and `document_path`, computes `fingerprint`, and drops browser-extension noise schemes (`chrome-extension`, `moz-extension`, `safari-extension`, `about`, `blob`, etc.).

## Response Headers

- `CspReportingDirectiveContributor` emits `report-uri /api/internal/csp-reports` and `report-to csp-endpoint`.
- `CspReportingEndpointsSubscriber` emits `Reporting-Endpoints: csp-endpoint="https://<host>/api/internal/csp-reports"` on HTTPS 2xx/3xx non-profiler responses.

## Admin Aggregation API

- `GET /api/admin/csp-reports/summary?days=7` (`ROLE_ADMIN`)
- `GET /api/admin/csp-reports/origins?days=7&minHits=1&limit=100` (`ROLE_ADMIN`)
