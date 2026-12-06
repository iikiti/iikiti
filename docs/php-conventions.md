# PHP 8.5 Conventions (`iikiti/cms`)

`iikiti/cms` targets **PHP 8.5+**. Follow these conventions across `src/` and `plugins/`:

## 1. URL & URI Handling (`Uri\WhatWg\Url`, `Uri\Rfc3986\Uri`, `UriHelper`)
- **Never** use `parse_url()` or `filter_var(..., FILTER_VALIDATE_URL)` in `src/` or `plugins/`. Enforced by `NoParseUrlRule`, `NoFilterValidateUrlRule` (`phpstan.neon`), and `tests/Url/UrlComplianceTest.php`.
- Prefer `iikiti\CMS\Url\UriHelper` for absolute authority URL validation, internal-path open-redirect checks, web-link sanitization, origin/host extraction, and relative URL resolution.
- For SSRF-sensitive outbound URLs, always evaluate IP/host policies against `UriHelper::extractNormalizedHost(..., stripIpv6Brackets: true, stripTrailingDot: true)` and dispatch using canonical `Url::toAsciiString()`.

## 2. Immutability & Return-Value Safety (`clone($this, [...])`, `#[\NoDiscard]`)
- Use PHP 8.5 `clone($this, [...])` for immutable `with*()` / `without*()` methods on `readonly` value objects (after verifying `__construct()` does not perform validation/normalization that cloning would bypass).
- Annotate pure `with*()` methods, security sanitizers, signature verifiers, and SSRF validators with `#[\NoDiscard]`. Because PHP 8.5 does not propagate `#[\NoDiscard]` from interfaces at runtime, annotate both the interface and concrete implementations.

## 3. Secret Redaction (`#[\SensitiveParameter]`)
- Annotate secret/token/key parameters with `#[\SensitiveParameter]` on every concrete implementation and internal helper callee across the secret boundary (attributes do not propagate from interfaces).

## 4. Standard Library & Internationalization
- Prefer `array_first()` / `array_last()` (PHP 8.5) over value-only `reset()`, `end()`, `array_key_first()`, and `array_key_last()`.
- Prefer `array_any()` / `array_find()` (PHP 8.4) for pure predicate loops where matched elements cannot be `null`.
- Use `\DateTimeImmutable::createFromTimestamp()` (PHP 8.4) for UTC epoch timestamps.
- Use `LocaleTag::isRightToLeft()` / `LocaleFormatter::getTextDirection()` (PHP 8.5 `\Locale::isRightToLeft()`) and `LocaleFormatter::formatList()` (PHP 8.5 `\IntlListFormatter`).
- Use the pipe operator (`|>`) only for clean ≥3-stage unary pipelines in new code; avoid mass retrofits.

## 5. HTML5 / XML DOM & Partitioned Cookies (CHIPS)
- Use `Jimbo2150\CssIndexedDom\IndexedHtmlDocument` for multi-query HTML5 documents, raw `\Dom\HTMLDocument` for single-pass tree-walking sanitizers, and `\Dom\XMLDocument` for strict SVG/XML parsing.
- Gate CHIPS `Partitioned` cookie attributes on `$request->isSecure()` (`Secure` + `Path=/` required by browsers).
