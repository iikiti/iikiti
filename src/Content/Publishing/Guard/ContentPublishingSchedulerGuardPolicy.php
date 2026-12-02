<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\Publishing\Guard;

use iikiti\CMS\Content\Publishing\ContentWorkflowSubject;
use iikiti\CMS\Content\Publishing\ContentWorkflowSubjectResolver;
use iikiti\CMS\Repository\Content\ContentPublishingStateRepository;
use iikiti\CMS\Workflow\Policy\WorkflowPolicyContext;
use iikiti\CMS\Workflow\Policy\WorkflowPolicyInterface;
use Psr\Clock\ClockInterface;

/**
 * Allows either an authorized publisher OR the system scheduler (`actor === null`)
 * when `content_publishing_states` confirms a due `publish_at` or `unpublish_at`.
 */
final readonly class ContentPublishingSchedulerGuardPolicy implements WorkflowPolicyInterface
{
	public function __construct(
		private ContentWorkflowSubjectResolver $subjectResolver,
		private ContentPublishingStateRepository $states,
		private ?ClockInterface $clock = null,
	) {
	}

	#[\Override]
	public function getKey(): string
	{
		return 'core.content_publishing.publish_or_scheduler';
	}

	#[\Override]
	public function isAllowed(WorkflowPolicyContext $context): bool
	{
		if (!$context->subject instanceof ContentWorkflowSubject) {
			return false;
		}

		if (null !== $context->actor) {
			return $this->subjectResolver->authorizeActor($context->actor, $context->subject, 'publish');
		}

		$state = $this->states->findByObjectId($context->subject->objectId);
		if (null === $state) {
			return false;
		}

		$now = ($this->clock?->now() ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->setTimezone(new \DateTimeZone('UTC'));
		$transitionName = $context->transition?->getName();
		if ('unpublish_scheduled' === $transitionName) {
			return $state->isLive() && null !== $state->getUnpublishAt() && $state->getUnpublishAt() <= $now;
		}

		return null !== $state->getPublishAt() && $state->getPublishAt() <= $now;
	}
}
