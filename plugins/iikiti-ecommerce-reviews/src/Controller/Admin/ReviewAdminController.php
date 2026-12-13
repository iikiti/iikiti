<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceReviews\Controller\Admin;

use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Plugin\Attribute\RequiresPlugin;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\Extension\EcommerceCore\Security\EcommerceSiteVoter;
use iikiti\Extension\EcommerceReviews\EcommerceReviewsBundle;
use iikiti\Extension\EcommerceReviews\Service\ProductRatingSummaryService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[RequiresPlugin(EcommerceReviewsBundle::PLUGIN_SLUG)]
#[IsGranted(EcommerceSiteVoter::MANAGE)]
#[Route('/api/admin/ecommerce/reviews')]
final class ReviewAdminController extends AbstractController
{
	public function __construct(
		private readonly ProductRatingSummaryService $summaryService,
		private readonly AuditRecorder $auditRecorder,
	) {
	}

	#[Route('/products/{productId}/rebuild-summary', name: 'api_admin_ecommerce_reviews_rebuild', methods: ['POST'])]
	public function rebuildSummary(int $productId): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$summary = $this->summaryService->recompute($siteId, $productId);

		$this->auditRecorder->record(
			summary: sprintf('Rebuilt rating summary for product #%d', $productId),
			action: 'ecom_review_summary_rebuilt',
			objectType: 'ecommerce_product_rating_summary',
			objectId: $productId,
			siteId: $siteId,
		);

		return $this->json([
			'approvedCount' => $summary->getApprovedCount(),
			'verifiedCount' => $summary->getVerifiedCount(),
			'averageRating' => $summary->getAverageRating(),
		]);
	}

	private function requireSiteId(): int
	{
		if (!SiteRegistry::isInitialized() || !SiteRegistry::hasCurrent()) {
			throw $this->createAccessDeniedException('Site context is required.');
		}
		$siteId = (int) (SiteRegistry::getCurrent()->getId() ?? 0);
		if ($siteId <= 0) {
			throw $this->createAccessDeniedException('Site context is required.');
		}

		return $siteId;
	}
}
