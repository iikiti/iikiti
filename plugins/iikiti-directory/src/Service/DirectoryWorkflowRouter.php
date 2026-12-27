<?php

declare(strict_types=1);

namespace iikiti\Extension\Directory\Service;

use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Content\Publishing\ContentPublishingManager;
use iikiti\CMS\Entity\Content\ContentPublishingState;

/**
 * Narrow workflow adapter routing verified directory intake and owner-edit transitions
 * through ContentPublishingManager::applySystemTransition() with explicit system audits.
 */
final readonly class DirectoryWorkflowRouter
{
	public function __construct(
		private ContentPublishingManager $publishingManager,
		private AuditRecorder $audit,
	) {
	}

	public function routeToReview(int $siteId, int $entryId, string $reason): ContentPublishingState
	{
		$state = $this->publishingManager->applySystemTransition(
			'customcontententry',
			$entryId,
			'submit_for_review',
			['note' => $reason],
			expectedSiteId: $siteId,
		);

		$this->audit->record(
			sprintf('Routed directory entry #%d to editorial review (%s)', $entryId, $reason),
			'directory_submission_created',
			'objects',
			$entryId,
			details: ['transition' => 'submit_for_review', 'lifecycleState' => $state->getLifecycleState()],
			siteId: $siteId,
			actorType: 'system',
		);

		return $state;
	}
}
