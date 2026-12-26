# Consent & Third-Party Script Drift Scanner

The Consent & Third-Party Script Drift Scanner correlates three sources to detect undeclared cookies, browser storage keys, and external script/embed/connect origins introduced at runtime (e.g. GTM tags, embeds, or custom JS):

1. **Built-in PHP Live Rendered-Page Scanner (`LivePageConsentDriftScanner`):**
   - Runs isolated anonymous `SUB_REQUEST`s (saves/clears/restores `TokenStorageInterface`, pushes/pops `SiteRegistry`, uses `PublishedContentContext::runLiveOnly()`).
   - Inspects HTTP `Set-Cookie` headers, rendered HTML DOM (`<script>`, `<iframe>`, `<embed>`, `<object>`, `<link>`, `<img>`, `<style>` `@import`/`url()`, `<template>`), and inline `<script>` ASTs via `mck89/peast`.
2. **CSP Violation Telemetry Correlator (`CspDriftCorrelator`):**
   - Optionally correlates normalized origins from `iikiti-csp-reporting` (`CspViolationAggregator`), enforcing a minimum hit threshold (`driftCspMinHits`, default 3) and per-scan cap (`driftCspMaxNewPerScan`, default 50) against spoofed report spam.
3. **Optional Headless Playwright Probe (`PlaywrightConsentScanner`):**
   - When `driftHeadlessEnabled` is enabled and `playwright` is installed, runs `tools/consent-drift-probe.mjs` (capped at 10 pages, 20s per-page timeout, SSRF-validated via `UriHelper`). Gracefully skips otherwise.

## Baseline SPI

Combines all tagged `iikiti\CMS\Consent\ConsentBaselineProviderInterface` providers:
- `RegistryConsentBaselineProvider` (core `ConsentDeclarationRegistry`, filtered by site-active plugins).
- `ConsentManagementBaselineProvider` (optional, from `consent-management` when active).
- `CustomAllowlistBaselineProvider` (site-admin-approved exceptions from `content_health_consent_allowlist`).

## CLI & Scheduling

- Scheduled task: `ContentHealthConsentDriftTask` (daily, dispatches async `RunConsentDriftScanMessage` to `batch_processing` when `driftEnabled` is true).
- CLI command: `php bin/console iikiti:content-health:scan-consent-drift [--site=ID] [--headless] [--json]`.
