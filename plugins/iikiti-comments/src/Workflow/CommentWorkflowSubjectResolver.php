<?php

declare(strict_types=1);

namespace iikiti\Extension\Comments\Workflow;

use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Workflow\Subject\WorkflowSubjectResolverInterface;
use iikiti\Extension\Comments\Entity\Comment;
use iikiti\Extension\Comments\Repository\CommentRepository;

final readonly class CommentWorkflowSubjectResolver implements WorkflowSubjectResolverInterface
{
	public function __construct(
		private CommentRepository $comments,
	) {
	}

	#[\Override]
	public function getKey(): string
	{
		return CommentWorkflowDefinitionProvider::SUBJECT_KEY;
	}

	#[\Override]
	public function resolve(string $subjectId): ?object
	{
		if (!ctype_digit($subjectId) || (int) $subjectId <= 0) {
			return null;
		}

		$comment = $this->comments->createQueryBuilder('c', ['filterByPublished' => false])->
			where('c.id = :id')->
			setParameter('id', $subjectId)->
			setMaxResults(1)->
			getQuery()->
			getOneOrNullResult();

		return $comment instanceof Comment ? $comment : null;
	}

	#[\Override]
	public function isAllowedInSite(object $subject, Site $site): bool
	{
		return $subject instanceof Comment && (int) $subject->getSiteId() === (int) $site->getId();
	}
}
