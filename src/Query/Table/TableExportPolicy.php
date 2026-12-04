<?php

declare(strict_types=1);

namespace iikiti\CMS\Query\Table;

/**
 * Controls whether and how a registered table participates in Site Transfer.
 */
enum TableExportPolicy: string
{
	/** Operational, derived, or ephemeral table — never exported. */
	case EXCLUDED = 'excluded';

	/** Rows are filtered by siteColumn on export and assigned destination siteId on import. */
	case SITE_SCOPED = 'site_scoped';

	/** Global rows without site scoping; requires global admin privileges to export/import. */
	case GLOBAL = 'global';
}
