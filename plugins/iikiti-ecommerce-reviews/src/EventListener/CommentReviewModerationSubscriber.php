<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceReviews\EventListener;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\Extension\Comments\Entity\Comment;
use iikiti\Extension\EcommerceReviews\Entity\ProductReviewMeta;
use iikiti\Extension\EcommerceReviews\Service\ProductRatingSummaryService;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Workflow\Event\CompletedEvent;

#[AsEventListener(event: 'workflow.comment_moderation.completed')]
final class CommentReviewModerationSubscriber
{
	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly ProductRatingSummaryService $summaryService,
	) {
	}

	public function __invoke(CompletedEvent $event): void
	{
		$subject = $event->getSubject();
		if (!$subject instanceof Comment || null === $subject->getId()) {
			return;
		}

		/** @var ProductReviewMeta|null $meta */
		$meta = $this->entityManager->getRepository(ProductReviewMeta::class)->findOneBy([
			'commentId' => (int) $subject->getId(),
		]);
		if (null === $meta) {
			return;
		}

		$this->summaryService->recompute($meta->getSiteId(), $meta->getProductId());
	}
}
