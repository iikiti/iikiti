<?php

declare(strict_types=1);

namespace iikiti\CMS\Notification\Pipeline;

use iikiti\CMS\Pipeline\Contract\PipelineContextLinkProviderInterface;

final readonly class NotificationPipelineContextLinkProvider implements PipelineContextLinkProviderInterface
{
	public function supports(string $contextType): bool
	{
		return in_array($contextType, ['notification', 'notification_category'], true);
	}

	public function resolveLink(int $siteId, string $contextType, string $contextId): ?array
	{
		if (!$this->supports($contextType)) {
			return null;
		}

		return [
			'label' => 'Notification Center',
			'path' => '/notifications',
		];
	}
}
