<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceAbandonedCart\Service;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Consent\ConsentCategory;
use iikiti\CMS\Consent\ConsentGateInterface;
use iikiti\CMS\Consent\MarketingConsentRecorderInterface;
use iikiti\CMS\Entity\Object\Site;
use iikiti\Extension\EcommerceAbandonedCart\Entity\AbandonedCartRecovery;
use iikiti\Extension\EcommerceAbandonedCart\Entity\AbandonedCartSequence;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;

final class AbandonedCartService
{
	public const MARKETING_LIST_SLUG = 'ecommerce_abandoned_cart';

	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly ConsentGateInterface $consentGate,
		private readonly MarketingConsentRecorderInterface $marketingConsentRecorder,
		private readonly AuditRecorder $auditRecorder,
		#[Autowire('%kernel.secret%')]
		private readonly string $appSecret,
	) {
	}

	/**
	 * Captures shopper email + explicit marketing consent for abandoned-cart reminders.
	 * Fails closed if ConsentGate blocks marketing (including GPC).
	 *
	 * @return array{recoveryId: int, recoveryToken: string, unsubscribeToken: string}
	 */
	public function captureConsent(
		Request $request,
		Site $site,
		int $cartId,
		string $email,
		?int $userId = null,
		string $consentVersion = '1.0',
	): array {
		$siteId = (int) ($site->getId() ?? 0);
		if ($siteId <= 0) {
			throw new \InvalidArgumentException('Valid site context is required.');
		}
		if (!$this->consentGate->isCategoryAllowed($request, $site, ConsentCategory::MARKETING)) {
			throw new \DomainException('Marketing consent is required for abandoned cart reminders.');
		}

		$normalizedEmail = strtolower(trim($email));
		if ('' === $normalizedEmail || false === filter_var($normalizedEmail, FILTER_VALIDATE_EMAIL)) {
			throw new \InvalidArgumentException('A valid email address is required.');
		}

		$emailHash = $this->hashValue(sprintf('email:%d:%s', $siteId, $normalizedEmail));
		$rawRecoveryToken = bin2hex(random_bytes(24));
		$rawUnsubToken = bin2hex(random_bytes(24));

		/** @var AbandonedCartRecovery|null $existing */
		$existing = $this->entityManager->getRepository(AbandonedCartRecovery::class)->findOneBy([
			'siteId' => $siteId,
			'cartId' => $cartId,
		]);

		/** @var AbandonedCartSequence|null $firstStep */
		$firstStep = $this->entityManager->getRepository(AbandonedCartSequence::class)->findOneBy(
			['siteId' => $siteId, 'enabled' => true],
			['stepNumber' => 'ASC'],
		);
		$delayMinutes = null !== $firstStep ? $firstStep->getDelayMinutes() : 60;
		$nextSendAt = new \DateTimeImmutable()->modify(sprintf('+%d minutes', $delayMinutes));

		if (null === $existing) {
			$recovery = new AbandonedCartRecovery(
				siteId: $siteId,
				cartId: $cartId,
				customerEmail: $normalizedEmail,
				emailHash: $emailHash,
				recoveryTokenHash: $this->hashValue('rec:'.$rawRecoveryToken),
				unsubscribeTokenHash: $this->hashValue('unsub:'.$rawUnsubToken),
				userId: $userId,
			);
			$recovery->grantConsent()->setNextSendAt($nextSendAt);
			$this->entityManager->persist($recovery);
		} else {
			$recovery = $existing;
			if (AbandonedCartRecovery::STATUS_UNSUBSCRIBED === $recovery->getStatus()) {
				return [
					'recoveryId' => (int) $recovery->getId(),
					'recoveryToken' => '',
					'unsubscribeToken' => '',
				];
			}
			$recovery->rotateTokenHashes(
				$this->hashValue('rec:'.$rawRecoveryToken),
				$this->hashValue('unsub:'.$rawUnsubToken),
			);
			$recovery->grantConsent()->setNextSendAt($nextSendAt)->setStatus(AbandonedCartRecovery::STATUS_PENDING);
		}

		$this->entityManager->flush();

		$this->marketingConsentRecorder->recordSubscription(
			siteId: $siteId,
			emailHash: $emailHash,
			listSlug: self::MARKETING_LIST_SLUG,
			consentVersion: $consentVersion,
			consentTextHash: hash('sha256', 'abandoned_cart_recovery_opt_in:'.$consentVersion),
		);

		return [
			'recoveryId' => (int) $recovery->getId(),
			'recoveryToken' => $rawRecoveryToken,
			'unsubscribeToken' => $rawUnsubToken,
		];
	}

	public function findByRecoveryToken(string $rawToken, ?int $siteId = null): ?AbandonedCartRecovery
	{
		if ('' === trim($rawToken)) {
			return null;
		}

		$criteria = ['recoveryTokenHash' => $this->hashValue('rec:'.$rawToken)];
		if (null !== $siteId) {
			$criteria['siteId'] = $siteId;
		}

		/** @var AbandonedCartRecovery|null $recovery */
		$recovery = $this->entityManager->getRepository(AbandonedCartRecovery::class)->findOneBy($criteria);

		return $recovery;
	}

	public function unsubscribeByToken(string $rawToken, ?int $siteId = null): bool
	{
		if ('' === trim($rawToken)) {
			return false;
		}

		$criteria = ['unsubscribeTokenHash' => $this->hashValue('unsub:'.$rawToken)];
		if (null !== $siteId) {
			$criteria['siteId'] = $siteId;
		}

		/** @var AbandonedCartRecovery|null $recovery */
		$recovery = $this->entityManager->getRepository(AbandonedCartRecovery::class)->findOneBy($criteria);
		if (null === $recovery) {
			return false;
		}

		$recovery->setStatus(AbandonedCartRecovery::STATUS_UNSUBSCRIBED)->setNextSendAt(null);
		$this->entityManager->flush();

		$this->marketingConsentRecorder->recordUnsubscription(
			siteId: $recovery->getSiteId(),
			emailHash: $recovery->getEmailHash(),
			listSlug: self::MARKETING_LIST_SLUG,
		);

		$this->auditRecorder->record(
			summary: sprintf('Unsubscribed abandoned cart recovery #%d', (int) $recovery->getId()),
			action: 'ecom_ac_unsubscribed',
			objectType: 'ecommerce_abandoned_cart_recoveries',
			objectId: $recovery->getId(),
			siteId: $recovery->getSiteId(),
			actorType: 'user',
		);

		return true;
	}

	public function hashValue(string $value): string
	{
		return hash_hmac('sha256', $value, $this->appSecret);
	}
}
