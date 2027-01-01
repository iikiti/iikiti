# iikiti Mail — Postmark (`iikiti-mail-postmark`)

Postmark REST API email relay provider plugin for `iikiti-communications` with message stream routing, multipart HTML/text, regular & inline (`cid:`) attachments, and HTTP Basic webhook verification.

## Setup
1. Enable `iikiti-communications` and `iikiti-mail-postmark` globally or per site.
2. Create a transport in **Communications → Transports** choosing **Postmark**.
3. Configure optional `messageStream` (default `outbound`) and store your Postmark Server Token in `apiKey`.
4. (Optional) Configure HTTP Basic auth credentials on your Postmark webhook pointing to `POST /api/communications/webhooks/{transportId}` and store `user:password` in `webhookSecrets`.

## External Domains
- `api.postmarkapp.com`
