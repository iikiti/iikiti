<?php

declare(strict_types=1);

namespace iikiti\Extension\SpamAkismet\Audit;

use iikiti\CMS\Audit\AuditActionProviderInterface;

final readonly class AkismetAuditActionProvider implements AuditActionProviderInterface
{
	#[\Override]
	public function getAuditActions(): array
	{
		return [
			'akismet_config_updated',
			'akismet_key_verified',
			'akismet_feedback_sent',
		];
	}
}
