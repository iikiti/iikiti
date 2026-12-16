<?php

declare(strict_types=1);

namespace iikiti\CMS\Pipeline\Compliance;

use iikiti\CMS\Audit\AuditActionProviderInterface;

final class PipelineAuditActionProvider implements AuditActionProviderInterface
{
	/**
	 * @return list<string>
	 */
	public function getAuditActions(): array
	{
		return [
			'pipeline_created',
			'pipeline_updated',
			'pipeline_published',
			'pipeline_rolled_back',
			'pipeline_deleted',
			'pipeline_replayed',
			'pipeline_lock_violation',
			'pipeline_action_logged',
		];
	}
}
