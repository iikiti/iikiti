<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\Publishing\Guard;

use iikiti\CMS\Content\Publishing\ContentWorkflowSubject;
use iikiti\CMS\Content\Publishing\ContentWorkflowSubjectResolver;
use iikiti\CMS\Workflow\Policy\WorkflowPolicyContext;
use iikiti\CMS\Workflow\Policy\WorkflowPolicyInterface;

final readonly class ContentPublishingPublishGuardPolicy implements WorkflowPolicyInterface
{
	public function __construct(private ContentWorkflowSubjectResolver $subjectResolver)
	{
	}

	#[\Override]
	public function getKey(): string
	{
		return 'core.content_publishing.publish';
	}

	#[\Override]
	public function isAllowed(WorkflowPolicyContext $context): bool
	{
		if (null === $context->actor || !$context->subject instanceof ContentWorkflowSubject) {
			return false;
		}

		return $this->subjectResolver->authorizeActor($context->actor, $context->subject, 'publish');
	}
}
