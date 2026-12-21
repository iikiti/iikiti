<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommercePromotions\Controller\Admin;

use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Plugin\Attribute\RequiresPlugin;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\Extension\EcommerceCore\Security\EcommerceSiteVoter;
use iikiti\Extension\EcommercePromotions\EcommercePromotionsBundle;
use iikiti\Extension\EcommercePromotions\Entity\CouponCode;
use iikiti\Extension\EcommercePromotions\Entity\Promotion;
use iikiti\Extension\EcommercePromotions\Service\CouponEligibilityEvaluator;
use iikiti\Extension\EcommercePromotions\Service\CouponEvaluationContext;
use iikiti\Extension\EcommercePromotions\Service\CouponRestrictionExpressionValidator;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[RequiresPlugin(EcommercePromotionsBundle::PLUGIN_SLUG)]
#[IsGranted(EcommerceSiteVoter::MANAGE)]
#[Route('/api/admin/ecommerce/coupons')]
final class CouponAdminController extends AbstractController
{
	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly CouponRestrictionExpressionValidator $validator,
		private readonly CouponEligibilityEvaluator $evaluator,
		private readonly AuditRecorder $auditRecorder,
	) {
	}

	#[Route('', name: 'api_admin_ecommerce_coupons_list', methods: ['GET'])]
	public function list(): JsonResponse
	{
		$siteId = $this->requireSiteId();
		/** @var list<CouponCode> $coupons */
		$coupons = $this->entityManager->getRepository(CouponCode::class)->findBy(['siteId' => $siteId], ['id' => 'DESC']);

		return $this->json(array_map($this->serialize(...), $coupons));
	}

	#[Route('', name: 'api_admin_ecommerce_coupons_create', methods: ['POST'])]
	public function create(Request $request): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$data = json_decode($request->getContent(), true);
		if (!is_array($data) || !is_string($data['code'] ?? null) || !is_int($data['promotionId'] ?? null)) {
			return $this->json(['error' => 'code and promotionId are required.'], 422);
		}

		$promotion = $this->entityManager->getRepository(Promotion::class)->findOneBy([
			'id' => $data['promotionId'],
			'siteId' => $siteId,
		]);
		if (null === $promotion) {
			return $this->json(['error' => 'Promotion not found for active site.'], 422);
		}

		try {
			$coupon = new CouponCode($siteId, $data['promotionId'], $data['code']);
			if (isset($data['maxUses']) && is_int($data['maxUses'])) {
				$coupon->setMaxUses($data['maxUses']);
			}
			if (isset($data['maxUsesPerCustomer']) && is_int($data['maxUsesPerCustomer'])) {
				$coupon->setMaxUsesPerCustomer($data['maxUsesPerCustomer']);
			}
			if (isset($data['startsAt']) && is_string($data['startsAt'])) {
				$coupon->setStartsAt(new \DateTimeImmutable($data['startsAt']));
			}
			if (isset($data['expiresAt']) && is_string($data['expiresAt'])) {
				$coupon->setExpiresAt(new \DateTimeImmutable($data['expiresAt']));
			}
		} catch (\InvalidArgumentException|\DateMalformedStringException $e) {
			return $this->json(['error' => $e->getMessage()], 422);
		}
		if (isset($data['requireAuthenticatedIdentity']) && is_bool($data['requireAuthenticatedIdentity'])) {
			$coupon->setRequireAuthenticatedIdentity($data['requireAuthenticatedIdentity']);
		}
		if (array_key_exists('allowStackWithPriceLists', $data) && (null === $data['allowStackWithPriceLists'] || is_bool($data['allowStackWithPriceLists']))) {
			$coupon->setAllowStackWithPriceLists($data['allowStackWithPriceLists']);
		}

		$nodeCount = 0;
		$identityLeafCount = 0;
		if (isset($data['restrictionExpression']) && is_array($data['restrictionExpression'])) {
			try {
				/** @var array<string, mixed> $ast */
				$ast = $data['restrictionExpression'];
				$stats = $this->validator->validate($ast);
				$nodeCount = $stats['nodeCount'];
				$identityLeafCount = $stats['identityLeafCount'];
				$coupon->setRestrictionExpressionJson($ast);
			} catch (\InvalidArgumentException $e) {
				return $this->json(['error' => $e->getMessage()], 422);
			}
		}

		$this->entityManager->persist($coupon);
		try {
			$this->entityManager->flush();
		} catch (UniqueConstraintViolationException) {
			return $this->json(['error' => 'Coupon code already exists for this site.'], 409);
		}

		$this->auditRecorder->record(
			summary: sprintf('Created coupon %s (nodes=%d, identity_leaves=%d)', $coupon->getCodeNormalized(), $nodeCount, $identityLeafCount),
			action: 'ecom_promotion_saved',
			objectType: 'ecommerce_coupons',
			objectId: $coupon->getId(),
			siteId: $siteId,
		);

		return $this->json($this->serialize($coupon), 201);
	}

	#[Route('/dry-run', name: 'api_admin_ecommerce_coupons_dry_run', methods: ['POST'])]
	public function dryRun(Request $request): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$data = json_decode($request->getContent(), true);
		if (!is_array($data)) {
			return $this->json(['error' => 'Invalid JSON payload.'], 400);
		}

		$coupon = new CouponCode($siteId, 1, is_string($data['code'] ?? null) ? $data['code'] : 'DRYRUN');
		if (isset($data['requireAuthenticatedIdentity']) && is_bool($data['requireAuthenticatedIdentity'])) {
			$coupon->setRequireAuthenticatedIdentity($data['requireAuthenticatedIdentity']);
		}
		if (isset($data['restrictionExpression']) && is_array($data['restrictionExpression'])) {
			try {
				/** @var array<string, mixed> $ast */
				$ast = $data['restrictionExpression'];
				$this->validator->validate($ast);
				$coupon->setRestrictionExpressionJson($ast);
			} catch (\InvalidArgumentException $e) {
				return $this->json(['eligible' => false, 'error' => $e->getMessage()], 422);
			}
		}

		$ctx = is_array($data['context'] ?? null) ? $data['context'] : [];
		$evalContext = new CouponEvaluationContext(
			siteId: $siteId,
			isAuthenticated: (bool) ($ctx['isAuthenticated'] ?? false),
			userId: is_int($ctx['userId'] ?? null) ? $ctx['userId'] : null,
			userGroupIds: is_array($ctx['userGroupIds'] ?? null) ? array_values(array_map('intval', $ctx['userGroupIds'])) : [],
			email: is_string($ctx['email'] ?? null) ? $ctx['email'] : null,
			phone: is_string($ctx['phone'] ?? null) ? $ctx['phone'] : null,
			cartSubtotalMinor: is_int($ctx['cartSubtotalMinor'] ?? null) ? $ctx['cartSubtotalMinor'] : 0,
			totalItemQuantity: is_int($ctx['totalItemQuantity'] ?? null) ? $ctx['totalItemQuantity'] : 0,
			productIds: is_array($ctx['productIds'] ?? null) ? array_values(array_map('intval', $ctx['productIds'])) : [],
			taxonomyTermIds: is_array($ctx['taxonomyTermIds'] ?? null) ? array_values(array_map('intval', $ctx['taxonomyTermIds'])) : [],
			isFirstOrder: is_bool($ctx['isFirstOrder'] ?? null) ? $ctx['isFirstOrder'] : null,
			accountTypeId: is_int($ctx['accountTypeId'] ?? null) ? $ctx['accountTypeId'] : null,
		);

		return $this->json(['eligible' => $this->evaluator->isEligible($coupon, $evalContext)]);
	}

	/**
	 * @return array<string, mixed>
	 */
	private function serialize(CouponCode $coupon): array
	{
		return [
			'id' => $coupon->getId(),
			'siteId' => $coupon->getSiteId(),
			'promotionId' => $coupon->getPromotionId(),
			'code' => $coupon->getCodeNormalized(),
			'maxUses' => $coupon->getMaxUses(),
			'maxUsesPerCustomer' => $coupon->getMaxUsesPerCustomer(),
			'usedCount' => $coupon->getUsedCount(),
			'enabled' => $coupon->isEnabled(),
			'startsAt' => $coupon->getStartsAt()?->format(\DateTimeInterface::ATOM),
			'expiresAt' => $coupon->getExpiresAt()?->format(\DateTimeInterface::ATOM),
			'requireAuthenticatedIdentity' => $coupon->isRequireAuthenticatedIdentity(),
			'allowStackWithPriceLists' => $coupon->getAllowStackWithPriceLists(),
			'restrictionExpression' => $coupon->getRestrictionExpressionJson(),
		];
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
