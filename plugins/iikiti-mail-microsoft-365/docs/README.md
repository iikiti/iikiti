# iikiti Mail — Microsoft 365 (`iikiti-mail-microsoft-365`)

Microsoft 365 (Exchange Online) email relay provider plugin for `iikiti-communications` using `ConnectedAccount` OAuth 2.0 + PKCE (`Mail.Send`, `User.Read`, `offline_access`) and Microsoft Graph `sendMail`.

## Setup
1. Configure `M365_CLIENT_ID`, `M365_CLIENT_SECRET`, and optional `M365_TENANT_ID` (defaults to `common`).
2. Enable `iikiti-communications` and `iikiti-mail-microsoft-365` globally or per site.
3. Connect a **Microsoft 365 (Exchange Online)** account under **Connected Accounts**.
4. Create a transport in **Communications → Transports** choosing **Microsoft 365**, select the connected account, and optionally set `senderMailbox` (for shared/Send-As mailboxes).
5. On multi-site installs, site-scoped transports require a `ConnectedAccountSiteLink` authorizing that global account for the site (automatically created when a Global Admin binds it).

## Multipart & Sent Items Note
For emails with both HTML + plain-text parts or inline `cid:` attachments, this provider automatically sends raw RFC 2822 MIME via Graph `POST /sendMail` to preserve full multipart and UTF-8 fidelity. Microsoft Graph's raw MIME overload ignores `saveToSentItems` and saves to Sent Items by default; `saveToSentItems` only applies to single-body JSON sends.

## External Domains
- `login.microsoftonline.com`
- `graph.microsoft.com`
