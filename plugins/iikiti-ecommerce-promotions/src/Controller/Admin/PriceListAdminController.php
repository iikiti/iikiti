<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommercePromotions\Controller\Admin;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Plugin\Attribute\RequiresPlugin;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\Extension\EcommerceCore\Security\EcommerceSiteVoter;
use iikiti\Extension\EcommercePromotions\EcommercePromotionsBundle;
use iikiti\Extension\EcommercePromotions\Entity\PriceList;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[RequiresPlugin(EcommercePromotionsBundle::PLUGIN_SLUG)]
#[IsGranted(EcommerceSiteVoter::MANAGE)]
#[Route('/api/admin/ecommerce/price-lists')]
final class PriceListAdminController extends AbstractController
{
	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly AuditRecorder $auditRecorder,
	) {
	}

	#[Route('', name: 'api_admin_ecommerce_price_lists_list', methods: ['GET'])]
	public function list(): JsonResponse
	{
		$siteId = $this->requireSiteId();
		/** @var list<PriceList> $lists */
		$lists = $this->entityManager->getRepository(PriceList::class)->findBy(['siteId' => $siteId], ['priority' => 'DESC']);

		return $this->json(array_map(static fn (PriceList $pl): array => [
			'id' => $pl->getId(),
			'name' => $pl->getName(),
			'userGroupId' => $pl->getUserGroupId(),
			'currencyCode' => $pl->getCurrencyCode(),
			'priority' => $pl->getPriority(),
			'enabled' => $pl->isEnabled(),
		], $lists));
	}

	#[Route('', name: 'api_admin_ecommerce_price_lists_create', methods: ['POST'])]
	public function create(Request $request): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$data = json_decode($request->getContent(), true);
		if (!is_array($data) || !is_string($data['name'] ?? null)) {
			return $this->json(['error' => 'name is required.'], 422);
		}

		$userGroupId = is_int($data['userGroupId'] ?? null) ? $data['userGroupId'] : null;
		if (null !== $userGroupId) {
			$exists = (int) $this->entityManager->getConnection()->fetchOne(
				'SELECT COUNT(*) FROM objects WHERE id = :id AND site_id = :siteId',
				['id' => $userGroupId, 'siteId' => $siteId],
			);
			if ($exists < 1) {
				return $this->json(['error' => 'User group does not belong to active site.'], 422);
			}
		}

		$list = new PriceList(
			siteId: $siteId,
			name: $data['name'],
			currencyCode: is_string($data['currencyCode'] ?? null) ? $data['currencyCode'] : 'USD',
			userGroupId: $userGroupId,
			priority: is_int($data['priority'] ?? null) ? $data['priority'] : 0,
		);
		$this->entityManager->persist($list);
		$this->entityManager->flush();

		$this->auditRecorder->record(
			summary: sprintf('Created price list "%s"', $list->getName()),
			action: 'ecom_promotion_saved',
			objectType: 'ecommerce_price_lists',
			objectId: $list->getId(),
			siteId: $siteId,
		);

		return $this->json(['id' => $list->getId(), 'name' => $list->getName()], 201);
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
