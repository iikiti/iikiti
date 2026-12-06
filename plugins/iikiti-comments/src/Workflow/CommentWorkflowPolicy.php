<?php

declare(strict_types=1);

namespace iikiti\Extension\Comments\Workflow;

use iikiti\CMS\Security\PermissionChecker;
use iikiti\CMS\Security\SiteAccessPolicy;
use iikiti\CMS\Workflow\Policy\WorkflowPolicyContext;
use iikiti\CMS\Workflow\Policy\WorkflowPolicyInterface;
use iikiti\Extension\Comments\CommentsBundle;
use iikiti\Extension\Comments\Entity\Comment;

final readonly class CommentWorkflowPolicy implements WorkflowPolicyInterface
{
	public function __construct(
		private PermissionChecker $permissionChecker,
		private SiteAccessPolicy $siteAccessPolicy,
	) {
	}

	#[\Override]
	public function getKey(): string
	{
		return CommentWorkflowDefinitionProvider::POLICY_KEY;
	}

	#[\Override]
	public function isAllowed(WorkflowPolicyContext $context): bool
	{
		if ($context->automatic) {
			return true;
		}

		$actor = $context->actor;
		$site = $context->site;
		if (null === $actor || null === $site) {
			return false;
		}

		$subject = $context->subject instanceof Comment ? $context->subject : null;
		if (null !== $subject && (int) $subject->getSiteId() !== (int) $site->getId()) {
			return false;
		}

		if ($this->siteAccessPolicy->canManageSite($actor, $site, [
			CommentsBundle::ROLE_COMMENT_MODERATOR,
			'ROLE_EDITOR',
			'ROLE_SITE_MANAGER',
			'ROLE_ADMIN',
			'ROLE_SYSTEM',
		])) {
			return true;
		}

		return $this->permissionChecker->canAccess($actor, 'comment', 'moderate', $subject);
	}
}
