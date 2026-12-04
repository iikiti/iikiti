<?php

declare(strict_types=1);

namespace iikiti\CMS\Query\Table;

/**
 * Controls automatic audit logging for a registered table.
 */
enum TableAuditPolicy: string
{
	/** Mutations via QueryBuilder and non-DbObject ORM entities are audited automatically. */
	case ENABLED = 'enabled';

	/** High-volume, ephemeral, or recursive tables excluded from automatic audit logging. */
	case DISABLED = 'disabled';
}
