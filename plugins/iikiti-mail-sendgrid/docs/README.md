# iikiti Mail — SendGrid (`iikiti-mail-sendgrid`)

Twilio SendGrid v3 REST API email relay provider plugin for `iikiti-communications` with US/EU residency, multipart HTML/text (`text/plain` ordered before `text/html`), regular & inline (`cid:`) attachments, and ECDSA batch Event Webhook verification.

## Setup
1. Enable `iikiti-communications` and `iikiti-mail-sendgrid` globally or per site.
2. Create a transport in **Communications → Transports** choosing **SendGrid**.
3. Select `region` (`us` or `eu`), optional `sandboxMode`, and store your SendGrid API key (`apiKey`).
4. (Optional) Enable Signed Event Webhook in SendGrid, point it to `POST /api/communications/webhooks/{transportId}`, and store the ECDSA public key in `webhookSecrets`.

## External Domains
- `api.sendgrid.com`
- `api.eu.sendgrid.com`
