<?php

declare(strict_types=1);

namespace iikiti\CMS\Web\BlockEditor;

use iikiti\CMS\Content\Publishing\ContentPublishingManager;
use iikiti\CMS\Content\Publishing\ContentPublishingTypeRegistry;
use iikiti\CMS\Entity\Object\User;

/**
 * Contributes editorial publishing status, allowed workflows, transitions, and
 * preview-link API endpoints to the Block Editor bootstrap config.
 */
final readonly class ContentPublishingConfigContributor implements FrontendConfigContributorInterface
{
	public function __construct(
		private ContentPublishingManager $publishingManager,
		private ContentPublishingTypeRegistry $types,
	) {
	}

	#[\Override]
	public function contributeConfig(int $contextId, string $contextType, User $user, array $settingsContext): array
	{
		if ($contextId < 1 || !$this->types->has($contextType)) {
			return [];
		}

		try {
			$status = $this->publishingManager->getStatus($contextType, $contextId, $user);
		} catch (\Throwable) {
			return [];
		}

		return [
			'publishing' => [
				'enabled' => true,
				'objectType' => $status['objectType'],
				'objectId' => $status['objectId'],
				'status' => $status,
				'endpoints' => [
					'status' => sprintf('/api/content/publishing/%s/%d', $status['objectType'], $status['objectId']),
					'selectWorkflow' => sprintf('/api/content/publishing/%s/%d/workflow', $status['objectType'], $status['objectId']),
					'transitionBase' => sprintf('/api/content/publishing/%s/%d/transitions', $status['objectType'], $status['objectId']),
					'schedule' => sprintf('/api/content/publishing/%s/%d/schedule', $status['objectType'], $status['objectId']),
					'reopen' => sprintf('/api/content/publishing/%s/%d/reopen', $status['objectType'], $status['objectId']),
					'previewLinks' => sprintf('/api/content/previews/%s/%d', $status['objectType'], $status['objectId']),
					'previewLinkTokenBase' => '/api/content/previews/token',
				],
			],
		];
	}
}
