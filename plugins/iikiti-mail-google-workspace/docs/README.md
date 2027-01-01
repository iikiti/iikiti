# iikiti Mail — Google Workspace (`iikiti-mail-google-workspace`)

Google Workspace (Gmail API) email relay provider plugin for `iikiti-communications` using `ConnectedAccount` OAuth 2.0 + PKCE (`https://www.googleapis.com/auth/gmail.send`) and raw base64url RFC 2822 MIME delivery.

## Setup
1. Configure `GOOGLE_OAUTH_CLIENT_ID` and `GOOGLE_OAUTH_CLIENT_SECRET` (or Connected Accounts OAuth client settings).
2. Enable `iikiti-communications` and `iikiti-mail-google-workspace` globally or per site.
3. Connect a **Google Workspace (Gmail)** account under **Connected Accounts**.
4. Create a transport in **Communications → Transports** choosing **Google Workspace**, select the connected account, and optionally set a verified `delegatedFrom` Send-As alias.
5. On multi-site installs, site-scoped transports require a `ConnectedAccountSiteLink` authorizing that global account for the site (automatically created when a Global Admin binds it).

## External Domains
- `accounts.google.com`
- `oauth2.googleapis.com`
- `gmail.googleapis.com`
