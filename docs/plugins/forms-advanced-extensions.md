# Advanced Form Extensions (`iikiti-forms`)

This guide documents the advanced extensions added to `plugins/iikiti-forms/`:

1. **Signature Capture & Validation**
2. **Persisted Save-and-Resume Drafts** (with `InteractivePipelineRunner` snapshot/resume bridge)
3. **Direct Payment Field** (bridging `iikiti-ecommerce-payments`)
4. **Templated PDF Receipts & Contracts** (hardened Dompdf + `forms.generate_pdf` Visual Pipelines action node)

---

## 1. Signature Capture & Validation

`FormSignatureValidator` (`plugins/iikiti-forms/src/Field/FormSignatureValidator.php`) validates `signature` field values as strictly one of:

- **Drawn PNG data URI** (`data:image/png;base64,...`): max 256 KiB decoded, valid PNG magic header (`\x89PNG\r\n\x1a\n`), verified via `getimagesizefromstring()` (`image/png`, max `2000×1000`).
- **Typed signature** (`{ mode: 'typed', text, font, signedAt? }`): trimmed text ≤ 120 chars with ASCII control characters stripped; `font` allowlisted to `serif`, `script`, or `sans`.

`image/svg+xml`, HTML, and any non-PNG data URIs are explicitly rejected.

### Front-End & Block Editor
- Block type `signature` (`@Forms/blocks/signature.twig`) renders a WCAG-accessible Draw / Type tabbed widget.
- `assets/frontend/signature.ts` is lazy-loaded only when `[data-iikiti-signature]` exists in the DOM.

---

## 2. Save-and-Resume Persisted Drafts

### Enabling on a Form
Set `save_resume_config` on `form_definitions`:

```json
{
  "enabled": true,
  "ttlDays": 14,
  "returnLinkInResponse": false
}
```

### API Endpoints
- `POST /api/forms/public/{slug}/drafts` — saves/updates a draft (128 KiB payload cap, strips `password` fields, rate-limited by `forms_draft_save_ip` and `forms_draft_email`, verifies bootstrap token with `consumeReplay: false`). If an email is supplied, dispatches `SendFormDraftLink` asynchronously via the `forms_notifications` Messenger transport using the `forms.draft_resume_link` email sender.
- `POST /api/forms/public/{slug}/drafts/resume` — POST-only body token exchange (`Cache-Control: private, no-store`, `Referrer-Policy: no-referrer`, `X-Robots-Tag: noindex, nofollow`).
- Resume URLs place the raw 256-bit token in the URL fragment (`#iikiti_draft=<token>`). `assets/frontend/index.ts` reads the fragment, immediately removes it via `history.replaceState()`, and POSTs it to `/drafts/resume`.
- On final submission (`POST /api/forms/submit/{slug}` with `_iikiti_draft_token`), `FormDraftService::completeDraft()` marks the draft `completed` and rotates `token_hash` to an unusable value.

### `InteractivePipelineRunner` Persistence Bridge
- `InteractivePipelineRunner::snapshotState(string $flowKey)` strips `stepNonce` and redacts sensitive outputs via `PipelinePayloadRedactor`.
- `InteractivePipelineRunner::resumeFromSnapshot(...)` enforces access policy and `policyFingerprint` match (failing closed with `policy_changed`), hydrates `PipelineSessionStorage`, and re-suspends the current step with a fresh single-use `stepNonce`.
- Only `PUBLIC` form interactive pipelines may be snapshotted into `form_drafts`.

---

## 3. Direct Payments (`iikiti-ecommerce-payments`)

`FormPaymentBridge` provides an optional, fail-closed bridge using nullable DI and `PluginActivationChecker`:

- `ecommerce_payment_transactions.order_id` is nullable; non-cart transactions use `source_type = 'form_submission'` and `source_reference`.
- `DirectPaymentSessionInterface` (`iikiti.ecommerce.direct_payment_session`) is implemented by:
  - `StripeDirectPaymentSession` (`stripe`) — PaymentIntent `client_secret` + server-side `GET /v1/payment_intents/{id}` status/amount/currency check.
  - `ManualDirectPaymentSession` (`manual`) — offline/invoice authorization.
  - `SandboxDirectPaymentSession` (`sandbox`) — deterministic test driver gated strictly to non-`prod` environments.
- Pricing is always computed server-side (`fixed`, `preset_options`, `user_amount` bounded by `[minAmountMinor, maxAmountMinor]`).
- `POST /api/forms/public/{slug}/payment-intent` validates fields and verifies the bootstrap token with `consumeReplay: false`.
- `PublicFormSubmissionController::submit()` atomically locks `PaymentTransaction` (`PESSIMISTIC_WRITE`), verifies site/form/amount/gateway status, and binds `source_reference` single-use to `form:<formId>:submission:<submissionUuid>`.
- `FormPaymentWebhookSubscriber` reconciles asynchronous `PaymentWebhookReceivedEvent` updates back to `form_submissions.meta_json['payment']['state']`.

---

## 4. Templated PDF Receipts & Contracts

- Backed by `dompdf/dompdf` (`^3.1`) via `DompdfFormDocumentRenderer`:
  - `isRemoteEnabled = false`, `isPhpEnabled = false`, `isJavascriptEnabled = false`.
  - Validated drawn PNG signatures are written to an isolated per-render `0700` chroot directory, rendered via chroot-restricted `file://`, and deleted in `finally`.
- Built-in Twig templates: `plugins/iikiti-forms/templates/pdf/receipt.html.twig` and `contract.html.twig`.
- Optional custom admin templates run inside Twig's `SandboxExtension` with a strict `SecurityPolicy` (no arbitrary method calls).
- Generated PDFs are stored via `AssetStorageInterface` (`<2-hex>/<sha256>.pdf`) and tracked in `form_submission_documents`.
- Email notifications accept `list<int> $documentIds` on `SendFormNotification` and attach PDFs in `SendFormNotificationHandler` (enforcing `EmailAttachment::MAX_BYTES`).
- All download endpoints serve `Content-Security-Policy: sandbox`, `Cache-Control: private, no-store`, `X-Content-Type-Options: nosniff`, `Referrer-Policy: no-referrer`, and `X-Robots-Tag: noindex, nofollow`.
- DSAR (`FormsDataSubjectContributor`) exports PDFs as `DataSubjectAttachment`s and deletes both DB rows and `AssetStorageInterface` blobs on erasure; `FormSubmissionRetentionService` purges PDF blobs on retention delete/anonymize and deletes expired `form_drafts`.

### Visual Pipelines & Audit Integration
- Triggers (`FormPipelineProvider`): `forms.draft_saved`, `forms.draft_resumed`, `forms.payment_completed`, `forms.payment_failed`.
- Action (`GenerateFormPdfActionHandler`): `forms.generate_pdf` (`ASYNC`, input `core.form_submission`, output metadata only — never raw tokens or PDF bytes).
- Audit actions (`FormAuditActionProvider`): `form_draft_saved`, `form_draft_resumed`, `form_draft_revoked`, `form_drafts_pruned`, `form_payment_intent_created`, `form_payment_confirmed`, `form_payment_failed`, `form_payment_refunded`, `form_pdf_generated`, `form_pdf_downloaded`, `form_pdf_deleted`.
