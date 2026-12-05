# Project AGENTS.md for Kilo

> This is a *project-level* Kilo configuration document.
> It supplements (does not replace) the host/workspace `AGENTS.md`.
> See `.kilo/plans/` for active work plans.

## Changelog discipline

`CHANGELOG.md` at this repo's root records every notable change.
When Kilo makes a code/config change in this workspace, **append a dated entry**
(under the current work date, e.g. `- 2026-09-13: …`) to the matching section
(`Added`, `Changed`, `Removed`, `Fixed`, `Security`) within the `## [Unreleased]`
block before finishing the task.

- Prefer one concise line per changed behaviour.
- If the section does not yet exist, create it.
- Keep the `## [Unreleased]` heading as the top section; move its contents into a
  dated release block only as part of an explicit release step.

This rule is enforced as part of Kilo's own work-checklist for this workspace.

Keep the changelog split in separate files (per day) or per version in the workspace directory "changelog".
Keep only the latest 5 sections (dated or versioned) in the top level CHANGELOG.md.
Older sections are archived in `changelog/<date>.md`.

## Documentation

For changes made that require configuration changes or user interaction, make sure to add or update existing documentation under /docs and include description of the feature, a walkthrough of any relevant workflows, and installation or configuration steps required to be completed.

## Entity and repository conventions

All persistent CMS entities should extend `iikiti\CMS\Entity\DbObject`, and their repositories should extend `iikiti\CMS\Repository\ObjectRepository`, unless there is a specific, very good reason not to. State each exception and its rationale in `docs/database-objects.md` and keep that list current. `DbObject` uses single-table inheritance in `objects`; subtype-specific columns must be nullable. `objects.site_id = 0` means global/no site, no Site row has id 0, and identity sequences start at 1.

See `docs/database-objects.md` for the object/repository contract, global site behavior, and justified standalone entities.

## API-First

Virtually all CMS data and actions should be available through the API in a secure way.

Business logic should be handled by API methods. For instance, a controller for the web front or back-end should call the necessary API methods unless not strictly required.

## Plugin system

- **"Plugin" is the primary term.** Use `Plugin*` class names, `iikiti:plugin:*`
  commands and `/api/admin/plugins/*` routes. "Extension" is a legacy alias
  (e.g. `getEnabledExtensions()`) kept for backward compatibility only.
- Plugins are full Symfony bundles that extend `iikiti\CMS\Plugin\PluginBundle`
  and are discovered at compile time. First-party bundles shipped with the
  application live under `plugins/{slug}/`; downloaded/developer-installed
  plugins use `cms/extensions/active/` symlinks into `cms/extensions/installed/`.
- The `iikiti\` vendor namespace is reserved for plugins built by iikiti.
  Third-party plugins use their own vendor namespace.
- Themes are plugin functionality, not a separate package type or registry. A
  plugin may contain only a theme, only application code, or both.
- Every plugin ships a `plugin.json` manifest (including `activation_mode` and `scope`); see `docs/plugin-development.md` and `docs/core-vs-plugins.md`.
- Store-managed plugin installation/updates enforce checksum, Ed25519 signature,
  namespace and review-state checks; core-bundled plugins ship with the
  application release. See `docs/plugin-security.md`.
- Management is available via `iikiti:plugin:*` commands and the admin API; see
  `docs/plugin-api.md`.
- When changing behaviour here, update the relevant plugin documentation and add
  a `CHANGELOG.md` entry.
- **Outbound Channel Registration:** Any plugin that creates email notifications,
  webhooks, or third-party integrations MUST register them with the core global
  Outbound Registry (`iikiti\CMS\OutboundRegistry\OutboundChannelProviderInterface`
  / `OutboundChannelRegistrar`) so administrators, managers, and marketers can
  track all outbound channels and where they are assigned.
- **Consent Compliance Requirement:** Any plugin that sets non-necessary cookies,
  uses browser storage (`localStorage`/`sessionStorage`), loads third-party
  scripts, or renders external embeds MUST declare its privacy metadata in
  `plugin.json` (`privacy` block) and/or implement
  `iikiti\CMS\Consent\ConsentDeclarationProviderInterface`, gate server-side
  tracking via `iikiti\CMS\Consent\ConsentGateInterface`, and wrap third-party
  embeds via `iikiti\CMS\Consent\EmbedConsentGateInterface` (strictly after any
  oEmbed caching). Enforced by `NoUndeclaredPluginCookieRule` (PHPStan) and
  `tests/Consent/ConsentComplianceTest.php`.
- **Audit Logging Requirement:** Any plugin that performs auditable actions
  (state mutations, configuration/settings changes, security/auth/access events,
  exports/imports, destructive CLI/batch operations, or external side effects)
  MUST record them through `iikiti\CMS\Audit\AuditRecorder` (never `AuditLogger`
  or `AuditLogEntry` directly). Custom action names MUST match
  `^[a-z][a-z0-9_]{1,31}$` and be registered via
  `iikiti\CMS\Audit\AuditActionProviderInterface`. Pass explicit `siteId:` when
  operating on a specific site, `actorType: 'system'` for CLI/cron/background
  tasks, and mark secret/credential columns `sensitive: true` in
  `TableProviderInterface`.

## Audit Logging

All core features and plugins performing auditable actions must record them via
`iikiti\CMS\Audit\AuditRecorder` with a non-empty human-readable summary and a
registered action identifier (`AuditLogEntry::ACTIONS` for core,
`AuditActionProviderInterface` for plugins). Direct injection or invocation of
`AuditLogger` or instantiation of `AuditLogEntry` outside `src/Audit/` is
prohibited and enforced by PHPStan and `tests/Audit/AuditComplianceTest.php`.
See `docs/audit-logging.md` and `docs/plugin-api.md`.

## YAML Configuration

Use PHP Attributes where possible then fall back to YAML configuration where it is not.
