<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\Release\Workflow;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Entity\Object\ContentRelease;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Workflow\Subject\WorkflowSubjectResolverInterface;

final readonly class ContentReleaseWorkflowSubjectResolver implements WorkflowSubjectResolverInterface
{
	public const KEY = 'content_release';

	public function __construct(
		private EntityManagerInterface $entityManager,
	) {
	}

	#[\Override]
	public function getKey(): string
	{
		return self::KEY;
	}

	#[\Override]
	public function resolve(string $subjectId): ?object
	{
		if (!ctype_digit($subjectId)) {
			return null;
		}
		$release = $this->entityManager->find(ContentRelease::class, (int) $subjectId);

		return $release instanceof ContentRelease ? $release : null;
	}

	#[\Override]
	public function isAllowedInSite(object $subject, Site $site): bool
	{
		if (!$subject instanceof ContentRelease || null === $site->getId()) {
			return false;
		}

		return (int) $subject->getSiteId() === (int) $site->getId();
	}
}
