# Consent Management Platform (v2)

The Consent Management plugin (`plugins/consent-management`) provides a full-featured, leak-proof Consent Management Platform (CMP) for iikiti:

- **Stylable & Modifiable Front-End Banner**: Svelte 5 banner/preferences UI driven by scoped CSS custom properties (`--iikiti-cmp-*`), 5 layout presets (`bar-bottom`, `bar-top`, `modal-center`, `box-bottom-left`, `box-bottom-right`), WCAG 2.2 AA accessibility, anti-dark-pattern equal-prominence warnings, and zero inline `style="..."` or `on*` attributes (preserving edge CSP hash mode).
- **Server-Side & Client-Side Blocking**:
  - `ConsentResponseFilter` (`ResponseFilterInterface`, priority `-50` in `OutputParser`) neutralizes non-consented `<script src>`, `<link rel="preconnect|dns-prefetch|preload">`, and `<iframe>` elements into inert elements / `<template>` placeholders with a deterministic anonymous SSR default (preserving CDN edge caching).
  - `ConsentCookieEnforcementSubscriber` (`kernel.response` priority `-900`) strips non-consented `Set-Cookie` headers across all response types while allowlisting strictly necessary cookies (`PHPSESSID`, `REMEMBERME`, `iikiti_consent_sid`, CSRF, and declared `necessary` cookies).
  - `ConsentCspDirectiveContributor` (`CspDirectiveContributorInterface`) contributes deduplicated `script-src`/`frame-src`/`connect-src` origins for enabled services on the active site.
- **Embedded Content Gating**: Integrates with `plugins/iikiti-embeds` (`EmbedConsentGateInterface` applied strictly *after* `@cache.database` retrieval, plus `iikiti_consent_embed()` in `video_embed.twig`) for YouTube, Vimeo, X/Twitter, Bluesky, Reddit, Google Maps, and arbitrary iframes, supporting per-instance ("Load once") and per-service ("Always allow") unlock.
- **Regional Legal Frameworks (Country + State/Province)**: Resolves CDN geo headers (`CF-IPCountry`/`CF-Region-Code`, CloudFront, Fastly, `X-Geo-*`) or env fallback to EU/EEA `gdpr` (FR 180d TTL), `uk_gdpr`, `fadp`, `lgpd`, `pipeda`, Quebec `ca_qc`, and US states (`us_ca`, `us_va`, `us_co`, `us_ut`, `us_ct`, `us_nat`) with mandatory `Sec-GPC: 1` honoring.
- **Google Consent Mode v2 & Native IAB GPP / TCF v2.2 / USP**:
  - Deterministic `<head>` stub installs `gtag('consent', 'default', ...)` (Basic default, optional Advanced toggle) and `__gpp`, `__tcfapi`, `__uspapi` stubs.
  - Canonical PHP + TypeScript bit-packing codecs for GPP Header, `tcfeuv2` (gated behind configured `tcf_cmp_id > 0` + `php bin/console iikiti:consent:sync-gvl`), `usnat`, `usca`, `usva`, `usco`, `usut`, `usct`, and legacy `1YNN`/`1YYN`/`1---` USP strings.
- **Multi-Site Consent Groups & Cross-Device Sync**:
  - Stateful web endpoints (`/_privacy/bootstrap`, `/_privacy/consent`, `/_privacy/receipt/{proofToken}`, `/_privacy/sync-token`, `/_privacy/sync-redeem`, `/_privacy/leak-report`) under the `main` firewall for authenticated cross-device sync (with `ConsentLoginMergeSubscriber` guarded on `main` + `User`), plus stateless `/api/privacy/*` for API/headless clients. All emit `Cache-Control: private, no-store`.
  - Cross-subdomain cookie domain support (`.example.com`) and cookieless link-decorated single-use tokens (`?iikiti_cs=<token>`, stripped via `history.replaceState`) for distinct domains in a `ConsentGroup`.
- **Multi-Layer Leak Auditor**:
  - **Layer 1**: PHP static/HTTP/DOM/cookie/plugin-manifest auditor (`ConsentLeakAuditorService`, `POST /api/admin/privacy/leak-audit/scan`).
  - **Layer 2**: Opt-in sampled client-side runtime leak monitor (`assets/consent-leak-monitor.js` -> `POST /_privacy/leak-report`).
  - **Layer 3**: CLI `php bin/console iikiti:consent:audit-leaks --site=1 [--headless] [--fail-on=high]` with optional Playwright runner (`plugins/consent-management/tools/headless-leak-audit.mjs`).

## Plugin Developer Compliance Requirements

All plugins setting non-necessary cookies, using browser storage, loading third-party scripts, or rendering external embeds MUST:
1. Declare a `privacy` block in `plugin.json` and/or implement `iikiti\CMS\Consent\ConsentDeclarationProviderInterface`.
2. Check server-side consent via `iikiti\CMS\Consent\ConsentGateInterface`.
3. Wrap third-party embed markup via `iikiti\CMS\Consent\EmbedConsentGateInterface` (after caching) or `iikiti_consent_embed()` in Twig.

Enforced automatically by `tests/PHPStan/NoUndeclaredPluginCookieRule.php` and `tests/Consent/ConsentComplianceTest.php`.
