# iikiti Comments Plugin (`iikiti-comments`)

The `iikiti-comments` plugin adds threaded user-generated comments with durable moderation workflow, a Tiptap rich-text composer, programmatic `iikiti-forms` spam/CAPTCHA protection, and `OutboundRegistry`-backed email notifications, webhooks, and third-party integrations.

## Activation (Off by Default)

`iikiti-comments` uses `"activation_mode": "opt_in"` and `"scope": "site"`. Enable it per site via the Admin UI (**Plugins**) or CLI:

```bash
php bin/console iikiti:plugin:enable iikiti-comments --site=<site-id>
```

Ensure `iikiti-forms` is active on the site (required dependency). Optionally enable `iikiti-captcha` (reCAPTCHA v2/v3, Cloudflare Turnstile, or hCaptcha) and `iikiti-webhooks`.

## Configuration

Navigate to **Admin → Comments → Settings** (or `GET`/`PUT /api/admin/plugins/iikiti-comments/settings`):

- **Allowed Object Types:** Choose any core publishable type (`page`, etc.) or custom content type (`ct_blog_post`, etc.). Individual objects can override this via the `comments_enabled`, `comments_closed`, and `comments_close_after_days` object properties.
- **Require Login:** Require visitors to be authenticated before posting.
- **Auto-Close After Days:** Automatically close new comments N days after the object's authoritative publication timestamp (`ContentPublishingState::publishedAt`).
- **Moderation Mode:**
  - `moderate_all` — all comments enter `pending`.
  - `require_prior_approval` — auto-approves comments only if the logged-in user (`creator_id`) or guest email address has at least one prior non-deleted approved comment on the same site.
  - `auto_approve` — publishes immediately unless flagged by spam protection.
- **Threading & Self-Service:** Configure `threadingEnabled`, `maxThreadDepth` (default `3`), `allowUserDelete`, `allowUserEdit`, `userEditWindowMinutes`, and `remoderateOnEdit`.
- **Form & Spam Protection Toggles:** Individually enable or disable Honeypot, Signed Time Trap, Duplicate Burst, Content Heuristics (max links & blocked keywords), CAPTCHA/reCAPTCHA (`iikiti-captcha`), Rate Limiting, and Security Firewall auto-ban strikes.

## Theme & Template Integration

Embed a comment section in any Twig template (e.g. a blog post template) using the fragment helper:

```twig
{{ iikiti_fragment('iikiti-comments.section', { objectId: object.id }, { delivery: 'server' }) }}
```

Or place the **Comment Section** (`comment_section`) block in the Block Editor.

## Moderation & Durable Workflow

Pending comments are managed in **Admin → Comments → Moderation Queue** and also surface in **Admin → Workflows → Task Inbox** via the durable `comment_moderation` workflow (`ROLE_COMMENT_MODERATOR`, `ROLE_EDITOR`, `ROLE_ADMIN`).

## Outbound Channels

- **Email Notifications:** Configure rules under **Admin → Comments → Notifications & Integrations** (supports custom emails, target-object author, and parent-comment author reply alerts—reply alerts fire only when approved).
- **Webhooks:** Subscribe to `comment.created`, `comment.pending`, `comment.approved`, `comment.rejected`, `comment.marked_spam`, `comment.edited`, and `comment.deleted` in `iikiti-webhooks`.
- **Third-Party Integrations:** Dispatch comment events to any installed `FormIntegrationProviderInterface` provider (e.g. Zapier, Constant Contact).
- All configured channels register automatically with the core **Outbound Registry**.
