<?php

declare(strict_types=1);

namespace iikiti\Extension\Webhooks\Service;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Secrets\SecretsApi;
use iikiti\Extension\Webhooks\Entity\WebhookSubscription;

/**
 * Manages per-subscription signing secrets encrypted via {@see SecretsApi} on
 * the owning {@see Site} DbObject, including dual-secret rotation grace windows.
 */
final readonly class WebhookSecretStore
{
	public const SECRET_PREFIX = 'whsec_';
	public const DEFAULT_GRACE_HOURS = 24;
	public const MIN_GRACE_HOURS = 1;
	public const MAX_GRACE_HOURS = 72;

	public function __construct(
		private SecretsApi $secretsApi,
		private EntityManagerInterface $entityManager,
	) {
	}

	public static function currentKey(int $subscriptionId): string
	{
		return sprintf('webhook.sub.%d.secret', $subscriptionId);
	}

	public static function previousKey(int $subscriptionId): string
	{
		return sprintf('webhook.sub.%d.previous_secret', $subscriptionId);
	}

	public function generateSecret(): string
	{
		return self::SECRET_PREFIX.base64_encode(random_bytes(32));
	}

	public function computePrefix(#[\SensitiveParameter] string $secret): string
	{
		return substr($secret, 0, 14).'...';
	}

	/**
	 * Generates and stores the initial signing secret for a newly persisted subscription.
	 */
	public function initialize(Site $site, WebhookSubscription $subscription): string
	{
		$subscriptionId = $subscription->getId();
		if (null === $subscriptionId) {
			throw new \LogicException('WebhookSubscription must be persisted before initializing its secret.');
		}

		$secret = $this->generateSecret();
		$this->secretsApi->set($site, self::currentKey($subscriptionId), $secret);
		$subscription->setSecretPrefix($this->computePrefix($secret));
		$this->entityManager->flush();

		return $secret;
	}

	/**
	 * Rotates the signing secret, retaining the previous secret for the configured
	 * grace window so receivers can verify dual signatures during rollout.
	 *
	 * @return array{secret: string, previousSecretExpiresAt: \DateTimeImmutable}
	 */
	public function rotate(Site $site, WebhookSubscription $subscription, int $graceHours = self::DEFAULT_GRACE_HOURS): array
	{
		$subscriptionId = $subscription->getId();
		if (null === $subscriptionId) {
			throw new \LogicException('WebhookSubscription must be persisted before rotating its secret.');
		}

		$clampedHours = max(self::MIN_GRACE_HOURS, min(self::MAX_GRACE_HOURS, $graceHours));
		$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
		$expiresAt = $now->modify(sprintf('+%d hours', $clampedHours));

		$current = $this->secretsApi->get($site, self::currentKey($subscriptionId));
		if (is_string($current) && '' !== $current) {
			try {
				$this->secretsApi->set($site, self::previousKey($subscriptionId), $current);
			} finally {
				sodium_memzero($current);
			}
		}

		$newSecret = $this->generateSecret();
		$this->secretsApi->set($site, self::currentKey($subscriptionId), $newSecret);
		$subscription->setSecretPrefix($this->computePrefix($newSecret));
		$subscription->setSecretRotatedAt($now);
		$subscription->setPreviousSecretExpiresAt($expiresAt);
		$this->entityManager->flush();

		return [
			'secret' => $newSecret,
			'previousSecretExpiresAt' => $expiresAt,
		];
	}

	public function reveal(Site $site, int $subscriptionId): ?string
	{
		$value = $this->secretsApi->get($site, self::currentKey($subscriptionId));

		return is_string($value) && '' !== $value ? $value : null;
	}

	/**
	 * Returns all active signing secrets (current, plus previous if within grace window).
	 *
	 * @return list<string>
	 */
	public function getActiveSecretsForSigning(Site $site, WebhookSubscription $subscription, ?\DateTimeImmutable $now = null): array
	{
		$subscriptionId = $subscription->getId();
		if (null === $subscriptionId) {
			return [];
		}

		$secrets = [];
		$current = $this->secretsApi->get($site, self::currentKey($subscriptionId));
		if (is_string($current) && '' !== $current) {
			$secrets[] = $current;
		}

		$expiresAt = $subscription->getPreviousSecretExpiresAt();
		$clock = $now ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
		if (null !== $expiresAt && $expiresAt > $clock) {
			$previous = $this->secretsApi->get($site, self::previousKey($subscriptionId));
			if (is_string($previous) && '' !== $previous) {
				$secrets[] = $previous;
			}
		}

		return $secrets;
	}

	/**
	 * Deletes both current and previous signing secrets from the Site DbObject.
	 */
	public function purge(Site $site, int $subscriptionId): void
	{
		$this->secretsApi->delete($site, self::currentKey($subscriptionId));
		$this->secretsApi->delete($site, self::previousKey($subscriptionId));
		$this->entityManager->flush();
	}

	/**
	 * Clears an expired previous secret from the Site DbObject.
	 */
	public function clearExpiredPreviousSecret(Site $site, WebhookSubscription $subscription): bool
	{
		$subscriptionId = $subscription->getId();
		if (null === $subscriptionId) {
			return false;
		}
		if (!$this->secretsApi->has($site, self::previousKey($subscriptionId))) {
			return false;
		}
		$this->secretsApi->delete($site, self::previousKey($subscriptionId));
		$subscription->setPreviousSecretExpiresAt(null);
		$this->entityManager->flush();

		return true;
	}
}
