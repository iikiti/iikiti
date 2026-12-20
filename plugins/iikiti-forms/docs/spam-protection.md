# Form Spam Protection & Akismet Plugin

`iikiti-forms` includes a layered, extensible spam protection pipeline (`FormSpamPipeline`) that protects both block-based public forms and programmatic forms (such as `iikiti-comments`).

## Built-in Spam Layers (Priority Order)

Layers execute in descending priority order:

| Priority | Key | Plugin | Description |
| --- | --- | --- | --- |
| `100` | `honeypot` | `iikiti-forms` | Silently rejects bots that fill hidden honeypot fields. |
| `95` | `signed_time_trap` | `iikiti-forms` | Verifies signed single-use tokens and flags impossibly fast submissions. |
| `80` | `duplicate_burst` | `iikiti-forms` | Flags repeated identical submissions within a short window. |
| `70` | `known_spam_identifiers` | `iikiti-forms` | Matches normalized email addresses and phone numbers against HMAC-SHA256 hashes from previous spam entries or manual blocks. |
| `60` | `captcha` | `iikiti-captcha` (opt-in) | Verifies Cloudflare Turnstile, Google reCAPTCHA, or hCaptcha tokens. |
| `40` | `content_heuristics` | `iikiti-forms` | Checks excessive links, curated common spam phrases (`DefaultSpamPhrases`), and custom blocked keywords (respecting `allowedKeywords` exceptions). |
| `30` | `akismet` | `iikiti-spam-akismet` (opt-in) | Remote Akismet `comment-check` and async `submit-spam`/`submit-ham` feedback. |

## Site-Wide & Per-Form Configuration

Site-wide defaults live in `form_site_settings.default_spam_config` (managed via **Forms → Spam Settings** or `GET`/`PUT /api/admin/plugins/iikiti-forms/spam/settings`) and are merged with per-form `form_definitions.spam_config` by `FormSpamConfigResolver`:

- `spamThreshold` (default `50`): Total score at or above which a submission is flagged as `status = 'spam'`.
- `defaultPhrasesEnabled` (default `true`) & `defaultPhraseScore` (default `50`): Enables the curated common spam phrase list.
- `knownSpammerCheckEnabled` (default `true`) & `knownSpammerScore` (default `60`): Enables HMAC matching of emails and phone numbers from previous spam submissions.
- `blockedKeywords` / `allowedKeywords`: Site + form custom phrase lists (unioned by default when `inheritSiteKeywords` is `true`).
- `linkCheckEnabled` (default `true`) & `maxLinks` (default `3`).

## Known Spam Email & Phone Matching

- When a submission is auto-flagged as spam or manually marked as spam (`PATCH /api/admin/plugins/iikiti-forms/submissions/{id}/status`), `FormSpamIdentifierService` extracts normalized emails and phone numbers via `FormSpamPayloadExtractor` and stores site-scoped HMAC-SHA256 hashes in `form_spam_identifiers` linked via `form_spam_identifier_submissions`.
- Only redacted `masked_hint` previews (e.g., `sp***@example.com`, `***-***-4567`) are stored for admin visibility—never raw PII.
- When an administrator unmarks a submission as **Not Spam**, its link is removed; if no other spam submission references that identifier (and it was not manually added), the identifier is deleted.
- Administrators can also manually add or remove blocked emails/phones via `/api/admin/plugins/iikiti-forms/spam/identifiers`.

## Extending Spam Protection in Plugins

Third-party and first-party plugins can add local or remote spam checks without modifying core:

1. Implement `iikiti\CMS\Forms\Spam\FormSpamLayerInterface` (autoconfigured with tag `iikiti.forms.spam_layer`).
2. Optionally implement `iikiti\CMS\Forms\Spam\FormSpamLayerDescriptorInterface` so your layer appears in the Forms Spam Settings UI.
3. Optionally implement `iikiti\CMS\Forms\Spam\FormSpamFeedbackProviderInterface` (autoconfigured with tag `iikiti.forms.spam_feedback_provider`) to receive asynchronous `reportSpam()` / `reportHam()` callbacks via Symfony Messenger when admins mark or unmark spam.
4. `FormSpamPipeline` isolates unexpected `\Throwable` exceptions per layer (failing open with a `layer_error` diagnostic signal) so a remote outage never causes HTTP 500 on public forms.

## Akismet Plugin (`iikiti-spam-akismet`)

`iikiti-spam-akismet` is bundled with iikiti CMS and **disabled by default** (`activation_mode: "opt_in"`, `scope: "site"`).

### Setup

1. Activate `iikiti-spam-akismet` for your site via the Plugins Manager or CLI (`php bin/console iikiti:plugin:activate iikiti-spam-akismet --site=<site_id>`).
2. Open **Akismet Spam** (`/admin/spam/akismet`) or call `PUT /api/admin/plugins/iikiti-spam-akismet/config`:
   - Enter your Akismet API key (stored encrypted via `SecretsApi` under `akismet.api_key`, never returned in plaintext).
   - Click **Verify API Key** (`POST /api/admin/plugins/iikiti-spam-akismet/verify`).
   - Toggle **Enable Akismet spam checking for this site** and choose your preferred `failMode` (`open` or `closed`) and `sendFeedback` setting.
3. Review your site's privacy/consent disclosures (`rest.akismet.com` is automatically declared via `AkismetConsentDeclarationProvider` and registered in the Global Outbound Registry via `AkismetOutboundChannelProvider`).
