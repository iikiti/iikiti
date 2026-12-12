<?php

declare(strict_types=1);

namespace iikiti\Extension\Communications\Scheduler;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Mail\DeliveryMode;
use iikiti\CMS\Mail\EmailSenderInterface;
use iikiti\CMS\Mail\OutboundEmail;
use iikiti\Extension\Communications\Entity\CommDripEnrollment;
use iikiti\Extension\Communications\Entity\CommListMembership;
use iikiti\Extension\Communications\Entity\CommSubscriber;
use iikiti\Extension\Communications\Entity\EmailCampaign;
use iikiti\Extension\Communications\Entity\EmailTemplate;
use iikiti\Extension\Communications\Mail\CommunicationsEmailSenderProvider;
use iikiti\Extension\Communications\Render\EmailRenderer;
use iikiti\Extension\Communications\Repository\EmailCampaignRepository;
use iikiti\Extension\Communications\Repository\EmailTemplateRepository;
use iikiti\Extension\Communications\Service\CommunicationsSettings;
use iikiti\Extension\Communications\Service\TokenSigner;
use Symfony\Component\Mime\Address;
use Symfony\Component\Scheduler\Attribute\AsPeriodicTask;

#[AsPeriodicTask('1 minute', schedule: 'default')]
final readonly class DripRunnerTask
{
	private const int BATCH_SIZE = 50;
	private const int UNSUB_TTL_SECONDS = 31_536_000;

	public function __construct(
		private Connection $connection,
		private EntityManagerInterface $entityManager,
		private DatabaseTableNameResolver $tableNames,
		private EmailCampaignRepository $campaignRepository,
		private EmailTemplateRepository $templateRepository,
		private EmailRenderer $emailRenderer,
		private CommunicationsSettings $settings,
		private TokenSigner $tokenSigner,
		private EmailSenderInterface $emailSender,
	) {
	}

	public function __invoke(): void
	{
		$table = $this->tableNames->resolve('comm_drip_enrollments');
		$toSend = [];

		// 1. Claim due enrollments and advance/complete them inside a short lock transaction.
		$this->connection->beginTransaction();
		try {
			$rows = $this->connection->fetchAllAssociative(
				sprintf(
					"SELECT id, campaign_id, subscriber_id, step_index
					 FROM %s
					 WHERE status = 'active' AND next_run_at <= NOW()
					 ORDER BY next_run_at ASC
					 LIMIT %d
					 FOR UPDATE SKIP LOCKED",
					$table,
					self::BATCH_SIZE,
				),
			);

			$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
			foreach ($rows as $row) {
				$enrollment = $this->entityManager->find(CommDripEnrollment::class, (int) $row['id']);
				if (!$enrollment instanceof CommDripEnrollment) {
					continue;
				}
				$campaign = $this->campaignRepository->find((int) $row['campaign_id'], null, null, ['filterBySite' => false, 'filterByPublished' => false]);
				$subscriber = $this->entityManager->find(CommSubscriber::class, (int) $row['subscriber_id']);
				if (
					!$campaign instanceof EmailCampaign ||
					EmailCampaign::STATUS_SENDING !== $campaign->getStatus() ||
					!$subscriber instanceof CommSubscriber ||
					'active' !== $subscriber->getStatus()
				) {
					$enrollment->markCancelled();
					continue;
				}

				$listId = $campaign->getListId();
				if (null !== $listId) {
					$membership = $this->entityManager->getRepository(CommListMembership::class)->findOneBy([
						'listId' => $listId,
						'subscriberId' => (int) $subscriber->getId(),
					]);
					if (!$membership instanceof CommListMembership || CommListMembership::STATUS_CONFIRMED !== $membership->getStatus()) {
						$enrollment->markCancelled();
						continue;
					}
				}

				$steps = $campaign->getSteps();
				$stepIndex = (int) $row['step_index'];
				if (!isset($steps[$stepIndex])) {
					$enrollment->markCompleted();
					continue;
				}

				$toSend[] = [
					'campaign' => $campaign,
					'subscriber' => $subscriber,
					'stepIndex' => $stepIndex,
					'templateId' => $steps[$stepIndex]['templateId'],
				];

				$nextIndex = $stepIndex + 1;
				if (isset($steps[$nextIndex])) {
					$delay = max(1, $steps[$nextIndex]['delayMinutes']);
					$enrollment->advance($nextIndex, $now->modify(sprintf('+%d minutes', $delay)));
				} else {
					$enrollment->markCompleted();
				}
			}

			$this->entityManager->flush();
			$this->connection->commit();
		} catch (\Throwable $e) {
			$this->connection->rollBack();
			throw $e;
		}

		// 2. Dispatch emails outside the FOR UPDATE SKIP LOCKED transaction.
		foreach ($toSend as $item) {
			/** @var EmailCampaign $campaign */
			$campaign = $item['campaign'];
			/** @var CommSubscriber $subscriber */
			$subscriber = $item['subscriber'];
			$siteId = (int) $campaign->getSiteId();
			$postalAddress = $this->settings->getPostalAddress($siteId);
			if ('' === $postalAddress) {
				continue;
			}

			$template = $this->templateRepository->find($item['templateId'], null, null, ['filterBySite' => false, 'filterByPublished' => false]);
			if (!$template instanceof EmailTemplate || ((int) $template->getSiteId() !== $siteId && 0 !== (int) $template->getSiteId())) {
				continue;
			}

			$unsubToken = $this->tokenSigner->sign('unsubscribe', [
				'siteId' => $siteId,
				'listId' => $campaign->getListId() ?? 0,
				'subId' => (int) $subscriber->getId(),
			], self::UNSUB_TTL_SECONDS);
			$unsubUrl = '/communications/unsubscribe/'.rawurlencode($unsubToken);

			$campaignName = (string) ($campaign->getProperties()->get('name')?->getValue() ?? 'Drip');
			$rendered = $this->emailRenderer->render($template, [
				'campaignName' => $campaignName,
				'unsubscribeUrl' => $unsubUrl,
				'postalAddress' => $postalAddress,
			]);

			$this->emailSender->send(new OutboundEmail(
				senderKey: CommunicationsEmailSenderProvider::DRIP_STEP,
				siteId: $siteId,
				recipients: [new Address($subscriber->getEmail())],
				context: [
					'campaignName' => $campaignName,
					'bodyText' => $rendered->text,
					'unsubscribeUrl' => $unsubUrl,
					'postalAddress' => $postalAddress,
				],
				idempotencyKey: sprintf('drip:%d:sub:%d:step:%d', (int) $campaign->getId(), (int) $subscriber->getId(), $item['stepIndex']),
				deliveryMode: DeliveryMode::Async,
				subjectOverride: $rendered->subject,
				htmlOverride: $rendered->html,
				textOverride: $rendered->text,
				headers: [
					'List-Unsubscribe' => '<'.$unsubUrl.'>',
					'List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click',
				],
				links: $rendered->links,
			));
		}
	}
}
