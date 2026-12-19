<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceSubscriptions\Service;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\Extension\EcommerceSubscriptions\Entity\Subscription;
use iikiti\Extension\EcommerceSubscriptions\Entity\SubscriptionCardUpdateToken;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Mints, hashes (HMAC-SHA256), verifies (constant-time hash_equals), binds hosted
 * gateway sessions, and revokes subscription card-update tokens.
 */
final readonly class SubscriptionCardUpdateTokenService
{
	private const int MIN_TTL_SECONDS = 3600;
	private const int MAX_TTL_SECONDS = 1209600; // 14 days

	public function __construct(
		private EntityManagerInterface $entityManager,
		#[Autowire('%kernel.secret%')]
		private string $appSecret,
	) {
	}

	/**
	 * Mints a new CSPRNG token and persists only its HMAC-SHA256 hash.
	 * Prior unexpired tokens stay valid mid-grace so earlier emailed links keep working;
	 * all tokens are revoked on recovery, card update, cancellation, or exhaustion.
	 *
	 * @return array{rawToken: string, token: SubscriptionCardUpdateToken}
	 */
	public function mint(
		Subscription $subscription,
		?\DateTimeImmutable $now = null,
	): array {
		$current = $now ?? new \DateTimeImmutable();
		$rawToken = bin2hex(random_bytes(32));
		$hash = $this->hashToken($rawToken);
		$expiresAt = $this->computeExpiry($subscription, $current);

		$token = new SubscriptionCardUpdateToken(
			siteId: $subscription->getSiteId(),
			subscriptionId: (int) $subscription->getId(),
			userId: $subscription->getUserId(),
			tokenHash: $hash,
			expiresAt: $expiresAt,
			createdAt: $current,
		);
		$this->entityManager->persist($token);
		$this->entityManager->flush();

		return ['rawToken' => $rawToken, 'token' => $token];
	}

	/**
	 * Creates a server-side session binding row when a customer initiates a hosted
	 * card update directly from the portal without an emailed token.
	 */
	public function bindHostedSessionForPortal(
		Subscription $subscription,
		string $hostedSessionId,
		?string $merchantReference = null,
		?\DateTimeImmutable $now = null,
	): SubscriptionCardUpdateToken {
		$current = $now ?? new \DateTimeImmutable();
		$dummyHash = $this->hashToken(bin2hex(random_bytes(32)));
		$token = new SubscriptionCardUpdateToken(
			siteId: $subscription->getSiteId(),
			subscriptionId: (int) $subscription->getId(),
			userId: $subscription->getUserId(),
			tokenHash: $dummyHash,
			expiresAt: $current->modify('+2 hours'),
			createdAt: $current,
		);
		$token->setHostedSessionId($hostedSessionId);
		$token->setMerchantReference($merchantReference);
		$this->entityManager->persist($token);
		$this->entityManager->flush();

		return $token;
	}

	public function verify(
		#[\SensitiveParameter]
		string $rawToken,
		int $siteId,
		int $userId,
		?int $subscriptionId = null,
		?\DateTimeImmutable $now = null,
	): ?SubscriptionCardUpdateToken {
		$clean = trim($rawToken);
		if ('' === $clean || strlen($clean) > 128 || $siteId <= 0 || $userId <= 0) {
			return null;
		}

		$expectedHash = $this->hashToken($clean);
		$token = $this->entityManager->getRepository(SubscriptionCardUpdateToken::class)->findOneBy([
			'tokenHash' => $expectedHash,
		]);
		if (!$token instanceof SubscriptionCardUpdateToken) {
			return null;
		}

		if (!hash_equals($token->getTokenHash(), $expectedHash)) {
			return null;
		}
		if ($token->getSiteId() !== $siteId || $token->getUserId() !== $userId) {
			return null;
		}
		if (null !== $subscriptionId && $token->getSubscriptionId() !== $subscriptionId) {
			return null;
		}

		$current = $now ?? new \DateTimeImmutable();

		return $token->isUsable($current) ? $token : null;
	}

	public function findUsableByHostedSession(
		int $siteId,
		int $userId,
		int $subscriptionId,
		string $hostedSessionId,
		?\DateTimeImmutable $now = null,
	): ?SubscriptionCardUpdateToken {
		$cleanSession = trim($hostedSessionId);
		if ('' === $cleanSession || $siteId <= 0 || $userId <= 0 || $subscriptionId <= 0) {
			return null;
		}

		$token = $this->entityManager->getRepository(SubscriptionCardUpdateToken::class)->findOneBy([
			'siteId' => $siteId,
			'userId' => $userId,
			'subscriptionId' => $subscriptionId,
			'hostedSessionId' => $cleanSession,
		]);
		if (!$token instanceof SubscriptionCardUpdateToken) {
			return null;
		}

		$current = $now ?? new \DateTimeImmutable();

		return $token->isUsable($current) ? $token : null;
	}

	public function findByHostedSession(
		int $siteId,
		int $userId,
		int $subscriptionId,
		string $hostedSessionId,
	): ?SubscriptionCardUpdateToken {
		$cleanSession = trim($hostedSessionId);
		if ('' === $cleanSession || $siteId <= 0 || $userId <= 0 || $subscriptionId <= 0) {
			return null;
		}

		$token = $this->entityManager->getRepository(SubscriptionCardUpdateToken::class)->findOneBy([
			'siteId' => $siteId,
			'userId' => $userId,
			'subscriptionId' => $subscriptionId,
			'hostedSessionId' => $cleanSession,
		]);

		return $token instanceof SubscriptionCardUpdateToken ? $token : null;
	}

	public function findUsableBySiteAndMerchantReference(
		int $siteId,
		string $merchantReference,
		?\DateTimeImmutable $now = null,
	): ?SubscriptionCardUpdateToken {
		$cleanRef = trim($merchantReference);
		if ('' === $cleanRef || $siteId <= 0) {
			return null;
		}

		$token = $this->entityManager->getRepository(SubscriptionCardUpdateToken::class)->findOneBy([
			'siteId' => $siteId,
			'merchantReference' => $cleanRef,
		]);
		if (!$token instanceof SubscriptionCardUpdateToken) {
			return null;
		}

		$current = $now ?? new \DateTimeImmutable();

		return $token->isUsable($current) ? $token : null;
	}

	public function findUsableBySiteAndHostedSession(
		int $siteId,
		string $hostedSessionId,
		?\DateTimeImmutable $now = null,
	): ?SubscriptionCardUpdateToken {
		$cleanSession = trim($hostedSessionId);
		if ('' === $cleanSession || $siteId <= 0) {
			return null;
		}

		$token = $this->entityManager->getRepository(SubscriptionCardUpdateToken::class)->findOneBy([
			'siteId' => $siteId,
			'hostedSessionId' => $cleanSession,
		]);
		if (!$token instanceof SubscriptionCardUpdateToken) {
			return null;
		}

		$current = $now ?? new \DateTimeImmutable();

		return $token->isUsable($current) ? $token : null;
	}

	public function consume(SubscriptionCardUpdateToken $token, ?\DateTimeImmutable $now = null): void
	{
		$current = $now ?? new \DateTimeImmutable();
		$token->markUsed($current);
		$this->entityManager->flush();
	}

	public function revokeAllForSubscription(int $siteId, int $subscriptionId, ?\DateTimeImmutable $now = null): int
	{
		$current = $now ?? new \DateTimeImmutable();

		/** @var list<SubscriptionCardUpdateToken> $activeTokens */
		$activeTokens = $this->entityManager->getRepository(SubscriptionCardUpdateToken::class)->findBy([
			'siteId' => $siteId,
			'subscriptionId' => $subscriptionId,
			'revokedAt' => null,
			'usedAt' => null,
		]);
		if ([] === $activeTokens) {
			return 0;
		}

		foreach ($activeTokens as $token) {
			$token->revoke($current);
		}
		$this->entityManager->flush();

		return \count($activeTokens);
	}

	public function hashToken(#[\SensitiveParameter] string $rawToken): string
	{
		return hash_hmac('sha256', $rawToken, 'iikiti_sub_card_update:'.$this->appSecret);
	}

	private function computeExpiry(Subscription $subscription, \DateTimeImmutable $now): \DateTimeImmutable
	{
		$graceEnd = $subscription->getGracePeriodEndsAt();
		$minExpiry = $now->modify(sprintf('+%d seconds', self::MIN_TTL_SECONDS));
		$maxExpiry = $now->modify(sprintf('+%d seconds', self::MAX_TTL_SECONDS));

		if (null === $graceEnd || $graceEnd <= $minExpiry) {
			return $minExpiry;
		}

		return $graceEnd > $maxExpiry ? $maxExpiry : $graceEnd;
	}
}
