<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceAbandonedCart\Controller\Admin;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Plugin\Attribute\RequiresPlugin;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\Extension\EcommerceAbandonedCart\EcommerceAbandonedCartBundle;
use iikiti\Extension\EcommerceAbandonedCart\Entity\AbandonedCartRecovery;
use iikiti\Extension\EcommerceAbandonedCart\Entity\AbandonedCartSequence;
use iikiti\Extension\EcommerceCore\Security\EcommerceSiteVoter;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[RequiresPlugin(EcommerceAbandonedCartBundle::PLUGIN_SLUG)]
#[IsGranted(EcommerceSiteVoter::MANAGE)]
#[Route('/api/admin/ecommerce/abandoned-carts')]
final class AbandonedCartAdminController extends AbstractController
{
	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly AuditRecorder $auditRecorder,
	) {
	}

	#[Route('/sequences', name: 'api_admin_ecommerce_ac_sequences_list', methods: ['GET'])]
	public function listSequences(): JsonResponse
	{
		$siteId = $this->requireSiteId();
		/** @var list<AbandonedCartSequence> $steps */
		$steps = $this->entityManager->getRepository(AbandonedCartSequence::class)->findBy(
			['siteId' => $siteId],
			['stepNumber' => 'ASC'],
		);

		return $this->json(array_map(static fn (AbandonedCartSequence $s): array => [
			'id' => $s->getId(),
			'stepNumber' => $s->getStepNumber(),
			'delayMinutes' => $s->getDelayMinutes(),
			'senderKey' => $s->getSenderKey(),
			'subjectOverride' => $s->getSubjectOverride(),
			'couponPromotionId' => $s->getCouponPromotionId(),
			'couponExpiryHours' => $s->getCouponExpiryHours(),
			'enabled' => $s->isEnabled(),
		], $steps));
	}

	#[Route('/sequences', name: 'api_admin_ecommerce_ac_sequences_save', methods: ['POST'])]
	public function saveSequence(Request $request): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$data = json_decode($request->getContent(), true);
		if (!is_array($data) || !is_int($data['stepNumber'] ?? null) || $data['stepNumber'] < 1) {
			return $this->json(['error' => 'Valid stepNumber (>= 1) is required.'], 422);
		}

		/** @var AbandonedCartSequence|null $step */
		$step = $this->entityManager->getRepository(AbandonedCartSequence::class)->findOneBy([
			'siteId' => $siteId,
			'stepNumber' => $data['stepNumber'],
		]);
		if (null === $step) {
			$step = new AbandonedCartSequence($siteId, $data['stepNumber'], is_int($data['delayMinutes'] ?? null) ? $data['delayMinutes'] : 60);
			$this->entityManager->persist($step);
		}
		if (is_int($data['delayMinutes'] ?? null)) {
			$step->setDelayMinutes($data['delayMinutes']);
		}
		if (is_string($data['subjectOverride'] ?? null)) {
			$step->setSubjectOverride($data['subjectOverride']);
		}
		if (array_key_exists('couponPromotionId', $data)) {
			$promoId = is_int($data['couponPromotionId']) ? $data['couponPromotionId'] : null;
			if (null !== $promoId) {
				$exists = (bool) $this->entityManager->getConnection()->fetchOne(
					'SELECT 1 FROM ecommerce_promotions WHERE id = :id AND site_id = :siteId',
					['id' => $promoId, 'siteId' => $siteId],
				);
				if (!$exists) {
					return $this->json(['error' => 'Promotion not found for this site.'], 422);
				}
			}
			$step->setCouponPromotionId($promoId);
		}
		if (array_key_exists('couponExpiryHours', $data)) {
			$step->setCouponExpiryHours(is_int($data['couponExpiryHours']) ? $data['couponExpiryHours'] : null);
		}
		if (is_bool($data['enabled'] ?? null)) {
			$step->setEnabled($data['enabled']);
		}

		$this->entityManager->flush();

		$this->auditRecorder->record(
			summary: sprintf('Saved abandoned cart sequence step %d', $step->getStepNumber()),
			action: 'ecom_ac_sequence_saved',
			objectType: 'ecommerce_abandoned_cart_sequences',
			objectId: $step->getId(),
			siteId: $siteId,
		);

		return $this->json(['id' => $step->getId(), 'stepNumber' => $step->getStepNumber()], 200);
	}

	#[Route('/recoveries', name: 'api_admin_ecommerce_ac_recoveries_list', methods: ['GET'])]
	public function listRecoveries(): JsonResponse
	{
		$siteId = $this->requireSiteId();
		/** @var list<AbandonedCartRecovery> $rows */
		$rows = $this->entityManager->getRepository(AbandonedCartRecovery::class)->findBy(
			['siteId' => $siteId],
			['id' => 'DESC'],
			100,
		);

		return $this->json(array_map(static fn (AbandonedCartRecovery $r): array => [
			'id' => $r->getId(),
			'cartId' => $r->getCartId(),
			'status' => $r->getStatus(),
			'lastStepSent' => $r->getLastStepSent(),
			'consentGranted' => $r->isConsentGranted(),
			'recoveredOrderId' => $r->getRecoveredOrderId(),
		], $rows));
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
