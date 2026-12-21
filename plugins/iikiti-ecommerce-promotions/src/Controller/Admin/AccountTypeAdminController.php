<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommercePromotions\Controller\Admin;

use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Entity\Object\UserGroup;
use iikiti\CMS\Plugin\Attribute\RequiresPlugin;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Security\UserGroupMembershipService;
use iikiti\Extension\EcommerceCore\Security\EcommerceSiteVoter;
use iikiti\Extension\EcommercePromotions\EcommercePromotionsBundle;
use iikiti\Extension\EcommercePromotions\Entity\AccountType;
use iikiti\Extension\EcommercePromotions\Entity\AccountTypeAssignment;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[RequiresPlugin(EcommercePromotionsBundle::PLUGIN_SLUG)]
#[IsGranted(EcommerceSiteVoter::MANAGE)]
#[Route('/api/admin/ecommerce/account-types')]
final class AccountTypeAdminController extends AbstractController
{
	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly AuditRecorder $auditRecorder,
		private readonly UserGroupMembershipService $groupMembershipService,
	) {
	}

	#[Route('', name: 'api_admin_ecommerce_account_types_list', methods: ['GET'])]
	public function list(): JsonResponse
	{
		$siteId = $this->requireSiteId();
		/** @var list<AccountType> $types */
		$types = $this->entityManager->getRepository(AccountType::class)->findBy(
			['siteId' => $siteId],
			['priority' => 'DESC', 'id' => 'ASC'],
		);

		return $this->json(array_map(static fn (AccountType $t): array => $t->toArray(), $types));
	}

	#[Route('/{id}', name: 'api_admin_ecommerce_account_types_get', methods: ['GET'], requirements: ['id' => '\d+'])]
	public function getOne(int $id): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$type = $this->findForSite($siteId, $id);
		if (null === $type) {
			return $this->json(['error' => 'Account type not found.'], 404);
		}

		return $this->json($type->toArray());
	}

	#[Route('', name: 'api_admin_ecommerce_account_types_create', methods: ['POST'])]
	public function create(Request $request): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$data = json_decode($request->getContent(), true);
		if (!is_array($data) || !is_string($data['code'] ?? null) || !is_string($data['name'] ?? null)) {
			return $this->json(['error' => 'code and name are required.'], 422);
		}

		try {
			$type = new AccountType(
				siteId: $siteId,
				code: $data['code'],
				name: $data['name'],
				segment: is_string($data['segment'] ?? null) ? $data['segment'] : AccountType::SEGMENT_ANY,
				defaultDiscountBps: is_int($data['defaultDiscountBps'] ?? null) ? $data['defaultDiscountBps'] : 0,
				discountStackingMode: is_string($data['discountStackingMode'] ?? null) ? $data['discountStackingMode'] : AccountType::STACK_FALLBACK_ONLY,
			);
			$error = $this->applyOptionalFields($siteId, $type, $data);
			if (null !== $error) {
				return $this->json(['error' => $error], 422);
			}
		} catch (\InvalidArgumentException $e) {
			return $this->json(['error' => $e->getMessage()], 422);
		}

		$this->entityManager->persist($type);
		try {
			$this->entityManager->flush();
		} catch (UniqueConstraintViolationException) {
			return $this->json(['error' => 'Account type code already exists for this site.'], 409);
		}

		$this->auditRecorder->record(
			summary: sprintf('Created account type "%s" (%s)', $type->getName(), $type->getCode()),
			action: 'ecom_account_type_saved',
			objectType: 'ecommerce_account_types',
			objectId: $type->getId(),
			siteId: $siteId,
		);

		return $this->json($type->toArray(), 201);
	}

	#[Route('/{id}', name: 'api_admin_ecommerce_account_types_update', methods: ['PATCH', 'PUT'], requirements: ['id' => '\d+'])]
	public function update(int $id, Request $request): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$type = $this->findForSite($siteId, $id);
		if (null === $type) {
			return $this->json(['error' => 'Account type not found.'], 404);
		}

		$previousGroupId = $type->getUserGroupId();
		$previousEnabled = $type->isEnabled();

		$data = json_decode($request->getContent(), true);
		if (!is_array($data)) {
			return $this->json(['error' => 'Invalid JSON payload.'], 400);
		}

		try {
			if (isset($data['name']) && is_string($data['name'])) {
				$type->setName($data['name']);
			}
			if (isset($data['segment']) && is_string($data['segment'])) {
				$type->setSegment($data['segment']);
			}
			if (isset($data['defaultDiscountBps']) && is_int($data['defaultDiscountBps'])) {
				$type->setDefaultDiscountBps($data['defaultDiscountBps']);
			}
			if (isset($data['discountStackingMode']) && is_string($data['discountStackingMode'])) {
				$type->setDiscountStackingMode($data['discountStackingMode']);
			}
			$error = $this->applyOptionalFields($siteId, $type, $data);
			if (null !== $error) {
				return $this->json(['error' => $error], 422);
			}
		} catch (\InvalidArgumentException $e) {
			return $this->json(['error' => $e->getMessage()], 422);
		}

		$this->entityManager->flush();

		// Reconcile linked UserGroup provenance memberships if enabled or userGroupId changed.
		if ($previousGroupId !== $type->getUserGroupId() || $previousEnabled !== $type->isEnabled()) {
			$sourceKey = UserGroupMembershipService::accountTypeSourceKey($id);
			if (!$type->isEnabled() || null === $type->getUserGroupId()) {
				$this->groupMembershipService->removeAllForSource($sourceKey, siteId: $siteId);
			} else {
				/** @var list<AccountTypeAssignment> $assignments */
				$assignments = $this->entityManager->getRepository(AccountTypeAssignment::class)->findBy([
					'siteId' => $siteId,
					'accountTypeId' => $id,
				]);
				$now = new \DateTimeImmutable();
				foreach ($assignments as $assignment) {
					$this->groupMembershipService->reconcileSourceMemberships(
						$sourceKey,
						$assignment->getUserId(),
						$assignment->isActiveAt($now) ? [$type->getUserGroupId()] : [],
						siteId: $siteId,
					);
				}
			}
		}
		$this->auditRecorder->record(
			summary: sprintf('Updated account type "%s" (%s)', $type->getName(), $type->getCode()),
			action: 'ecom_account_type_saved',
			objectType: 'ecommerce_account_types',
			objectId: $type->getId(),
			siteId: $siteId,
		);

		return $this->json($type->toArray());
	}

	#[Route('/{id}', name: 'api_admin_ecommerce_account_types_delete', methods: ['DELETE'], requirements: ['id' => '\d+'])]
	public function delete(int $id): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$type = $this->findForSite($siteId, $id);
		if (null === $type) {
			return $this->json(['error' => 'Account type not found.'], 404);
		}

		$this->groupMembershipService->removeAllForSource(UserGroupMembershipService::accountTypeSourceKey($id));
		$this->entityManager->remove($type);
		$this->entityManager->flush();

		$this->auditRecorder->record(
			summary: sprintf('Deleted account type "%s" (%s)', $type->getName(), $type->getCode()),
			action: 'ecom_account_type_deleted',
			objectType: 'ecommerce_account_types',
			objectId: $id,
			siteId: $siteId,
		);

		return $this->json(['deleted' => true]);
	}

	#[Route('/{id}/assignments', name: 'api_admin_ecommerce_account_types_assign', methods: ['POST'], requirements: ['id' => '\d+'])]
	public function assignUser(int $id, Request $request): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$type = $this->findForSite($siteId, $id);
		if (null === $type) {
			return $this->json(['error' => 'Account type not found.'], 404);
		}

		$data = json_decode($request->getContent(), true);
		if (!is_array($data) || !is_int($data['userId'] ?? null) || $data['userId'] <= 0) {
			return $this->json(['error' => 'Positive integer userId is required.'], 422);
		}
		$userId = $data['userId'];

		$expiresAt = null;
		if (array_key_exists('expiresAt', $data) && null !== $data['expiresAt']) {
			if (!is_string($data['expiresAt'])) {
				return $this->json(['error' => 'expiresAt must be an ISO-8601 string or null.'], 422);
			}
			try {
				$expiresAt = new \DateTimeImmutable($data['expiresAt']);
			} catch (\DateMalformedStringException) {
				return $this->json(['error' => 'expiresAt must be a valid ISO-8601 timestamp.'], 422);
			}
		}

		$admin = $this->getUser();
		$adminId = $admin instanceof User && null !== $admin->getId() ? (int) $admin->getId() : null;

		/** @var AccountTypeAssignment|null $existing */
		$existing = $this->entityManager->getRepository(AccountTypeAssignment::class)->findOneBy([
			'siteId' => $siteId,
			'userId' => $userId,
		]);
		if ($existing instanceof AccountTypeAssignment) {
			$previousTypeId = $existing->getAccountTypeId();
			if ($previousTypeId !== $id) {
				$this->groupMembershipService->reconcileSourceMemberships(
					UserGroupMembershipService::accountTypeSourceKey($previousTypeId),
					$userId,
					[],
					siteId: $siteId,
				);
			}
			$existing->setAccountTypeId($id)->setAssignedByUserId($adminId)->setExpiresAt($expiresAt);
			$assignment = $existing;
		} else {
			$assignment = new AccountTypeAssignment($siteId, $userId, $id, $adminId, $expiresAt);
			$this->entityManager->persist($assignment);
		}
		$this->entityManager->flush();

		$desiredGroups = ($type->isEnabled() && null !== $type->getUserGroupId() && $assignment->isActiveAt(new \DateTimeImmutable())) ?
			[$type->getUserGroupId()] :
			[];
		$this->groupMembershipService->reconcileSourceMemberships(
			UserGroupMembershipService::accountTypeSourceKey($id),
			$userId,
			$desiredGroups,
			siteId: $siteId,
		);

		$this->auditRecorder->record(
			summary: sprintf('Assigned account type %s to user %d', $type->getCode(), $userId),
			action: 'ecom_account_assigned',
			objectType: 'ecommerce_account_type_assignments',
			objectId: $assignment->getId(),
			siteId: $siteId,
		);

		return $this->json([
			'id' => $assignment->getId(),
			'userId' => $userId,
			'accountTypeId' => $id,
			'expiresAt' => $assignment->getExpiresAt()?->format(\DateTimeInterface::ATOM),
		], 201);
	}

	#[Route('/{id}/assignments/{userId}', name: 'api_admin_ecommerce_account_types_revoke', methods: ['DELETE'], requirements: ['id' => '\d+', 'userId' => '\d+'])]
	public function revokeUser(int $id, int $userId): JsonResponse
	{
		$siteId = $this->requireSiteId();
		/** @var AccountTypeAssignment|null $assignment */
		$assignment = $this->entityManager->getRepository(AccountTypeAssignment::class)->findOneBy([
			'siteId' => $siteId,
			'userId' => $userId,
			'accountTypeId' => $id,
		]);
		if (null === $assignment) {
			return $this->json(['error' => 'Assignment not found.'], 404);
		}

		$this->groupMembershipService->reconcileSourceMemberships(
			UserGroupMembershipService::accountTypeSourceKey($id),
			$userId,
			[],
			siteId: $siteId,
		);
		$this->entityManager->remove($assignment);
		$this->entityManager->flush();

		$this->auditRecorder->record(
			summary: sprintf('Revoked account type %d from user %d', $id, $userId),
			action: 'ecom_account_assigned',
			objectType: 'ecommerce_account_type_assignments',
			objectId: $id,
			siteId: $siteId,
		);

		return $this->json(['revoked' => true]);
	}

	/**
	 * @param array<string, mixed> $data
	 */
	private function applyOptionalFields(int $siteId, AccountType $type, array $data): ?string
	{
		if (array_key_exists('description', $data)) {
			$type->setDescription(is_string($data['description']) ? $data['description'] : null);
		}
		if (array_key_exists('badgeLabel', $data)) {
			$type->setBadgeLabel(is_string($data['badgeLabel']) ? $data['badgeLabel'] : null);
		}
		if (array_key_exists('userGroupId', $data)) {
			$gid = is_int($data['userGroupId']) ? $data['userGroupId'] : null;
			if (null !== $gid && !$this->isValidUserGroupForSite($siteId, $gid)) {
				return 'User group does not exist as a valid usergroup on the active site.';
			}
			$type->setUserGroupId($gid);
		}
		if (array_key_exists('allowCoupons', $data) && is_bool($data['allowCoupons'])) {
			$type->setAllowCoupons($data['allowCoupons']);
		}
		if (array_key_exists('taxExemptEligible', $data) && is_bool($data['taxExemptEligible'])) {
			$type->setTaxExemptEligible($data['taxExemptEligible']);
		}
		if (array_key_exists('selectableOnApplication', $data) && is_bool($data['selectableOnApplication'])) {
			$type->setSelectableOnApplication($data['selectableOnApplication']);
		}
		if (array_key_exists('priority', $data) && is_int($data['priority'])) {
			$type->setPriority($data['priority']);
		}
		if (array_key_exists('enabled', $data) && is_bool($data['enabled'])) {
			$type->setEnabled($data['enabled']);
		}

		return null;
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

	private function findForSite(int $siteId, int $id): ?AccountType
	{
		/** @var AccountType|null $type */
		$type = $this->entityManager->getRepository(AccountType::class)->findOneBy([
			'id' => $id,
			'siteId' => $siteId,
		]);

		return $type;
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
