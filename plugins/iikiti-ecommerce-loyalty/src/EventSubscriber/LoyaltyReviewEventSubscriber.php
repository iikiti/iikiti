<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceLoyalty\EventSubscriber;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Pipeline\Runtime\AsyncPipelineDispatcher;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\Extension\Comments\Entity\Comment;
use iikiti\Extension\EcommerceLoyalty\EcommerceLoyaltyBundle;
use iikiti\Extension\EcommerceLoyalty\Entity\LoyaltyLedgerEntry;
use iikiti\Extension\EcommerceLoyalty\Entity\LoyaltyProgram;
use iikiti\Extension\EcommerceLoyalty\Pipeline\LoyaltyPipelineProvider;
use iikiti\Extension\EcommerceLoyalty\Service\LoyaltyLedgerService;
use iikiti\Extension\EcommerceLoyalty\Service\LoyaltyTierEvaluatorService;
use iikiti\Extension\EcommerceReviews\Entity\ProductReviewMeta;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Workflow\Event\CompletedEvent;

/**
 * Soft listener awarding points for approved verified-purchase product reviews.
 * Zero hard dependency on iikiti-ecommerce-reviews (guarded by class_exists).
 */
#[AsEventListener(event: 'workflow.comment_moderation.completed')]
final readonly class LoyaltyReviewEventSubscriber
{
	public function __construct(
		private EntityManagerInterface $entityManager,
		private LoyaltyLedgerService $ledgerService,
		private LoyaltyTierEvaluatorService $tierEvaluator,
		private PluginActivationChecker $activationChecker,
		private ?AsyncPipelineDispatcher $pipelineDispatcher = null,
	) {
	}

	public function __invoke(CompletedEvent $event): void
	{
		if (!class_exists(Comment::class) || !class_exists(ProductReviewMeta::class)) {
			return;
		}

		$subject = $event->getSubject();
		if (!$subject instanceof Comment || null === $subject->getId()) {
			return;
		}

		$transition = $event->getTransition();
		if (null === $transition || ('approve' !== $transition->getName() && 'publish' !== $transition->getName())) {
			return;
		}

		$commentId = (int) $subject->getId();
		$authorId = (int) ($subject->getCreatorId() ?? 0);
		if ($authorId <= 0) {
			return;
		}

		/** @var ProductReviewMeta|null $meta */
		$meta = $this->entityManager->getRepository(ProductReviewMeta::class)->findOneBy([
			'commentId' => $commentId,
		]);
		if (null === $meta || !$meta->isVerifiedBuyer()) {
			return;
		}

		$siteId = $meta->getSiteId();
		$site = $this->entityManager->find(Site::class, $siteId);
		if (!$site instanceof Site || !$this->activationChecker->isActiveForSite(EcommerceLoyaltyBundle::PLUGIN_SLUG, $site)) {
			return;
		}

		/** @var LoyaltyProgram|null $program */
		$program = $this->entityManager->getRepository(LoyaltyProgram::class)->findOneBy([
			'siteId' => $siteId,
			'enabled' => true,
		]);
		if (null === $program || $program->getVerifiedReviewPoints() <= 0) {
			return;
		}

		$expiresAt = null !== $program->getDefaultExpiryDays() ?
			new \DateTimeImmutable()->modify(sprintf('+%d days', $program->getDefaultExpiryDays())) :
			null;

		$result = $this->ledgerService->creditWithStatus(
			siteId: $siteId,
			userId: $authorId,
			points: $program->getVerifiedReviewPoints(),
			reason: LoyaltyLedgerEntry::REASON_VERIFIED_REVIEW,
			idempotencyKey: sprintf('review_earn:%d:%d', $siteId, $commentId),
			qualifyingPoints: $program->getVerifiedReviewPoints(),
			referenceType: 'review',
			referenceId: $commentId,
			expiresAt: $expiresAt,
			actorType: 'system',
			auditAction: 'ecom_loyalty_points_earned',
		);

		if (!$result['created']) {
			return;
		}

		$this->tierEvaluator->evaluateAndSync($siteId, $authorId, actorType: 'system');

		$this->pipelineDispatcher?->dispatch(
			$siteId,
			LoyaltyPipelineProvider::TRIGGER_POINTS_EARNED,
			[
				'site_id' => $siteId,
				'user_id' => $authorId,
				'order_id' => 0,
				'points' => $result['entry']->getDeltaPoints(),
				'balance_after' => $result['entry']->getBalanceAfterPoints(),
				'reason' => LoyaltyLedgerEntry::REASON_VERIFIED_REVIEW,
			],
		);
	}
}
