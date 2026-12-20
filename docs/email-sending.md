# Core Email Sending Contract

All core features and plugins send email through `iikiti\CMS\Mail\EmailSenderInterface` rather than injecting Symfony's `MailerInterface`, `TransportInterface`, or `NotifierInterface` directly.

## Architecture
- **Contract (`src/Mail/`):** `EmailSenderInterface::send(OutboundEmail): EmailSendResult`.
- **Sender Registration:** Every sender registers an `EmailSenderDescriptor` via `EmailSenderProviderInterface` (autoconfigured tag `iikiti.mail.sender_provider`), declaring its key (`^[a-z][a-z0-9_.]{2,63}$`), category (`security|transactional|system|marketing`), `critical` flag, variable schema, default subject, shipped Twig template, and `sampleContext`.
- **Fallback:** When `iikiti-communications` is inactive for a site, `DefaultEmailSender` renders the owner's shipped Twig template and sends via `MAILER_DSN`. When active, `HubEmailSender` decorates `EmailSenderInterface` with site-scoped routing, visual templates, suppression checks, and delivery logging. Critical senders (e.g., `mfa.code`, `dsar.verification`) always send synchronously and fall back to `DefaultEmailSender` on any hub error.
- **Compliance Enforcement:** `NoDirectMailerUsageRule` (PHPStan) prohibits direct use of `MailerInterface`, `TransportInterface`, or `NotifierInterface` outside `src/Mail/` and `plugins/iikiti-communications/`. `tests/Mail/MailComplianceTest.php` validates all registered senders and their templates.

## Workflow Alert Recipients
`WorkflowAlertRecipientResolver` (`src/Workflow/Notification/`) accepts multiple recipient targets combining **users**, **roles**, and **user groups** (`UserGroup`), resolves all matching active site-authorized users, deduplicates by user ID and email, and enforces a safety cap (default 100, audited if truncated). `WorkflowNotificationSubscriber` routes resolved recipients through `NotificationDispatcher` (respecting per-user channel and digest preferences).
