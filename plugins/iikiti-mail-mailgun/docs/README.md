# iikiti Mail — Mailgun (`iikiti-mail-mailgun`)

Mailgun v3 `messages.mime` email relay provider plugin for `iikiti-communications` with US/EU residency, full MIME/UTF-8/attachment fidelity, and HMAC-SHA256 webhook verification.

## Setup
1. Enable `iikiti-communications` and `iikiti-mail-mailgun` globally or per site.
2. Create a transport in **Communications → Transports** choosing **Mailgun**.
3. Configure your verified sending `domain`, `region` (`us` or `eu`), and encrypted `apiKey`.
4. (Optional) Point Mailgun webhooks to `POST /api/communications/webhooks/{transportId}` and store the HTTP webhook signing key in `webhookSecrets`.

## External Domains
- `api.mailgun.net`
- `api.eu.mailgun.net`
