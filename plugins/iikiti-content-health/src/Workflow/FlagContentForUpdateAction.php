<?php

declare(strict_types=1);

namespace iikiti\Extension\ContentHealth\Workflow;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Workflow\Action\WorkflowActionContext;
use iikiti\CMS\Workflow\Action\WorkflowTransitionActionInterface;
use iikiti\Extension\ContentHealth\Entity\ContentHealthReviewState;
use iikiti\Extension\ContentHealth\Service\ContentHealthSettings;

final readonly class FlagContentForUpdateAction implements WorkflowTransitionActionInterface
{
	public const KEY = 'content_health.flag_for_update';

	public function __construct(
		private EntityManagerInterface $entityManager,
		private ContentHealthSettings $settings,
		private AuditRecorder $audit,
	) {
	}

	#[\Override]
	public function getKey(): string
	{
		return self::KEY;
	}

	#[\Override]
	public function execute(WorkflowActionContext $context): void
	{
		$site = $context->instance->getSite();
		$siteId = null !== $site && null !== $site->getId() ? (int) $site->getId() : 0;
		$objectType = strtolower($context->instance->getSubjectType() ?? 'page');
		$objectId = (int) ($context->instance->getSubjectId() ?? 0);
		if ($siteId <= 0 || $objectId <= 0) {
			return;
		}

		$state = $this->entityManager->getRepository(ContentHealthReviewState::class)->findOneBy([
			'siteId' => $siteId,
			'objectType' => $objectType,
			'objectId' => $objectId,
		]);
		if (!$state instanceof ContentHealthReviewState) {
			$state = new ContentHealthReviewState($siteId, $objectType, $objectId);
			$this->entityManager->persist($state);
		}

		$cfg = $this->settings->forSite($site);
		$cooldownDays = $cfg['update_requested_cooldown_days'];
		$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));

		$state->setLastReviewedAt($now)->
			setLastReviewedBy(null !== $context->actor && null !== $context->actor->getId() ? (int) $context->actor->getId() : null)->
			setLastReviewOutcome('update_requested')->
			setActiveWorkflowInstanceId(null)->
			setNextReviewDueAt($now->modify(sprintf('+%d days', $cooldownDays)));

		$this->audit->record(
			action: 'health_review_complete',
			summary: sprintf('Flagged %s #%d for editorial update (re-reminder in %d days)', $objectType, $objectId, $cooldownDays),
			objectType: $objectType,
			objectId: $objectId,
			details: ['outcome' => 'update_requested', 'cooldownDays' => $cooldownDays],
			siteId: $siteId,
		);
	}
}
