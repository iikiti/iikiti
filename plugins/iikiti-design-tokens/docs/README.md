# Visual Design Token Studio (`iikiti-design-tokens`)

The `iikiti-design-tokens` plugin provides a structured, multi-brand Design Token Studio scoped per `Site` or `SiteGroup`. It compiles resolved tokens into content-hashed external CSS assets under `/build/design-tokens/site-<id>.<8hex>.css`, preserving `CspHashModeProcessor` (zero inline `<style>`), Brotli/gzip compression, and `Cache-Control: public, max-age=31536000, immutable`.

## Inheritance Model

Tokens resolve deterministically per `Site` via deep-merge:

1. **Defaults** (`DesignTokenDefaults::defaults()`, aligned with `forma-2026`).
2. **SiteGroup(s)** containing the `Site`, ordered by `priority ASC, id ASC`.
3. **Site overrides** (`scope_type = 'site'`).

## Theme Target Adapters (`DesignTokenTargetInterface`)

- **`CanonicalTokenTarget`**: Always emits verified same-origin DAM WOFF2 `@font-face` rules, `:root { --iikiti-dt-*; }`, and `html.dark { --iikiti-dt-*; }`.
- **`Forma2026TokenTarget`**: Active when `forma-2026` is enabled for the site; maps `--iikiti-dt-*` onto `body.forma-theme` and `html.dark body.forma-theme`.

## DAM-Backed WOFF2 Webfonts & `iikiti-fonts` Integration

`Woff2AssetMimeTypeProvider` registers `font/woff2` (max 5 MiB, `inlineDelivery: true`). Referenced assets are validated for `font/woff2` MIME type, `wOF2` magic bytes, public status, and per-site DAM grants at both save time and compile time. `DesignTokenFontUsageExtractor` integrates with DAM "Where Used" (`settings` property).

When `iikiti-fonts` is active, Design Token Studio discovers managed font families via the core `SelfHostedFontCatalogInterface` SPI, exposes them in the Typography tab selectors (`font_sans`, `font_serif`, `font_mono`), and skips duplicating `@font-face` / preload declarations for families already managed by `iikiti-fonts`.

## Cascade Interaction with `iikiti-custom-css`

`DesignTokensPageRenderContributor` runs at `priority: -50`, placing its `<link rel="stylesheet">` after `forma-2026` and after `<template data-iikiti-fragment="custom-css">` in `templates/base/layout.twig`. Per-page/template custom CSS rules that use the page/template scope class (`body.iikiti-page-id--N`) naturally have higher specificity and continue to override design tokens.

## CLI Compilation

```bash
php bin/console iikiti:design-tokens:compile [--site=<domain>]
```
