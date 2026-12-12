# Custom Content Types & Field Schemas

Custom Content Types let administrators define structured content models and field schemas directly from the Admin UI (**Content → Content Types**, `/content/content-types`) without writing PHP entity classes or running Doctrine migrations.

## Data Model

- **`ContentTypeDefinition` (`#[DbObjectDiscriminator('contenttypedefinition')]`)**: Stores the site-scoped unique snake_case slug (`ct_slug` matching `/^[a-z][a-z0-9_]{1,60}$/`), labels, optional `ct_route_prefix`, `ct_is_publishable`, `ct_schema_version`, and `field_schema` JSON property. Registered per `(site_id, slug)` in `content_type_slug_registry`.
- **`CustomContentEntry` (`#[DbObjectDiscriminator('customcontententry')]`)**: Implements `LogicalObjectTypeInterface` (`getLogicalObjectType()` returns `ct_<slug>`) and `#[PublishableObject]`. Public routes are indexed in `custom_content_route_paths` and resolved through `PublicContentRouteResolver`. Non-publishable content types are auto-published on creation and reject publishing workflow transitions.

## Validation, Property Indexing, & Security

- `CustomContentEntryValidator` validates 15 field types (`text`, `textarea`, `richtext`, `number`, `boolean`, `date`, `datetime`, `email`, `url`, `select`, `multiselect`, `media`, `relation`, `taxonomy`, `json`), enforces a 512 KiB payload cap, sanitizes `richtext` fields via `RichTextSanitizer`, enforces site-scoping on `media`/`relation`/`taxonomy` IDs, and rejects unsafe nested-quantifier regexes (ReDoS protection).
- `CustomContentTypePropertyDefinitionProvider` feeds `field_schema` definitions into the lazy `ObjectPropertyDefinitionRegistry` (implementing `ResetInterface`) so `localized: true` fields with `searchable`/`sortable` flags work with `ObjectPropertyValueValidator` and `LocalizedPropertyIndexQuery` (`searchable`/`sortable` require `localized: true`).
- `ObjectTypeRule` matches `ct_<slug>` in template and shell assignment rules.
- `CustomContentAdminExtension` dynamically adds sidebar navigation items and entry-management screens (`/content/entries/{slug}`) for each active custom content type.
- **Schema Evolution Guardrails**: Schema modifications on live types with existing entries use dry-run impact analysis, HMAC confirmation tokens, deprecate-before-drop, staged migrations, durable write locks, and backup/restore. See [content-type-schema-evolution.md](content-type-schema-evolution.md).
