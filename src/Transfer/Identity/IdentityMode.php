<?php

declare(strict_types=1);

namespace iikiti\CMS\Transfer\Identity;

/**
 * Controls how `SiteTransferImporter` handles `uuid` values on imported DbObjects.
 *
 * - `PRESERVE`: cross-instance promotion/extraction. Matches existing rows by UUID
 *   (enforcing matching type and site scope) and assigns the source UUID to new rows.
 * - `FRESH`: blueprints, same-instance clones, and duplicate-site operations.
 *   Never reuses the source UUID; mints a fresh UUIDv7 for new rows.
 */
enum IdentityMode: string
{
	case PRESERVE = 'preserve';
	case FRESH = 'fresh';
}
