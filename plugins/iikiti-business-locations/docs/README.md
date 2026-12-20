# iikiti Businesses & Local Locations (`iikiti-business-locations`)

The `iikiti-business-locations` plugin (`activation_mode: default_on`, `scope: site`) provides centralized management of multiple Businesses and Local Locations per site so company identity, legal name, abbreviation, addresses, phones, emails, opening hours, and custom formatted fields can be updated in one place and reused everywhere.

## Features
- **Entities (`DbObject` STI)**: `Business` (`business`) and `BusinessLocation` (`business_location`), site-scoped with strict E.164 phone, email, ISO country, geo, and `UriHelper` URL validation.
- **Dynamic Variables**: Registers `{{business.primary.*}}`, `{{business.<slug>.*}}`, `{{location.primary.*}}`, and `{{location.<slug>.*}}` (plus `custom.<key>`) into the core `DynamicVariableRegistry` with format modifiers (`plain`, `tel`, `mailto`, `address_inline`, `address_multiline`, `microdata`). Insertable inline via the Block Editor variable icon (`{x}`) as atomic copy/pastable chips.
- **Block Editor Widgets**: `business_field`, `location_card`, `locations_directory`, and `opening_hours`.
- **Schema & Knowledge Graph Bridge**: `BusinessLocationSchemaBuilder` and `BusinessEntityResolver` feed validated `Organization` and `LocalBusiness` JSON-LD directly into `iikiti-content-optimization`.
- **Admin UI & API**: Available at `/admin/business-locations` and `/api/admin/business-locations` with full `AuditRecorder` logging.
