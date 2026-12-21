<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommercePromotions\Controller\Admin;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Entity\Object\UserGroup;
use iikiti\CMS\Plugin\Attribute\RequiresPlugin;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\Extension\EcommerceCore\Security\EcommerceSiteVoter;
use iikiti\Extension\EcommercePromotions\EcommercePromotionsBundle;
use iikiti\Extension\EcommercePromotions\Entity\AccountType;
use iikiti\Extension\EcommercePromotions\Entity\PriceList;
use iikiti\Extension\EcommercePromotions\Entity\PriceListEntry;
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

		return $this->json(array_map($this->serialize(...), $lists));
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
		if (null !== $userGroupId && !$this->isValidUserGroupForSite($siteId, $userGroupId)) {
			return $this->json(['error' => 'User group does not exist as a valid usergroup on the active site.'], 422);
		}

		$accountTypeId = is_int($data['accountTypeId'] ?? null) ? $data['accountTypeId'] : null;
		if (null !== $accountTypeId && !$this->isValidAccountTypeForSite($siteId, $accountTypeId)) {
			return $this->json(['error' => 'Account type does not belong to active site.'], 422);
		}

		$list = new PriceList(
			siteId: $siteId,
			name: $data['name'],
			currencyCode: is_string($data['currencyCode'] ?? null) ? $data['currencyCode'] : 'USD',
			userGroupId: $userGroupId,
			priority: is_int($data['priority'] ?? null) ? $data['priority'] : 0,
		);
		$list->setAccountTypeId($accountTypeId);
		if (isset($data['enabled']) && is_bool($data['enabled'])) {
			$list->setEnabled($data['enabled']);
		}
		try {
			if (array_key_exists('startsAt', $data)) {
				$list->setStartsAt(is_string($data['startsAt']) ? new \DateTimeImmutable($data['startsAt']) : null);
			}
			if (array_key_exists('endsAt', $data)) {
				$list->setEndsAt(is_string($data['endsAt']) ? new \DateTimeImmutable($data['endsAt']) : null);
			}
		} catch (\DateMalformedStringException) {
			return $this->json(['error' => 'startsAt and endsAt must be valid ISO-8601 timestamps.'], 422);
		}

		$this->entityManager->persist($list);
		$this->entityManager->flush();

		$this->auditRecorder->record(
			summary: sprintf('Created price list "%s"', $list->getName()),
			action: 'ecom_promotion_saved',
			objectType: 'ecommerce_price_lists',
			objectId: $list->getId(),
			siteId: $siteId,
		);

		return $this->json($this->serialize($list), 201);
	}

	#[Route('/{id}', name: 'api_admin_ecommerce_price_lists_update', methods: ['PATCH', 'PUT'], requirements: ['id' => '\d+'])]
	public function update(int $id, Request $request): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$list = $this->findListForSite($siteId, $id);
		if (null === $list) {
			return $this->json(['error' => 'Price list not found.'], 404);
		}

		$data = json_decode($request->getContent(), true);
		if (!is_array($data)) {
			return $this->json(['error' => 'Invalid JSON payload.'], 400);
		}

		if (isset($data['name']) && is_string($data['name'])) {
			$list->setName($data['name']);
		}
		if (isset($data['currencyCode']) && is_string($data['currencyCode'])) {
			$list->setCurrencyCode($data['currencyCode']);
		}
		if (isset($data['priority']) && is_int($data['priority'])) {
			$list->setPriority($data['priority']);
		}
		if (isset($data['enabled']) && is_bool($data['enabled'])) {
			$list->setEnabled($data['enabled']);
		}
		if (array_key_exists('userGroupId', $data)) {
			$gid = is_int($data['userGroupId']) ? $data['userGroupId'] : null;
			if (null !== $gid && !$this->isValidUserGroupForSite($siteId, $gid)) {
				return $this->json(['error' => 'User group does not exist as a valid usergroup on the active site.'], 422);
			}
			$list->setUserGroupId($gid);
		}
		if (array_key_exists('accountTypeId', $data)) {
			$atid = is_int($data['accountTypeId']) ? $data['accountTypeId'] : null;
			if (null !== $atid && !$this->isValidAccountTypeForSite($siteId, $atid)) {
				return $this->json(['error' => 'Account type does not belong to active site.'], 422);
			}
			$list->setAccountTypeId($atid);
		}
		try {
			if (array_key_exists('startsAt', $data)) {
				$list->setStartsAt(is_string($data['startsAt']) ? new \DateTimeImmutable($data['startsAt']) : null);
			}
			if (array_key_exists('endsAt', $data)) {
				$list->setEndsAt(is_string($data['endsAt']) ? new \DateTimeImmutable($data['endsAt']) : null);
			}
		} catch (\DateMalformedStringException) {
			return $this->json(['error' => 'startsAt and endsAt must be valid ISO-8601 timestamps.'], 422);
		}

		$this->entityManager->flush();
		$this->auditRecorder->record(
			summary: sprintf('Updated price list "%s"', $list->getName()),
			action: 'ecom_promotion_saved',
			objectType: 'ecommerce_price_lists',
			objectId: $list->getId(),
			siteId: $siteId,
		);

		return $this->json($this->serialize($list));
	}

	#[Route('/{id}', name: 'api_admin_ecommerce_price_lists_delete', methods: ['DELETE'], requirements: ['id' => '\d+'])]
	public function delete(int $id): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$list = $this->findListForSite($siteId, $id);
		if (null === $list) {
			return $this->json(['error' => 'Price list not found.'], 404);
		}

		$this->entityManager->remove($list);
		$this->entityManager->flush();

		$this->auditRecorder->record(
			summary: sprintf('Deleted price list "%s"', $list->getName()),
			action: 'ecom_promotion_saved',
			objectType: 'ecommerce_price_lists',
			objectId: $id,
			siteId: $siteId,
		);

		return $this->json(['deleted' => true]);
	}

	#[Route('/{id}/entries', name: 'api_admin_ecommerce_price_list_entries_list', methods: ['GET'], requirements: ['id' => '\d+'])]
	public function listEntries(int $id): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$list = $this->findListForSite($siteId, $id);
		if (null === $list) {
			return $this->json(['error' => 'Price list not found.'], 404);
		}

		/** @var list<PriceListEntry> $entries */
		$entries = $this->entityManager->getRepository(PriceListEntry::class)->findBy(
			['priceListId' => $id],
			['minQuantity' => 'ASC', 'id' => 'ASC'],
		);

		return $this->json(array_map($this->serializeEntry(...), $entries));
	}

	#[Route('/{id}/entries', name: 'api_admin_ecommerce_price_list_entries_create', methods: ['POST'], requirements: ['id' => '\d+'])]
	public function createEntry(int $id, Request $request): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$list = $this->findListForSite($siteId, $id);
		if (null === $list) {
			return $this->json(['error' => 'Price list not found.'], 404);
		}

		$data = json_decode($request->getContent(), true);
		if (!is_array($data)) {
			return $this->json(['error' => 'Invalid JSON payload.'], 400);
		}

		try {
			$entry = new PriceListEntry(
				priceListId: $id,
				scopeType: is_string($data['scopeType'] ?? null) ? $data['scopeType'] : PriceListEntry::SCOPE_VARIANT,
				scopeId: is_int($data['scopeId'] ?? null) ? $data['scopeId'] : null,
				minQuantity: is_int($data['minQuantity'] ?? null) ? $data['minQuantity'] : 1,
				maxQuantity: is_int($data['maxQuantity'] ?? null) ? $data['maxQuantity'] : null,
				minSubtotalMinor: is_int($data['minSubtotalMinor'] ?? null) ? $data['minSubtotalMinor'] : null,
				discountType: is_string($data['discountType'] ?? null) ? $data['discountType'] : PriceListEntry::DISCOUNT_FIXED_UNIT_PRICE,
				unitPriceMinor: is_int($data['unitPriceMinor'] ?? null) ? $data['unitPriceMinor'] : null,
				percentageBps: is_int($data['percentageBps'] ?? null) ? $data['percentageBps'] : null,
			);
		} catch (\InvalidArgumentException $e) {
			return $this->json(['error' => $e->getMessage()], 422);
		}

		$this->entityManager->persist($entry);
		$this->entityManager->flush();

		$this->auditRecorder->record(
			summary: sprintf('Added entry to price list "%s"', $list->getName()),
			action: 'ecom_promotion_saved',
			objectType: 'ecommerce_price_list_entries',
			objectId: $entry->getId(),
			siteId: $siteId,
		);

		return $this->json($this->serializeEntry($entry), 201);
	}

	#[Route('/{id}/entries/{entryId}', name: 'api_admin_ecommerce_price_list_entries_delete', methods: ['DELETE'], requirements: ['id' => '\d+', 'entryId' => '\d+'])]
	public function deleteEntry(int $id, int $entryId): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$list = $this->findListForSite($siteId, $id);
		if (null === $list) {
			return $this->json(['error' => 'Price list not found.'], 404);
		}

		/** @var PriceListEntry|null $entry */
		$entry = $this->entityManager->getRepository(PriceListEntry::class)->findOneBy([
			'id' => $entryId,
			'priceListId' => $id,
		]);
		if (null === $entry) {
			return $this->json(['error' => 'Price list entry not found.'], 404);
		}

		$this->entityManager->remove($entry);
		$this->entityManager->flush();

		$this->auditRecorder->record(
			summary: sprintf('Deleted entry %d from price list "%s"', $entryId, $list->getName()),
			action: 'ecom_promotion_saved',
			objectType: 'ecommerce_price_list_entries',
			objectId: $entryId,
			siteId: $siteId,
		);

		return $this->json(['deleted' => true]);
	}

	private function isValidUserGroupForSite(int $siteId, int $groupId): bool
	{
		$group = $this->entityManager->find(UserGroup::class, $groupId);
		if (!$group instanceof UserGroup) {
			return false;
		}
		if ((int) $group->getSiteId() !== $siteId) {
			return false;
		}

		return !$group->isSystem() && !$group->isHidden();
	}

	private function isValidAccountTypeForSite(int $siteId, int $accountTypeId): bool
	{
		return null !== $this->entityManager->getRepository(AccountType::class)->findOneBy([
			'id' => $accountTypeId,
			'siteId' => $siteId,
		]);
	}

	private function findListForSite(int $siteId, int $id): ?PriceList
	{
		/** @var PriceList|null $list */
		$list = $this->entityManager->getRepository(PriceList::class)->findOneBy([
			'id' => $id,
			'siteId' => $siteId,
		]);

		return $list;
	}

	/**
	 * @return array<string, mixed>
	 */
	private function serialize(PriceList $pl): array
	{
		return [
			'id' => $pl->getId(),
			'name' => $pl->getName(),
			'userGroupId' => $pl->getUserGroupId(),
			'accountTypeId' => $pl->getAccountTypeId(),
			'currencyCode' => $pl->getCurrencyCode(),
			'priority' => $pl->getPriority(),
			'enabled' => $pl->isEnabled(),
			'startsAt' => $pl->getStartsAt()?->format(\DateTimeInterface::ATOM),
			'endsAt' => $pl->getEndsAt()?->format(\DateTimeInterface::ATOM),
		];
	}

	/**
	 * @return array<string, mixed>
	 */
	private function serializeEntry(PriceListEntry $entry): array
	{
		return [
			'id' => $entry->getId(),
			'priceListId' => $entry->getPriceListId(),
			'scopeType' => $entry->getScopeType(),
			'scopeId' => $entry->getScopeId(),
			'minQuantity' => $entry->getMinQuantity(),
			'maxQuantity' => $entry->getMaxQuantity(),
			'minSubtotalMinor' => $entry->getMinSubtotalMinor(),
			'discountType' => $entry->getDiscountType(),
			'unitPriceMinor' => $entry->getUnitPriceMinor(),
			'percentageBps' => $entry->getPercentageBps(),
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
