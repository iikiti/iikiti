<?php

declare(strict_types=1);

namespace iikiti\CMS\ControlPlane\Compliance;

use iikiti\CMS\Audit\AuditActionProviderInterface;

/**
 * Registers audit actions for Distributed Control Plane & Remote Site Runtimes.
 */
final class ControlPlaneAuditActionProvider implements AuditActionProviderInterface
{
	/**
	 * @return list<string>
	 */
	public function getAuditActions(): array
	{
		return [
			'runtime_enrolled',
			'runtime_revoked',
			'runtime_settings_pushed',
			'runtime_plugins_reconciled',
			'runtime_sso_handoff',
			'runtime_sessions_revoked',
			'runtime_keys_rotated',
		];
	}
}
