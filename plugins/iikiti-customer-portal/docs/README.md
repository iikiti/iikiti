# iikiti Customer & Member Portal (`iikiti-customer-portal`)

The **iikiti Customer & Member Portal** plugin provides a drop-in, theme-consistent account hub and server-side gated content paywall block suite. It works standalone for membership sites (profile, locale, timezone, passkeys & MFA) and automatically unlocks e-commerce and subscription panels when `iikiti-ecommerce-checkout` and/or `iikiti-ecommerce-subscriptions` are active on the site.

## Activation

1. Enable `iikiti-customer-portal` for a site via Admin UI or CLI:
   ```bash
   php bin/console iikiti:plugin:enable iikiti-customer-portal --site=<site-id>
   ```
2. Add a `Customer Portal Hub` (`portal_hub`) block to any page (for example `/account`) and nest any combination of portal section blocks inside it.

## Composable Block Suite

| Block Type | Purpose | Optional Companion Plugin |
|---|---|---|
| `portal_hub` | Container shell (`tabs`, `sidebar`, or `stacked` layout) | Core |
| `portal_orders` | Order history, invoice PDF download, order self-cancel, digital downloads | `iikiti-ecommerce-checkout` |
| `portal_returns` | Self-service RMA return request form & status tracker | `iikiti-ecommerce-checkout` |
| `portal_subscriptions` | Subscription list, grace-period dunning banners, self-service hosted card updates (Stripe/Adyen/PayPal return-URL auto-completion & Square nonce redirect) & payment retry, pause/resume (payment-gated after exhaustion), cancel, upgrade/downgrade with proration preview | `iikiti-ecommerce-subscriptions` |
| `portal_licenses` | Software license list, masked key reveal/copy, seat usage counter, and self-service device deactivation | `iikiti-ecommerce-licensing` |
| `portal_addresses` | Saved shipping/billing address book CRUD | `iikiti-ecommerce-checkout` |
| `portal_profile` | Primary email, BCP 47 locale, and IANA timezone preferences | Core (`/api/user/me`, `/api/user/profile`) |
| `portal_security` | Passkeys (WebAuthn), Authenticator App (TOTP), Email MFA, and Backup Codes | `iikiti-mfa-webauthn`, `iikiti-mfa-totp`, `iikiti-mfa-email`, `iikiti-mfa-backup-codes` |
| `portal_paywall` | Server-side gated content wrapper (`subscription`, `user_group`, `role`, or `authenticated` modes) | Optional `iikiti-ecommerce-subscriptions` |

## Security & Caching

- **Server-side paywall enforcement:** `PaywallBlockChildGate` (`BlockChildGateInterface`) is evaluated by `BlockRenderer` *before* child block rendering, and `WidgetFragmentPlanner` skips splitting children inside gated containers so unauthorized visitors never trigger child queries or receive gated HTML.
- **Fail-closed edge cache isolation:** All portal and paywall fragments mark the response uncacheable (`customer_portal` / `customer_portal_paywall`), and all account/MFA APIs emit `Cache-Control: private, no-store` and `X-Content-Type-Options: nosniff`.
- **No browser token storage:** `portal.js` obtains an API session token lazily in module memory via `POST /api/auth/session-token` and never writes tokens to `localStorage`, `sessionStorage`, or cookies.
- **Sudo Mode:** All MFA enrollment/disable/regeneration mutations enforce `SudoModeGuard::requireRecentAuthentication()` and CSRF validation on `firewall: 'main'`.

## Theme Customization

`public/dist/portal.css` consumes canonical design tokens (`--iikiti-dt-*`, falling back to `--forma-*`), so portal blocks automatically inherit `iikiti-design-tokens`, `forma-2026`, and dark mode (`html.dark`) with zero inline `<style>` blocks.
