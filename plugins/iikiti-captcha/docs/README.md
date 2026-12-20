# `iikiti-captcha` — iikiti CAPTCHA Protection

Extensible CAPTCHA protection supporting Cloudflare Turnstile, Google reCAPTCHA v2/v3, and hCaptcha with encrypted SecretsApi keys and Security Firewall strike integration.

## Installation & Activation

- **Scope:** `site`
- **Activation Mode:** `opt_in`

```bash
php bin/console iikiti:plugin:enable iikiti-captcha --site=<site-id>
```

## Capabilities

- `services`
- `routes`
- `doctrine_mappings`

## Privacy & External Endpoints

**External domains:**
- `www.google.com`
- `www.gstatic.com`
- `challenges.cloudflare.com`
- `js.hcaptcha.com`

