<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceLoyalty\Controller\Api;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Plugin\Attribute\RequiresPlugin;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\Extension\EcommerceCore\Money\Money;
use iikiti\Extension\EcommerceLoyalty\EcommerceLoyaltyBundle;
use iikiti\Extension\EcommerceLoyalty\Entity\LoyaltyLedgerEntry;
use iikiti\Extension\EcommerceLoyalty\Entity\LoyaltyProgram;
use iikiti\Extension\EcommerceLoyalty\Portal\LoyaltyPortalProvider;
use iikiti\Extension\EcommerceLoyalty\Service\LoyaltyConversionService;
use iikiti\Extension\EcommerceLoyalty\Service\LoyaltyLedgerService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Intl\Currencies;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[RequiresPlugin(EcommerceLoyaltyBundle::PLUGIN_SLUG)]
#[IsGranted('IS_AUTHENTICATED_FULLY')]
#[Route('/api/ecommerce/v1/loyalty')]
final class StorefrontLoyaltyController extends AbstractController
{
	private const int MAX_AMOUNT_MINOR = 1_000_000_000_000;
	private const int MAX_POINTS = 100_000_000;

	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly LoyaltyPortalProvider $portalProvider,
		private readonly LoyaltyLedgerService $ledgerService,
		private readonly LoyaltyConversionService $conversionService,
		#[Autowire(service: 'limiter.ecommerce_loyalty_read')]
		private readonly RateLimiterFactory $readLimiter,
		#[Autowire(service: 'limiter.ecommerce_loyalty_write')]
		private readonly RateLimiterFactory $writeLimiter,
	) {
	}

	#[Route('/summary', name: 'api_ecommerce_v1_loyalty_summary', methods: ['GET'])]
	public function summary(): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$userId = $this->requireUserId();
		if (null === $userId) {
			return $this->noStoreJson(['error' => 'Authentication required.'], 401);
		}
		if (!$this->consumeRateLimit($this->readLimiter, $siteId, $userId)) {
			return $this->noStoreJson(['error' => 'Too many requests.'], 429);
		}

		$summary = $this->portalProvider->getCustomerLoyaltySummary($siteId, $userId, 20);
		if (null === $summary) {
			return $this->noStoreJson(['enabled' => false]);
		}

		return $this->noStoreJson(['enabled' => true] + $summary);
	}

	#[Route('/ledger', name: 'api_ecommerce_v1_loyalty_ledger', methods: ['GET'])]
	public function ledger(Request $request): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$userId = $this->requireUserId();
		if (null === $userId) {
			return $this->noStoreJson(['error' => 'Authentication required.'], 401);
		}
		if (!$this->consumeRateLimit($this->readLimiter, $siteId, $userId)) {
			return $this->noStoreJson(['error' => 'Too many requests.'], 429);
		}

		$page = max(1, $request->query->getInt('page', 1));
		$limit = max(1, min(50, $request->query->getInt('limit', 20)));
		$offset = ($page - 1) * $limit;

		$account = $this->ledgerService->findAccount($siteId, $userId);
		if (null === $account) {
			return $this->noStoreJson(['items' => [], 'page' => $page, 'limit' => $limit, 'total' => 0]);
		}

		$repo = $this->entityManager->getRepository(LoyaltyLedgerEntry::class);
		$total = $repo->count(['siteId' => $siteId, 'accountId' => $account->getId()]);
		/** @var list<LoyaltyLedgerEntry> $entries */
		$entries = $repo->findBy(
			['siteId' => $siteId, 'accountId' => $account->getId()],
			['createdAt' => 'DESC', 'id' => 'DESC'],
			$limit,
			$offset,
		);

		return $this->noStoreJson([
			'items' => array_map(static fn (LoyaltyLedgerEntry $e): array => $e->toArray(), $entries),
			'page' => $page,
			'limit' => $limit,
			'total' => $total,
		]);
	}

	#[Route('/preview-redemption', name: 'api_ecommerce_v1_loyalty_preview_redemption', methods: ['POST'])]
	public function previewRedemption(Request $request): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$userId = $this->requireUserId();
		if (null === $userId) {
			return $this->noStoreJson(['error' => 'Authentication required.'], 401);
		}
		if (!$this->consumeRateLimit($this->readLimiter, $siteId, $userId)) {
			return $this->noStoreJson(['error' => 'Too many requests.'], 429);
		}

		/** @var LoyaltyProgram|null $program */
		$program = $this->entityManager->getRepository(LoyaltyProgram::class)->findOneBy([
			'siteId' => $siteId,
			'enabled' => true,
		]);
		if (null === $program) {
			return $this->noStoreJson(['error' => 'Loyalty program is not enabled.'], 404);
		}

		$data = json_decode($request->getContent(), true);
		if (!is_array($data)) {
			return $this->noStoreJson(['error' => 'Invalid JSON body.'], 400);
		}

		$currency = strtoupper(trim((string) ($data['currencyCode'] ?? $program->getBaseCurrencyCode())));
		if (!Currencies::exists($currency)) {
			return $this->noStoreJson(['error' => sprintf('Unknown currency "%s".', $currency)], 422);
		}

		$orderDueMinor = (int) ($data['amountMinor'] ?? 0);
		$requestedPoints = (int) ($data['points'] ?? 0);
		if ($orderDueMinor < 0 || $orderDueMinor > self::MAX_AMOUNT_MINOR || $requestedPoints < 0 || $requestedPoints > self::MAX_POINTS) {
			return $this->noStoreJson(['error' => 'amountMinor or points value is out of range.'], 422);
		}

		$account = $this->ledgerService->findAccount($siteId, $userId);
		$redeemable = null !== $account && $account->getBalancePoints() > 0 ?
			min($account->getBalancePoints(), $this->ledgerService->getRedeemablePoints($siteId, (int) $account->getId())) :
			0;

		try {
			$maxAllowedMinor = LoyaltyConversionService::computeMaxRedeemableMinor($orderDueMinor, $program->getMaxRedeemPercent());
			$maxPointsForCap = $maxAllowedMinor > 0 ?
				$this->conversionService->moneyToPoints($program, Money::ofMinor($maxAllowedMinor, $currency)) :
				0;

			$pointsToRedeem = min($requestedPoints > 0 ? $requestedPoints : $maxPointsForCap, $redeemable, $maxPointsForCap);
			$eligible = $pointsToRedeem >= $program->getMinRedeemPoints() && $pointsToRedeem > 0;
			$discountMinor = $eligible ?
				min($maxAllowedMinor, $this->conversionService->pointsToMoney($program, $pointsToRedeem, $currency)->amountMinor) :
				0;
		} catch (\InvalidArgumentException|\RuntimeException $e) {
			return $this->noStoreJson(['error' => $e->getMessage()], 422);
		}

		return $this->noStoreJson([
			'eligible' => $eligible,
			'redeemablePoints' => $redeemable,
			'pointsToRedeem' => $eligible ? $pointsToRedeem : 0,
			'minRedeemPoints' => $program->getMinRedeemPoints(),
			'discountMinor' => $discountMinor,
			'remainingDueMinor' => max(0, $orderDueMinor - $discountMinor),
			'currencyCode' => $currency,
		]);
	}

	#[Route('/birthday', name: 'api_ecommerce_v1_loyalty_birthday', methods: ['PUT'])]
	public function updateBirthday(Request $request): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$userId = $this->requireUserId();
		if (null === $userId) {
			return $this->noStoreJson(['error' => 'Authentication required.'], 401);
		}
		if (!$this->consumeRateLimit($this->writeLimiter, $siteId, $userId)) {
			return $this->noStoreJson(['error' => 'Too many requests.'], 429);
		}

		/** @var LoyaltyProgram|null $program */
		$program = $this->entityManager->getRepository(LoyaltyProgram::class)->findOneBy([
			'siteId' => $siteId,
			'enabled' => true,
		]);
		if (null === $program || $program->getBirthdayPoints() <= 0) {
			return $this->noStoreJson(['error' => 'Birthday rewards are not enabled for this site.'], 404);
		}

		$data = json_decode($request->getContent(), true);
		if (!is_array($data)) {
			return $this->noStoreJson(['error' => 'Invalid JSON body.'], 400);
		}

		$month = (int) ($data['birthMonth'] ?? 0);
		$day = (int) ($data['birthDay'] ?? 0);
		// Validate against a leap year so Feb 29 is accepted.
		if ($month < 1 || $month > 12 || $day < 1 || !checkdate($month, $day, 2024)) {
			return $this->noStoreJson(['error' => 'Invalid birth month or day.'], 422);
		}

		$now = new \DateTimeImmutable();
		try {
			$account = $this->entityManager->wrapInTransaction(function () use ($siteId, $userId, $month, $day, $now) {
				$locked = $this->ledgerService->acquireAccountLock($siteId, $userId);
				$lockedUntil = $locked->getBirthdayLockedUntil();
				if (null !== $lockedUntil && $lockedUntil > $now) {
					throw new \DomainException(sprintf('Birthday cannot be changed until %s.', $lockedUntil->format('Y-m-d')));
				}
				$locked->setBirthday($month, $day, $now->modify('+365 days'));
				$this->entityManager->flush();

				return $locked;
			});
		} catch (\DomainException $e) {
			return $this->noStoreJson(['error' => $e->getMessage()], 409);
		}

		return $this->noStoreJson([
			'birthMonth' => $account->getBirthMonth(),
			'birthDay' => $account->getBirthDay(),
			'birthdayLockedUntil' => $account->getBirthdayLockedUntil()?->format(\DateTimeInterface::ATOM),
			'isBirthdayLocked' => true,
		]);
	}

	private function consumeRateLimit(RateLimiterFactory $factory, int $siteId, int $userId): bool
	{
		return $factory->create(sprintf('loyalty:%d:%d', $siteId, $userId))->consume(1)->isAccepted();
	}

	private function requireUserId(): ?int
	{
		$user = $this->getUser();
		if (!$user instanceof User || null === $user->getId()) {
			return null;
		}

		return (int) $user->getId();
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
	 * @param array<string, mixed> $payload
	 */
	private function noStoreJson(array $payload, int $status = 200): JsonResponse
	{
		$response = $this->json($payload, $status);
		$response->headers->set('Cache-Control', 'private, no-store');

		return $response;
	}
}
