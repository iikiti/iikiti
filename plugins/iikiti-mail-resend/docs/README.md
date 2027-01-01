# iikiti Mail — Resend (`iikiti-mail-resend`)

Resend REST API email relay provider plugin for `iikiti-communications` with multipart HTML/text, regular & inline (`cid:`) attachments, and Svix-signed delivery webhook verification.

## Setup
1. Enable `iikiti-communications` and `iikiti-mail-resend` globally or per site.
2. Create a transport in **Communications → Transports** choosing **Resend**.
3. Store your Resend API key in `apiKey`.
4. (Optional) Point Resend webhooks to `POST /api/communications/webhooks/{transportId}` and store the Svix `whsec_...` signing secret in `webhookSecrets`.

## External Domains
- `api.resend.com`
