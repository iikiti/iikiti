<?php

declare(strict_types=1);

namespace iikiti\Extension\Communications\Service;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Consent\MarketingConsentRecorderInterface;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Mail\DeliveryMode;
use iikiti\CMS\Mail\EmailSenderInterface;
use iikiti\CMS\Mail\OutboundEmail;
use iikiti\Extension\Communications\Entity\CommDripEnrollment;
use iikiti\Extension\Communications\Entity\CommListMembership;
use iikiti\Extension\Communications\Entity\CommSubscriber;
use iikiti\Extension\Communications\Entity\EmailCampaign;
use iikiti\Extension\Communications\Entity\SubscriberList;
use iikiti\Extension\Communications\Mail\CommunicationsEmailSenderProvider;
use iikiti\Extension\Communications\Repository\EmailCampaignRepository;
use Symfony\Component\Mime\Address;

final readonly class SubscriberManager
{
	private const int CONFIRM_TTL_SECONDS = 172_800; // 48 hours

	public function __construct(
		private EntityManagerInterface $entityManager,
		private EmailHasher $emailHasher,
		private TokenSigner $tokenSigner,
		private EmailSenderInterface $emailSender,
		private MarketingConsentRecorderInterface $consentRecorder,
		private EmailCampaignRepository $campaignRepository,
	) {
	}

	/**
	 * @return array{status: string, confirmToken: ?string}
	 */
	public function subscribe(
		Site $site,
		SubscriberList $list,
		string $email,
		?string $ip = null,
		?string $ua = null,
		string $source = 'api',
		bool $skipDoubleOptIn = false,
		string $baseUrl = '',
	): array {
		$siteId = (int) $site->getId();
		$listId = (int) $list->getId();
		$normalizedEmail = mb_strtolower(trim($email));
		$emailHash = $this->emailHasher->hash($normalizedEmail);

		$subscriber = $this->entityManager->getRepository(CommSubscriber::class)->findOneBy([
			'siteId' => $siteId,
			'emailHash' => $emailHash,
		]);
		if (!$subscriber instanceof CommSubscriber) {
			$subscriber = new CommSubscriber($siteId, $normalizedEmail, $emailHash);
			$this->entityManager->persist($subscriber);
			$this->entityManager->flush();
		}

		$subscriberId = (int) $subscriber->getId();
		$consentTextHash = hash('sha256', $list->getConsentText());
		$membership = $this->entityManager->getRepository(CommListMembership::class)->findOneBy([
			'listId' => $listId,
			'subscriberId' => $subscriberId,
		]);
		if (!$membership instanceof CommListMembership) {
			$membership = new CommListMembership(
				listId: $listId,
				subscriberId: $subscriberId,
				consentTextHash: $consentTextHash,
				consentVersion: $list->getConsentVersion(),
				source: $source,
				trackingConsented: $list->isTrackingDisclosed(),
			);
			$this->entityManager->persist($membership);
		}
		if (null !== $ip && '' !== $ip) {
			$membership->setIpHash($this->emailHasher->hashValue($ip, 'ip'));
		}
		if (null !== $ua && '' !== $ua) {
			$membership->setUaHash($this->emailHasher->hashValue($ua, 'ua'));
		}

		if ($list->isDoubleOptIn() && !$skipDoubleOptIn) {
			$token = $this->tokenSigner->sign('confirm', [
				'siteId' => $siteId,
				'listId' => $listId,
				'subId' => $subscriberId,
				'listSlug' => $list->getSlug(),
			], self::CONFIRM_TTL_SECONDS);
			$membership->setStatus(CommListMembership::STATUS_PENDING);
			$membership->setConfirmTokenHash($this->emailHasher->hashValue($token, 'confirm'));
			$this->entityManager->flush();

			$confirmUrl = rtrim($baseUrl, '/').'/communications/confirm/'.rawurlencode($token);
			$listName = (string) ($list->getProperties()->get('name')?->getValue() ?? $list->getSlug());
			$this->emailSender->send(new OutboundEmail(
				senderKey: CommunicationsEmailSenderProvider::DOUBLE_OPT_IN_CONFIRM,
				siteId: $siteId,
				recipients: [new Address($normalizedEmail)],
				context: [
					'listName' => $listName,
					'confirmUrl' => $confirmUrl,
				],
				deliveryMode: DeliveryMode::Auto,
			));

			return ['status' => CommListMembership::STATUS_PENDING, 'confirmToken' => $token];
		}

		$membership->markConfirmed();
		$this->entityManager->flush();
		$this->consentRecorder->recordSubscription(
			siteId: $siteId,
			emailHash: $emailHash,
			listSlug: $list->getSlug(),
			consentVersion: $list->getConsentVersion(),
			consentTextHash: $consentTextHash,
			ipHash: null !== $ip ? $this->emailHasher->hashValue($ip, 'ip') : null,
			uaHash: null !== $ua ? $this->emailHasher->hashValue($ua, 'ua') : null,
		);
		$this->enrollInActiveDrips($siteId, $listId, $subscriberId);

		return ['status' => CommListMembership::STATUS_CONFIRMED, 'confirmToken' => null];
	}

	public function confirm(string $token): bool
	{
		$claims = $this->tokenSigner->verify('confirm', $token);
		if (null === $claims || !is_int($claims['listId'] ?? null) || !is_int($claims['subId'] ?? null) || !is_int($claims['siteId'] ?? null)) {
			return false;
		}

		$membership = $this->entityManager->getRepository(CommListMembership::class)->findOneBy([
			'listId' => $claims['listId'],
			'subscriberId' => $claims['subId'],
		]);
		if (!$membership instanceof CommListMembership || CommListMembership::STATUS_PENDING !== $membership->getStatus()) {
			return false;
		}

		$expectedHash = $membership->getConfirmTokenHash();
		if (null === $expectedHash || !hash_equals($expectedHash, $this->emailHasher->hashValue($token, 'confirm'))) {
			return false;
		}

		$subscriber = $this->entityManager->find(CommSubscriber::class, $claims['subId']);
		$membership->markConfirmed();
		$this->entityManager->flush();

		if ($subscriber instanceof CommSubscriber) {
			$this->consentRecorder->recordSubscription(
				siteId: $claims['siteId'],
				emailHash: $subscriber->getEmailHash(),
				listSlug: is_string($claims['listSlug'] ?? null) ? $claims['listSlug'] : '',
				consentVersion: $membership->getConsentVersion(),
				consentTextHash: $membership->getConsentTextHash(),
			);
		}
		$this->enrollInActiveDrips($claims['siteId'], $claims['listId'], $claims['subId']);

		return true;
	}

	public function unsubscribe(string $token): bool
	{
		$claims = $this->tokenSigner->verify('unsubscribe', $token);
		if (null === $claims || !is_int($claims['listId'] ?? null) || !is_int($claims['subId'] ?? null) || !is_int($claims['siteId'] ?? null)) {
			return false;
		}

		$membership = $this->entityManager->getRepository(CommListMembership::class)->findOneBy([
			'listId' => $claims['listId'],
			'subscriberId' => $claims['subId'],
		]);
		if (!$membership instanceof CommListMembership) {
			return false;
		}

		$membership->markUnsubscribed();

		$enrollments = $this->entityManager->getRepository(CommDripEnrollment::class)->findBy([
			'subscriberId' => $claims['subId'],
			'status' => CommDripEnrollment::STATUS_ACTIVE,
		]);
		foreach ($enrollments as $enrollment) {
			$camp = $this->campaignRepository->find($enrollment->getCampaignId(), null, null, ['filterBySite' => false, 'filterByPublished' => false]);
			if ($camp instanceof EmailCampaign && $camp->getListId() === $claims['listId']) {
				$enrollment->markCancelled();
			}
		}

		$this->entityManager->flush();

		$subscriber = $this->entityManager->find(CommSubscriber::class, $claims['subId']);
		if ($subscriber instanceof CommSubscriber) {
			$this->consentRecorder->recordUnsubscription(
				siteId: $claims['siteId'],
				emailHash: $subscriber->getEmailHash(),
				listSlug: is_string($claims['listSlug'] ?? null) ? $claims['listSlug'] : '',
			);
		}

		return true;
	}

	private function enrollInActiveDrips(int $siteId, int $listId, int $subscriberId): void
	{
		$campaigns = $this->campaignRepository->findBy(
			['site' => $siteId, 'kind' => EmailCampaign::KIND_DRIP, 'status' => EmailCampaign::STATUS_SENDING, 'listId' => $listId],
			null,
			null,
			null,
			['filterBySite' => false, 'filterByPublished' => false],
		);
		$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));

		foreach ($campaigns as $campaign) {
			if ([] === $campaign->getSteps()) {
				continue;
			}
			$campaignId = (int) $campaign->getId();
			$existing = $this->entityManager->getRepository(CommDripEnrollment::class)->findOneBy([
				'campaignId' => $campaignId,
				'subscriberId' => $subscriberId,
			]);
			if (null !== $existing) {
				continue;
			}
			$firstDelay = max(0, $campaign->getSteps()[0]['delayMinutes']);
			$enrollment = new CommDripEnrollment($campaignId, $subscriberId, $now->modify(sprintf('+%d minutes', $firstDelay)));
			$this->entityManager->persist($enrollment);
		}
		$this->entityManager->flush();
	}
}
