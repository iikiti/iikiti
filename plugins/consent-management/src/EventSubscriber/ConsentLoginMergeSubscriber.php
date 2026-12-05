<?php

declare(strict_types=1);

namespace iikiti\Extension\ConsentManagement\EventSubscriber;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\Extension\ConsentManagement\Entity\ConsentReceipt;
use iikiti\Extension\ConsentManagement\Repository\ConsentRecordRepository;
use iikiti\Extension\ConsentManagement\Service\ConsentService;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;

/**
 * Merges anonymous session consent into the authenticated user's consent record
 * on interactive `main` firewall login.
 */
final readonly class ConsentLoginMergeSubscriber implements EventSubscriberInterface
{
	public function __construct(
		private EntityManagerInterface $entityManager,
		private ConsentService $consentService,
		private ConsentRecordRepository $recordRepository,
		private PluginActivationChecker $activationChecker,
		private AuditRecorder $auditRecorder,
	) {
	}

	public static function getSubscribedEvents(): array
	{
		return [
			LoginSuccessEvent::class => 'onLoginSuccess',
		];
	}

	public function onLoginSuccess(LoginSuccessEvent $event): void
	{
		// Strictly guard against stateless API requests (GuestApiUser / DeliveryApiUser).
		if ('main' !== $event->getFirewallName()) {
			return;
		}
		$user = $event->getUser();
		if (!$user instanceof User || null === $user->getId() || !SiteRegistry::hasCurrent()) {
			return;
		}

		$site = SiteRegistry::getCurrent();
		if (!$this->activationChecker->isActiveForSite('consent-management', $site)) {
			return;
		}

		$siteId = (int) ($site->getId() ?? 0);
		$ctx = $this->consentService->resolveGroupContext($site);
		$subjectId = $this->consentService->resolveSignedSubjectId($event->getRequest(), $ctx['groupId'], $siteId);
		if (null === $subjectId) {
			return;
		}

		$anonRecord = $this->recordRepository->findForSubject($ctx['groupId'], $subjectId, $siteId);
		if (null === $anonRecord) {
			return;
		}

		$signals = $this->consentService->detectSignals($event->getRequest());
		if (true === ($signals['gpc'] ?? false)) {
			$cats = $anonRecord->getCategories();
			$cats['marketing'] = false;
			$anonRecord->setCategories($cats);
		}

		$userId = (int) $user->getId();
		$userRecord = $this->recordRepository->findForUser($ctx['groupId'], $userId, $siteId);

		if (null === $userRecord) {
			$anonRecord->setUserId($userId);
			$anonRecord->touch();
			$targetRecord = $anonRecord;
		} elseif ($anonRecord->getUpdatedAt() > $userRecord->getUpdatedAt() && !$anonRecord->isExpired()) {
			$userRecord->setCategories($anonRecord->getCategories());
			$userRecord->setServices($anonRecord->getServices());
			$userRecord->setVendors($anonRecord->getVendors());
			$userRecord->setPolicyVersion($anonRecord->getPolicyVersion());
			$userRecord->setGppString($anonRecord->getGppString());
			$userRecord->setTcString($anonRecord->getTcString());
			$userRecord->setUspString($anonRecord->getUspString());
			$userRecord->touch();
			$this->entityManager->remove($anonRecord);
			$targetRecord = $userRecord;
		} else {
			return;
		}

		$proofToken = bin2hex(random_bytes(16));
		$targetRecord->setLatestProofToken($proofToken);
		$siteId = (int) ($site->getId() ?? 0);

		$receipt = new ConsentReceipt(
			consentRecordId: $targetRecord->getId(),
			consentGroupId: $ctx['groupId'],
			siteId: $siteId,
			userId: $userId,
			subjectId: null,
			eventType: 'merged',
			proofToken: $proofToken,
			policyVersion: $targetRecord->getPolicyVersion(),
			categories: $targetRecord->getCategories(),
			services: $targetRecord->getServices(),
			vendors: $targetRecord->getVendors(),
			legalFramework: $targetRecord->getLegalFramework(),
			geoCountry: $targetRecord->getGeoCountry(),
			geoRegion: $targetRecord->getGeoRegion(),
			signals: $targetRecord->getSignals(),
			gppString: $targetRecord->getGppString(),
			tcString: $targetRecord->getTcString(),
			uspString: $targetRecord->getUspString(),
			bannerCopyHash: null,
			ipAddress: null,
			userAgent: $event->getRequest()->headers->get('User-Agent'),
		);
		$this->entityManager->persist($receipt);
		$this->entityManager->flush();

		$this->auditRecorder->record(
			summary: sprintf('Merged anonymous consent into user %d (proof %s)', $userId, $proofToken),
			action: 'consent_merged',
			objectType: 'ConsentRecord',
			objectId: $targetRecord->getId(),
			beforeState: null,
			afterState: $targetRecord->getCategories(),
			details: ['proof_token' => $proofToken, 'consent_group_id' => $ctx['groupId']],
			siteId: $siteId,
		);
	}
}
