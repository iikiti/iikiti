<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceReviews\Controller\Api;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Plugin\Attribute\RequiresPlugin;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\Extension\Comments\Entity\Comment;
use iikiti\Extension\Comments\Service\CommentSubmissionService;
use iikiti\Extension\EcommerceCatalog\Entity\Product;
use iikiti\Extension\EcommerceReviews\EcommerceReviewsBundle;
use iikiti\Extension\EcommerceReviews\Entity\ProductReviewMeta;
use iikiti\Extension\EcommerceReviews\Service\OrderOwnershipVerifier;
use iikiti\Extension\EcommerceReviews\Service\ProductRatingSummaryService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;

#[RequiresPlugin(EcommerceReviewsBundle::PLUGIN_SLUG)]
#[Route('/api/ecommerce/v1/products/{slug}/reviews')]
final class StorefrontReviewController extends AbstractController
{
	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly CommentSubmissionService $commentSubmissionService,
		private readonly OrderOwnershipVerifier $ownershipVerifier,
		private readonly ProductRatingSummaryService $summaryService,
		private readonly AuditRecorder $auditRecorder,
		#[Autowire(service: 'limiter.ecommerce_review_submit')]
		private readonly RateLimiterFactory $reviewSubmitLimiter,
		#[Autowire('%kernel.secret%')]
		private readonly string $appSecret,
	) {
	}

	#[Route('', name: 'api_ecommerce_v1_product_reviews_list', methods: ['GET'])]
	public function list(string $slug, Request $request): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$product = $this->findProductBySlug($siteId, $slug);
		if (null === $product || null === $product->getId()) {
			return $this->json(['error' => 'Product not found.'], 404);
		}

		$verifiedOnly = '1' === $request->query->getString('verifiedOnly', '0');
		$sql = "SELECT m.id, m.comment_id, m.rating, m.title, m.verified_buyer, m.helpful_count
			FROM ecommerce_product_review_meta m
			INNER JOIN objects c ON c.id = m.comment_id AND c.site_id = m.site_id
			WHERE m.site_id = :siteId
			  AND m.product_id = :productId
			  AND c.comment_status = 'approved'";
		if ($verifiedOnly) {
			$sql .= ' AND m.verified_buyer = TRUE';
		}
		$sql .= ' ORDER BY m.id DESC LIMIT 50';

		$rows = $this->entityManager->getConnection()->fetchAllAssociative($sql, [
			'siteId' => $siteId,
			'productId' => (int) $product->getId(),
		]);
		$summary = $this->summaryService->findSummary($siteId, (int) $product->getId());

		return $this->json([
			'summary' => null !== $summary ? [
				'approvedCount' => $summary->getApprovedCount(),
				'verifiedCount' => $summary->getVerifiedCount(),
				'averageRating' => $summary->getAverageRating(),
				'histogram' => $summary->getHistogram(),
			] : null,
			'reviews' => array_map(static fn (array $r): array => [
				'id' => (int) $r['id'],
				'commentId' => (int) $r['comment_id'],
				'rating' => (int) $r['rating'],
				'title' => is_string($r['title'] ?? null) ? $r['title'] : null,
				'verifiedBuyer' => (bool) ($r['verified_buyer'] ?? false),
				'helpfulCount' => (int) ($r['helpful_count'] ?? 0),
			], $rows),
		]);
	}

	#[Route('', name: 'api_ecommerce_v1_product_reviews_submit', methods: ['POST'])]
	public function submit(string $slug, Request $request): JsonResponse
	{
		$siteId = $this->requireSiteId();
		if (!$this->reviewSubmitLimiter->create($request->getClientIp() ?? 'unknown')->consume(1)->isAccepted()) {
			return $this->json(['error' => 'Rate limit exceeded.'], 429);
		}

		$product = $this->findProductBySlug($siteId, $slug);
		if (null === $product || null === $product->getId()) {
			return $this->json(['error' => 'Product not found.'], 404);
		}

		$data = json_decode($request->getContent(), true);
		if (!is_array($data) || !is_int($data['rating'] ?? null) || $data['rating'] < 1 || $data['rating'] > 5 || !is_string($data['body'] ?? null) || '' === trim($data['body'])) {
			return $this->json(['error' => 'Rating (1-5) and non-empty review body are required.'], 422);
		}

		$user = $this->getUser();
		$userId = $user instanceof User && null !== $user->getId() ? (int) $user->getId() : null;
		$email = null !== $userId
			? strtolower($user->getUserIdentifier())
			: (is_string($data['email'] ?? null) ? strtolower(trim($data['email'])) : '');
		$authorKey = hash_hmac('sha256', null !== $userId ? sprintf('u:%d:%d', $siteId, $userId) : sprintf('e:%d:%s', $siteId, $email), $this->appSecret);

		$site = SiteRegistry::getCurrent();
		$productId = (int) $product->getId();
		$result = $this->entityManager->wrapInTransaction(function () use ($siteId, $productId, $authorKey, $site, $product, $request, $data, $user, $userId, $email): array {
			$lockKey = sprintf('ecom_review:%d:%d:%s', $siteId, $productId, $authorKey);
			$this->entityManager->getConnection()->executeStatement(
				'SELECT pg_advisory_xact_lock(hashtextextended(:lockKey, 0))',
				['lockKey' => $lockKey],
			);

			$existing = $this->entityManager->getRepository(ProductReviewMeta::class)->findOneBy([
				'siteId' => $siteId,
				'productId' => $productId,
				'authorKey' => $authorKey,
			]);
			if (null !== $existing) {
				return ['outcome' => 'duplicate'];
			}

			$submission = $this->commentSubmissionService->submit($site, $product, $request, [
				'body' => $data['body'],
				'author_name' => is_string($data['authorName'] ?? null) ? $data['authorName'] : ($user instanceof User ? $user->getUsername() : 'Customer'),
				'author_email' => $email,
			]);

			if (true === ($submission['silentReject'] ?? false) || !($submission['comment'] ?? null) instanceof Comment) {
				return ['outcome' => 'silent_reject'];
			}

			/** @var Comment $comment */
			$comment = $submission['comment'];
			// Only verify purchase ownership for authenticated users (never trust unverified guest email).
			$verifiedOrderId = null !== $userId
				? $this->ownershipVerifier->findVerifiedOrderId($siteId, $productId, $userId, null)
				: null;

			$meta = new ProductReviewMeta(
				siteId: $siteId,
				commentId: (int) $comment->getId(),
				productId: $productId,
				authorKey: $authorKey,
				rating: $data['rating'],
				title: is_string($data['title'] ?? null) ? $data['title'] : null,
				verifiedBuyer: null !== $verifiedOrderId,
				verifiedOrderId: $verifiedOrderId,
			);
			$this->entityManager->persist($meta);
			$this->entityManager->flush();

			return ['outcome' => 'created', 'meta' => $meta, 'comment' => $comment];
		});

		if ('duplicate' === $result['outcome']) {
			return $this->json(['error' => 'You have already reviewed this product.'], 409);
		}
		if ('silent_reject' === $result['outcome']) {
			return $this->json(['status' => 'accepted'], 202);
		}

		/** @var ProductReviewMeta $meta */
		$meta = $result['meta'];
		/** @var Comment $comment */
		$comment = $result['comment'];

		if (Comment::STATUS_APPROVED === $comment->getStatus()) {
			$this->summaryService->recompute($siteId, $productId);
		}

		$this->auditRecorder->record(
			summary: sprintf('Submitted %d-star product review for product #%d', $meta->getRating(), $productId),
			action: 'ecom_review_submitted',
			objectType: 'ecommerce_product_review_meta',
			objectId: $meta->getId(),
			siteId: $siteId,
		);

		$payload = [
			'id' => $meta->getId(),
			'commentId' => $meta->getCommentId(),
			'rating' => $meta->getRating(),
			'status' => $comment->getStatus(),
		];
		if (null !== $userId) {
			$payload['verifiedBuyer'] = $meta->isVerifiedBuyer();
		}

		return $this->json($payload, 201);
	}

	private function findProductBySlug(int $siteId, string $slug): ?Product
	{
		/** @var Product|null $product */
		$product = $this->entityManager->getRepository(Product::class)->findOneBy([
			'site' => $siteId,
			'slug' => $slug,
		]);

		return $product;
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
