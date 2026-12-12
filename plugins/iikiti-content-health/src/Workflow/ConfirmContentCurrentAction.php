<?php

declare(strict_types=1);

namespace iikiti\Extension\ContentHealth\Workflow;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Workflow\Action\WorkflowActionContext;
use iikiti\CMS\Workflow\Action\WorkflowTransitionActionInterface;
use iikiti\Extension\ContentHealth\Entity\ContentHealthReviewState;

final readonly class ConfirmContentCurrentAction implements WorkflowTransitionActionInterface
{
	public const KEY = 'content_health.confirm_current';

	public function __construct(
		private EntityManagerInterface $entityManager,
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

		$ctx = $context->instance->getContext();
		$rawOverride = isset($ctx['nextCadenceDays']) && is_numeric($ctx['nextCadenceDays']) ? (int) $ctx['nextCadenceDays'] : null;
		$overrideDays = null !== $rawOverride && $rawOverride >= 0 ? $rawOverride : null;
		if (null !== $overrideDays) {
			$state->setCadenceOverrideDays($overrideDays);
		}

		$cadenceDays = $overrideDays ?? (isset($ctx['cadenceDays']) && is_numeric($ctx['cadenceDays']) ? (int) $ctx['cadenceDays'] : 90);
		$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));

		$state->setLastReviewedAt($now)->
			setLastReviewedBy(null !== $context->actor && null !== $context->actor->getId() ? (int) $context->actor->getId() : null)->
			setLastReviewOutcome('confirmed_current')->
			setActiveWorkflowInstanceId(null)->
			setNextReviewDueAt($cadenceDays > 0 ? $now->modify(sprintf('+%d days', $cadenceDays)) : null);

		$this->audit->record(
			action: 'health_review_complete',
			summary: sprintf('Confirmed %s #%d still current (next review in %d days)', $objectType, $objectId, $cadenceDays),
			objectType: $objectType,
			objectId: $objectId,
			details: ['outcome' => 'confirmed_current', 'cadenceDays' => $cadenceDays],
			siteId: $siteId,
		);
	}
}
