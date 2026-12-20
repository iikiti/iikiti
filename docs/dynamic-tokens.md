# Inline Dynamic Data Tokens

iikiti supports schema-bound, zero-SSTI inline dynamic data tokens across SSR block rendering (`BlockRenderer`), non-block HTML responses (`OutputParser` via `DynamicTokenResponseFilter`), the Headless Delivery API (`DeliveryBlockTreeNormalizer`), and the Headless SDK (`@iikiti/sdk`).

## Syntax

- Braced token syntax (blocks, templates, attributes, JSON-LD):
  `{{namespace.key}}` or `{{namespace.key|format}}`
- Custom HTML tag syntax (templates and sanitized rich text):
  `<iikiti-token data-token="namespace.key" data-format="plain" data-fallback="Default text"></iikiti-token>`

`data-fallback` is always emitted as escaped plain text, never raw HTML.

## Built-in Namespaces

| Namespace | Examples | Notes |
| --- | --- | --- |
| `date` | `date.year`, `date.today\|iso`, `date.month`, `date.month_name`, `date.day`, `date.iso` | Uses site timezone; caps `Cache-Control` `max-age` to seconds until next midnight (or Jan 1 for `date.year`). Supports `time_element` HTML format. |
| `site` | `site.name`, `site.domain`, `site.url`, `site.locale`, `site.timezone`, `site.tagline` | Emits `site_<id>` cache tag. |
| `entry` | `entry.title`, `entry.slug`, `entry.path`, `entry.published_at`, `entry.field.<key>`, `entry.<typeSlug>.<entrySlug>.<fieldKey>` | Enforces `ContentObjectAccessGuard`, `ContentTypeDefinition` field schema allowlist, `secret = false`, localized property lookup, and marks SSR uncacheable if a non-publicly-live entry is viewed. |
| `user` | `user.display_name`, `user.first_name`, `user.username`, `user.email`, `user.locale`, `user.timezone` | Strict allowlist (never passwords/secrets). Always marks SSR uncacheable (`dynamic_var_user`). Gates values on non-null security token + `MfaAuthenticationGate::allowsFullyAuthenticatedUser()`. |
| `business` | `business.primary.name`, `business.<slug>.phone\|tel` | Provided by `iikiti-business-locations`; emits valid `list_<siteId>_businesses` cache tag. |

## Headless Delivery API & SDK

- By default, anonymous Delivery API responses resolve `date.*`, `site.*`, `entry.*`, and `business.*` server-side, cap `Cache-Control` `max-age` for date tokens, and strip `user.*` tokens.
- Pass `?preserveUserTokens=1` (or `preserveUserTokens: true` in `IikitiClient.getContent()`) to leave `{{user.*}}` tokens literal on cacheable Delivery API responses, then hydrate them client-side with `resolveInlineTokens()` / `resolveBlockTokens()` from `@iikiti/sdk`.
