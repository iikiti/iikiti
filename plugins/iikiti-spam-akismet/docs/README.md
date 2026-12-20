# `iikiti-spam-akismet` — iikiti Akismet Spam Protection

Remote Akismet spam checking and spam/ham feedback for iikiti forms and comments with encrypted SecretsApi key storage. Disabled by default until enabled and configured with an Akismet API key.

## Installation & Activation

- **Scope:** `site`
- **Activation Mode:** `opt_in`

```bash
php bin/console iikiti:plugin:enable iikiti-spam-akismet --site=<site-id>
```

## Capabilities

- `services`
- `routes`

## Privacy & External Endpoints

**External domains:**
- `rest.akismet.com`

