<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceLoyalty\Controller\Admin;

use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Entity\Object\UserGroup;
use iikiti\CMS\Plugin\Attribute\RequiresPlugin;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\Extension\EcommerceCore\Security\EcommerceSiteVoter;
use iikiti\Extension\EcommerceLoyalty\EcommerceLoyaltyBundle;
use iikiti\Extension\EcommerceLoyalty\Entity\LoyaltyAccount;
use iikiti\Extension\EcommerceLoyalty\Entity\LoyaltyLedgerEntry;
use iikiti\Extension\EcommerceLoyalty\Entity\LoyaltyProgram;
use iikiti\Extension\EcommerceLoyalty\Entity\LoyaltyTier;
use iikiti\Extension\EcommerceLoyalty\Entity\LoyaltyTierHistory;
use iikiti\Extension\EcommerceLoyalty\Service\LoyaltyLedgerService;
use iikiti\Extension\EcommerceLoyalty\Service\LoyaltyTierEvaluatorService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Intl\Currencies;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[RequiresPlugin(EcommerceLoyaltyBundle::PLUGIN_SLUG)]
#[IsGranted(EcommerceSiteVoter::MANAGE)]
#[Route('/api/admin/ecommerce/loyalty')]
final class LoyaltyAdminController extends AbstractController
{
	private const int MAX_ABS_ADJUST_POINTS = 100_000_000;

	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly LoyaltyLedgerService $ledgerService,
		private readonly LoyaltyTierEvaluatorService $tierEvaluator,
		private readonly AuditRecorder $auditRecorder,
	) {
	}

	#[Route('/program', name: 'api_admin_ecommerce_loyalty_program_get', methods: ['GET'])]
	public function getProgram(): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$program = $this->entityManager->getRepository(LoyaltyProgram::class)->findOneBy(['siteId' => $siteId]);
		if (!$program instanceof LoyaltyProgram) {
			$program = new LoyaltyProgram($siteId);
		}

		return $this->noStoreJson($program->toArray());
	}

	#[Route('/program', name: 'api_admin_ecommerce_loyalty_program_put', methods: ['PUT'])]
	public function updateProgram(Request $request): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$data = json_decode($request->getContent(), true);
		if (!is_array($data)) {
			return $this->noStoreJson(['error' => 'Invalid JSON body.'], 400);
		}

		$program = $this->entityManager->getRepository(LoyaltyProgram::class)->findOneBy(['siteId' => $siteId]);
		if (!$program instanceof LoyaltyProgram) {
			$program = new LoyaltyProgram($siteId);
			$this->entityManager->persist($program);
		}

		try {
			if (isset($data['enabled'])) {
				$program->setEnabled((bool) $data['enabled']);
			}
			if (is_string($data['pointsName'] ?? null)) {
				$program->setPointsName($data['pointsName']);
			}
			if (is_string($data['baseCurrencyCode'] ?? null)) {
				$currency = strtoupper(trim($data['baseCurrencyCode']));
				if (!Currencies::exists($currency)) {
					return $this->noStoreJson(['error' => sprintf('Unknown currency "%s".', $currency)], 422);
				}
				$program->setBaseCurrencyCode($currency);
			}
			if (isset($data['earnPointsPerUnit'])) {
				$program->setEarnPointsPerUnit((int) $data['earnPointsPerUnit']);
			}
			if (isset($data['redeemPointsPerUnit'])) {
				$program->setRedeemPointsPerUnit((int) $data['redeemPointsPerUnit']);
			}
			if (isset($data['minRedeemPoints'])) {
				$program->setMinRedeemPoints((int) $data['minRedeemPoints']);
			}
			if (isset($data['maxRedeemPercent'])) {
				$program->setMaxRedeemPercent((int) $data['maxRedeemPercent']);
			}
			if (isset($data['earnOnShipping'])) {
				$program->setEarnOnShipping((bool) $data['earnOnShipping']);
			}
			if (isset($data['earnOnTax'])) {
				$program->setEarnOnTax((bool) $data['earnOnTax']);
			}
			if (array_key_exists('defaultExpiryDays', $data)) {
				$program->setDefaultExpiryDays(null === $data['defaultExpiryDays'] || '' === $data['defaultExpiryDays'] ? null : (int) $data['defaultExpiryDays']);
			}
			if (isset($data['expiryWarningDays'])) {
				$program->setExpiryWarningDays((int) $data['expiryWarningDays']);
			}
			if (is_string($data['tierBasis'] ?? null)) {
				$program->setTierBasis($data['tierBasis']);
			}
			if (array_key_exists('tierEvaluationWindowDays', $data)) {
				$program->setTierEvaluationWindowDays(null === $data['tierEvaluationWindowDays'] || '' === $data['tierEvaluationWindowDays'] ? null : (int) $data['tierEvaluationWindowDays']);
			}
			if (isset($data['tierGraceDays'])) {
				$program->setTierGraceDays((int) $data['tierGraceDays']);
			}
			if (isset($data['milestoneSignupPoints'])) {
				$program->setMilestoneSignupPoints((int) $data['milestoneSignupPoints']);
			}
			if (isset($data['milestoneFirstOrderPoints'])) {
				$program->setMilestoneFirstOrderPoints((int) $data['milestoneFirstOrderPoints']);
			}
			if (isset($data['verifiedReviewPoints'])) {
				$program->setVerifiedReviewPoints((int) $data['verifiedReviewPoints']);
			}
			if (isset($data['birthdayPoints'])) {
				$program->setBirthdayPoints((int) $data['birthdayPoints']);
			}
			if (isset($data['birthdayMinAccountAgeDays'])) {
				$program->setBirthdayMinAccountAgeDays((int) $data['birthdayMinAccountAgeDays']);
			}
		} catch (\InvalidArgumentException $e) {
			return $this->noStoreJson(['error' => $e->getMessage()], 422);
		}

		$this->entityManager->flush();

		$this->auditRecorder->record(
			summary: sprintf('Updated loyalty program settings for site #%d', $siteId),
			action: 'ecom_loyalty_program_updated',
			objectType: 'ecommerce_loyalty_programs',
			objectId: $program->getId(),
			siteId: $siteId,
		);

		return $this->noStoreJson($program->toArray());
	}

	#[Route('/tiers', name: 'api_admin_ecommerce_loyalty_tiers_list', methods: ['GET'])]
	public function listTiers(): JsonResponse
	{
		$siteId = $this->requireSiteId();
		/** @var list<LoyaltyTier> $tiers */
		$tiers = $this->entityManager->getRepository(LoyaltyTier::class)->findBy(
			['siteId' => $siteId],
			['rankOrder' => 'ASC'],
		);

		return $this->noStoreJson(array_map(static fn (LoyaltyTier $t): array => $t->toArray(), $tiers));
	}

	#[Route('/tiers', name: 'api_admin_ecommerce_loyalty_tiers_create', methods: ['POST'])]
	public function createTier(Request $request): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$data = json_decode($request->getContent(), true);
		if (!is_array($data)) {
			return $this->noStoreJson(['error' => 'Invalid JSON body.'], 400);
		}

		$slug = trim((string) ($data['slug'] ?? ''));
		$name = trim((string) ($data['name'] ?? ''));
		if ('' === $slug || '' === $name) {
			return $this->noStoreJson(['error' => 'slug and name are required.'], 422);
		}

		$userGroupId = isset($data['userGroupId']) && '' !== $data['userGroupId'] ? (int) $data['userGroupId'] : null;
		if (null !== $userGroupId && !$this->isValidUserGroupForSite($siteId, $userGroupId)) {
			return $this->noStoreJson(['error' => 'userGroupId must be a non-system, non-hidden UserGroup owned by this site.'], 422);
		}

		try {
			$tier = new LoyaltyTier(
				siteId: $siteId,
				slug: $slug,
				name: $name,
				rankOrder: (int) ($data['rankOrder'] ?? 1),
				thresholdValue: (int) ($data['thresholdValue'] ?? 0),
				earnMultiplierBps: (int) ($data['earnMultiplierBps'] ?? 10000),
				userGroupId: $userGroupId,
			);
			if (is_array($data['benefits'] ?? null)) {
				$tier->setBenefits(array_values(array_filter($data['benefits'], 'is_string')));
			}
			if (isset($data['isActive'])) {
				$tier->setIsActive((bool) $data['isActive']);
			}
		} catch (\InvalidArgumentException $e) {
			return $this->noStoreJson(['error' => $e->getMessage()], 422);
		}

		$this->entityManager->persist($tier);
		try {
			$this->entityManager->flush();
		} catch (UniqueConstraintViolationException) {
			return $this->noStoreJson(['error' => 'A tier with that slug or rankOrder already exists on this site.'], 409);
		}

		$this->auditRecorder->record(
			summary: sprintf('Created VIP loyalty tier "%s"', $tier->getSlug()),
			action: 'ecom_loyalty_tier_saved',
			objectType: 'ecommerce_loyalty_tiers',
			objectId: $tier->getId(),
			siteId: $siteId,
		);

		return $this->noStoreJson($tier->toArray(), 201);
	}

	#[Route('/tiers/{id}', name: 'api_admin_ecommerce_loyalty_tiers_update', methods: ['PUT'], requirements: ['id' => '\d+'])]
	public function updateTier(int $id, Request $request): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$tier = $this->entityManager->getRepository(LoyaltyTier::class)->findOneBy(['id' => $id, 'siteId' => $siteId]);
		if (!$tier instanceof LoyaltyTier) {
			return $this->noStoreJson(['error' => 'Tier not found.'], 404);
		}

		$data = json_decode($request->getContent(), true);
		if (!is_array($data)) {
			return $this->noStoreJson(['error' => 'Invalid JSON body.'], 400);
		}

		try {
			if (is_string($data['slug'] ?? null) && '' !== trim($data['slug'])) {
				$tier->setSlug($data['slug']);
			}
			if (is_string($data['name'] ?? null) && '' !== trim($data['name'])) {
				$tier->setName($data['name']);
			}
			if (isset($data['rankOrder'])) {
				$tier->setRankOrder((int) $data['rankOrder']);
			}
			if (isset($data['thresholdValue'])) {
				$tier->setThresholdValue((int) $data['thresholdValue']);
			}
			if (isset($data['earnMultiplierBps'])) {
				$tier->setEarnMultiplierBps((int) $data['earnMultiplierBps']);
			}
			if (array_key_exists('userGroupId', $data)) {
				$ugId = null === $data['userGroupId'] || '' === $data['userGroupId'] ? null : (int) $data['userGroupId'];
				if (null !== $ugId && !$this->isValidUserGroupForSite($siteId, $ugId)) {
					return $this->noStoreJson(['error' => 'userGroupId must be a non-system, non-hidden UserGroup owned by this site.'], 422);
				}
				$tier->setUserGroupId($ugId);
			}
			if (is_array($data['benefits'] ?? null)) {
				$tier->setBenefits(array_values(array_filter($data['benefits'], 'is_string')));
			}
			if (isset($data['isActive'])) {
				$tier->setIsActive((bool) $data['isActive']);
			}
		} catch (\InvalidArgumentException $e) {
			return $this->noStoreJson(['error' => $e->getMessage()], 422);
		}

		try {
			$this->entityManager->flush();
		} catch (UniqueConstraintViolationException) {
			return $this->noStoreJson(['error' => 'A tier with that slug or rankOrder already exists on this site.'], 409);
		}

		$this->auditRecorder->record(
			summary: sprintf('Updated VIP loyalty tier "%s"', $tier->getSlug()),
			action: 'ecom_loyalty_tier_saved',
			objectType: 'ecommerce_loyalty_tiers',
			objectId: $tier->getId(),
			siteId: $siteId,
		);

		return $this->noStoreJson($tier->toArray());
	}

	#[Route('/tiers/{id}', name: 'api_admin_ecommerce_loyalty_tiers_delete', methods: ['DELETE'], requirements: ['id' => '\d+'])]
	public function deleteTier(int $id): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$tier = $this->entityManager->getRepository(LoyaltyTier::class)->findOneBy(['id' => $id, 'siteId' => $siteId]);
		if (!$tier instanceof LoyaltyTier) {
			return $this->noStoreJson(['error' => 'Tier not found.'], 404);
		}

		$slug = $tier->getSlug();
		/** @var list<LoyaltyAccount> $affected */
		$affected = $this->entityManager->getRepository(LoyaltyAccount::class)->findBy([
			'siteId' => $siteId,
			'currentTierId' => $id,
		]);

		// Soft-deactivate first so evaluateAndSync() logs proper tier_deactivated history before hard delete.
		$tier->setIsActive(false);
		$this->entityManager->flush();

		foreach ($affected as $account) {
			$this->tierEvaluator->evaluateAndSync($siteId, $account->getUserId(), forceImmediateDemotion: true);
		}

		$this->entityManager->remove($tier);
		$this->entityManager->flush();

		$this->auditRecorder->record(
			summary: sprintf('Deleted VIP loyalty tier "%s"', $slug),
			action: 'ecom_loyalty_tier_deleted',
			objectType: 'ecommerce_loyalty_tiers',
			objectId: $id,
			siteId: $siteId,
		);

		return $this->noStoreJson(['deleted' => true]);
	}

	#[Route('/accounts', name: 'api_admin_ecommerce_loyalty_accounts_list', methods: ['GET'])]
	public function listAccounts(Request $request): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$limit = max(1, min(100, $request->query->getInt('limit', 50)));
		/** @var list<LoyaltyAccount> $accounts */
		$accounts = $this->entityManager->getRepository(LoyaltyAccount::class)->findBy(
			['siteId' => $siteId],
			['balancePoints' => 'DESC', 'id' => 'DESC'],
			$limit,
		);

		return $this->noStoreJson(array_map(static fn (LoyaltyAccount $a): array => [
			'id' => $a->getId(),
			'userId' => $a->getUserId(),
			'balancePoints' => $a->getBalancePoints(),
			'lifetimeEarnedPoints' => $a->getLifetimeEarnedPoints(),
			'lifetimeRedeemedPoints' => $a->getLifetimeRedeemedPoints(),
			'currentTierId' => $a->getCurrentTierId(),
			'tierGraceUntil' => $a->getTierGraceUntil()?->format(\DateTimeInterface::ATOM),
			'updatedAt' => $a->getUpdatedAt()->format(\DateTimeInterface::ATOM),
		], $accounts));
	}

	#[Route('/accounts/{userId}', name: 'api_admin_ecommerce_loyalty_account_get', methods: ['GET'], requirements: ['userId' => '\d+'])]
	public function getAccount(int $userId): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$account = $this->ledgerService->findAccount($siteId, $userId);
		if (null === $account) {
			return $this->noStoreJson(['error' => 'Loyalty account not found.'], 404);
		}

		/** @var list<LoyaltyLedgerEntry> $ledger */
		$ledger = $this->entityManager->getRepository(LoyaltyLedgerEntry::class)->findBy(
			['siteId' => $siteId, 'accountId' => $account->getId()],
			['createdAt' => 'DESC', 'id' => 'DESC'],
			100,
		);
		/** @var list<LoyaltyTierHistory> $history */
		$history = $this->entityManager->getRepository(LoyaltyTierHistory::class)->findBy(
			['siteId' => $siteId, 'accountId' => $account->getId()],
			['createdAt' => 'DESC', 'id' => 'DESC'],
			50,
		);

		return $this->noStoreJson([
			'id' => $account->getId(),
			'userId' => $account->getUserId(),
			'balancePoints' => $account->getBalancePoints(),
			'lifetimeEarnedPoints' => $account->getLifetimeEarnedPoints(),
			'lifetimeRedeemedPoints' => $account->getLifetimeRedeemedPoints(),
			'currentTierId' => $account->getCurrentTierId(),
			'tierQualifiedAt' => $account->getTierQualifiedAt()?->format(\DateTimeInterface::ATOM),
			'tierGraceUntil' => $account->getTierGraceUntil()?->format(\DateTimeInterface::ATOM),
			'ledger' => array_map(static fn (LoyaltyLedgerEntry $e): array => $e->toArray(), $ledger),
			'tierHistory' => array_map(static fn (LoyaltyTierHistory $h): array => [
				'id' => $h->getId(),
				'fromTierId' => $h->getFromTierId(),
				'toTierId' => $h->getToTierId(),
				'qualifyingValue' => $h->getQualifyingValue(),
				'reason' => $h->getReason(),
				'createdAt' => $h->getCreatedAt()->format(\DateTimeInterface::ATOM),
			], $history),
		]);
	}

	#[Route('/accounts/{userId}/adjust', name: 'api_admin_ecommerce_loyalty_account_adjust', methods: ['POST'], requirements: ['userId' => '\d+'])]
	public function adjustAccount(int $userId, Request $request): JsonResponse
	{
		$siteId = $this->requireSiteId();
		if (!$this->entityManager->find(User::class, $userId) instanceof User) {
			return $this->noStoreJson(['error' => 'User not found.'], 404);
		}

		$data = json_decode($request->getContent(), true);
		if (!is_array($data)) {
			return $this->noStoreJson(['error' => 'Invalid JSON body.'], 400);
		}

		$points = (int) ($data['points'] ?? 0);
		if (0 === $points || \PHP_INT_MIN === $points || abs($points) > self::MAX_ABS_ADJUST_POINTS) {
			return $this->noStoreJson(['error' => sprintf('points must be non-zero and within ±%d.', self::MAX_ABS_ADJUST_POINTS)], 422);
		}

		// Always namespace caller-supplied idempotency keys to prevent cross-user reads or reserving system keys.
		$idempotencyKey = is_string($data['idempotencyKey'] ?? null) && '' !== trim($data['idempotencyKey']) ?
			sprintf('admin_adj:%d:%d:%s', $siteId, $userId, hash('sha256', trim($data['idempotencyKey']))) :
			sprintf('admin_adj:%d:%d:%s', $siteId, $userId, bin2hex(random_bytes(8)));
		$qualifying = (bool) ($data['qualifying'] ?? false);
		$note = is_string($data['reason'] ?? null) ? substr(trim($data['reason']), 0, 200) : '';
		$expiresAt = null;
		if (is_string($data['expiresAt'] ?? null) && '' !== trim($data['expiresAt'])) {
			try {
				$expiresAt = new \DateTimeImmutable($data['expiresAt']);
			} catch (\Exception) {
				return $this->noStoreJson(['error' => 'Invalid expiresAt timestamp.'], 422);
			}
		}

		$meta = '' !== $note ? ['note' => $note] : null;
		if ($points > 0) {
			$entry = $this->ledgerService->credit(
				siteId: $siteId,
				userId: $userId,
				points: $points,
				reason: LoyaltyLedgerEntry::REASON_ADMIN_ADJUSTMENT,
				idempotencyKey: $idempotencyKey,
				qualifyingPoints: $qualifying ? $points : 0,
				referenceType: 'admin',
				expiresAt: $expiresAt,
				metadata: $meta,
				actorType: 'user',
				auditAction: 'ecom_loyalty_points_adjusted',
			);
		} else {
			/** @var LoyaltyLedgerEntry $entry */
			$entry = $this->entityManager->wrapInTransaction(fn (): LoyaltyLedgerEntry => $this->ledgerService->clawbackInTransaction(
				siteId: $siteId,
				userId: $userId,
				clawbackPoints: abs($points),
				idempotencyKey: $idempotencyKey,
				referenceType: 'admin',
				referenceId: 0,
				metadata: $meta,
				reason: LoyaltyLedgerEntry::REASON_ADMIN_ADJUSTMENT,
				qualifying: $qualifying,
			));
			$this->auditRecorder->record(
				summary: sprintf('Admin adjusted loyalty points by %d for user #%d', $points, $userId),
				action: 'ecom_loyalty_points_adjusted',
				objectType: 'ecommerce_loyalty_accounts',
				objectId: $entry->getAccountId(),
				siteId: $siteId,
			);
		}

		$this->tierEvaluator->evaluateAndSync($siteId, $userId, actorType: 'user');

		return $this->noStoreJson($entry->toArray(), 201);
	}

	#[Route('/accounts/{userId}/recalculate-tier', name: 'api_admin_ecommerce_loyalty_account_recalc_tier', methods: ['POST'], requirements: ['userId' => '\d+'])]
	public function recalculateTier(int $userId): JsonResponse
	{
		$siteId = $this->requireSiteId();
		if (!$this->entityManager->find(User::class, $userId) instanceof User) {
			return $this->noStoreJson(['error' => 'User not found.'], 404);
		}

		$tier = $this->tierEvaluator->evaluateAndSync($siteId, $userId, actorType: 'user', forceImmediateDemotion: true);

		return $this->noStoreJson([
			'userId' => $userId,
			'currentTier' => $tier?->toArray(),
		]);
	}

	private function isValidUserGroupForSite(int $siteId, int $groupId): bool
	{
		/** @var UserGroup|null $group */
		$group = $this->entityManager->find(UserGroup::class, $groupId);
		if (!$group instanceof UserGroup) {
			return false;
		}
		if ($group->getSiteId() !== $siteId) {
			return false;
		}

		return !$group->isSystem() && !$group->isHidden();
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

	/**
	 * @param array<string|int, mixed> $payload
	 */
	private function noStoreJson(array $payload, int $status = 200): JsonResponse
	{
		$response = $this->json($payload, $status);
		$response->headers->set('Cache-Control', 'private, no-store');

		return $response;
	}
}
