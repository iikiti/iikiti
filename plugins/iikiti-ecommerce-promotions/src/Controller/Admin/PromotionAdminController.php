<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommercePromotions\Controller\Admin;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Plugin\Attribute\RequiresPlugin;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\Extension\EcommerceCore\Security\EcommerceSiteVoter;
use iikiti\Extension\EcommercePromotions\EcommercePromotionsBundle;
use iikiti\Extension\EcommercePromotions\Entity\Promotion;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[RequiresPlugin(EcommercePromotionsBundle::PLUGIN_SLUG)]
#[IsGranted(EcommerceSiteVoter::MANAGE)]
#[Route('/api/admin/ecommerce/promotions')]
final class PromotionAdminController extends AbstractController
{
	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly AuditRecorder $auditRecorder,
	) {
	}

	#[Route('', name: 'api_admin_ecommerce_promotions_list', methods: ['GET'])]
	public function list(): JsonResponse
	{
		$siteId = $this->requireSiteId();
		/** @var list<Promotion> $promotions */
		$promotions = $this->entityManager->getRepository(Promotion::class)->findBy(
			['siteId' => $siteId],
			['priority' => 'DESC', 'id' => 'DESC'],
		);

		return $this->json(array_map($this->serialize(...), $promotions));
	}

	#[Route('/{id}', name: 'api_admin_ecommerce_promotions_get', methods: ['GET'], requirements: ['id' => '\d+'])]
	public function getOne(int $id): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$promo = $this->findForSite($siteId, $id);
		if (null === $promo) {
			return $this->json(['error' => 'Promotion not found.'], 404);
		}

		return $this->json($this->serialize($promo));
	}

	#[Route('', name: 'api_admin_ecommerce_promotions_create', methods: ['POST'])]
	public function create(Request $request): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$data = json_decode($request->getContent(), true);
		if (!is_array($data) || !is_string($data['name'] ?? null) || '' === trim($data['name'])) {
			return $this->json(['error' => 'name is required.'], 422);
		}

		$promo = new Promotion(
			siteId: $siteId,
			name: $data['name'],
			priority: is_int($data['priority'] ?? null) ? $data['priority'] : 0,
			exclusive: is_bool($data['exclusive'] ?? null) && $data['exclusive'],
		);
		$error = $this->applyFields($promo, $data);
		if (null !== $error) {
			return $this->json(['error' => $error], 422);
		}

		$this->entityManager->persist($promo);
		$this->entityManager->flush();

		$this->auditRecorder->record(
			summary: sprintf('Created promotion "%s"', $promo->getName()),
			action: 'ecom_promotion_saved',
			objectType: 'ecommerce_promotions',
			objectId: $promo->getId(),
			siteId: $siteId,
		);

		return $this->json($this->serialize($promo), 201);
	}

	#[Route('/{id}', name: 'api_admin_ecommerce_promotions_update', methods: ['PATCH', 'PUT'], requirements: ['id' => '\d+'])]
	public function update(int $id, Request $request): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$promo = $this->findForSite($siteId, $id);
		if (null === $promo) {
			return $this->json(['error' => 'Promotion not found.'], 404);
		}

		$data = json_decode($request->getContent(), true);
		if (!is_array($data)) {
			return $this->json(['error' => 'Invalid JSON payload.'], 400);
		}

		$error = $this->applyFields($promo, $data);
		if (null !== $error) {
			return $this->json(['error' => $error], 422);
		}

		$this->entityManager->flush();
		$this->auditRecorder->record(
			summary: sprintf('Updated promotion "%s"', $promo->getName()),
			action: 'ecom_promotion_saved',
			objectType: 'ecommerce_promotions',
			objectId: $promo->getId(),
			siteId: $siteId,
		);

		return $this->json($this->serialize($promo));
	}

	#[Route('/{id}', name: 'api_admin_ecommerce_promotions_delete', methods: ['DELETE'], requirements: ['id' => '\d+'])]
	public function delete(int $id): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$promo = $this->findForSite($siteId, $id);
		if (null === $promo) {
			return $this->json(['error' => 'Promotion not found.'], 404);
		}

		$this->entityManager->remove($promo);
		$this->entityManager->flush();

		$this->auditRecorder->record(
			summary: sprintf('Deleted promotion "%s"', $promo->getName()),
			action: 'ecom_promotion_saved',
			objectType: 'ecommerce_promotions',
			objectId: $id,
			siteId: $siteId,
		);

		return $this->json(['deleted' => true]);
	}

	/**
	 * @param array<string, mixed> $data
	 */
	private function applyFields(Promotion $promo, array $data): ?string
	{
		if (isset($data['name']) && is_string($data['name']) && '' !== trim($data['name'])) {
			$promo->setName($data['name']);
		}
		if (isset($data['priority']) && is_int($data['priority'])) {
			$promo->setPriority($data['priority']);
		}
		if (isset($data['exclusive']) && is_bool($data['exclusive'])) {
			$promo->setExclusive($data['exclusive']);
		}
		if (isset($data['enabled']) && is_bool($data['enabled'])) {
			$promo->setEnabled($data['enabled']);
		}
		if (isset($data['rules']) && is_array($data['rules'])) {
			/** @var list<array<string, mixed>> $rules */
			$rules = array_values(array_filter($data['rules'], 'is_array'));
			$promo->setRulesJson($rules);
		}
		if (isset($data['actions']) && is_array($data['actions'])) {
			/** @var list<array<string, mixed>> $actions */
			$actions = array_values(array_filter($data['actions'], 'is_array'));
			$promo->setActionsJson($actions);
		}
		try {
			if (array_key_exists('startsAt', $data)) {
				$promo->setStartsAt(is_string($data['startsAt']) ? new \DateTimeImmutable($data['startsAt']) : null);
			}
			if (array_key_exists('endsAt', $data)) {
				$promo->setEndsAt(is_string($data['endsAt']) ? new \DateTimeImmutable($data['endsAt']) : null);
			}
		} catch (\DateMalformedStringException) {
			return 'startsAt and endsAt must be valid ISO-8601 timestamps.';
		}

		return null;
	}

	/**
	 * @return array<string, mixed>
	 */
	private function serialize(Promotion $promo): array
	{
		return [
			'id' => $promo->getId(),
			'siteId' => $promo->getSiteId(),
			'name' => $promo->getName(),
			'priority' => $promo->getPriority(),
			'exclusive' => $promo->isExclusive(),
			'enabled' => $promo->isEnabled(),
			'rules' => $promo->getRulesJson(),
			'actions' => $promo->getActionsJson(),
			'startsAt' => $promo->getStartsAt()?->format(\DateTimeInterface::ATOM),
			'endsAt' => $promo->getEndsAt()?->format(\DateTimeInterface::ATOM),
		];
	}

	private function findForSite(int $siteId, int $id): ?Promotion
	{
		/** @var Promotion|null $promo */
		$promo = $this->entityManager->getRepository(Promotion::class)->findOneBy([
			'id' => $id,
			'siteId' => $siteId,
		]);

		return $promo;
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
