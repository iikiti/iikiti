<?php

declare(strict_types=1);

namespace iikiti\Extension\Communications\Campaign;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Mail\DeliveryMode;
use iikiti\CMS\Mail\EmailSenderInterface;
use iikiti\CMS\Mail\OutboundEmail;
use iikiti\Extension\Communications\Entity\EmailCampaign;
use iikiti\Extension\Communications\Entity\EmailTemplate;
use iikiti\Extension\Communications\Mail\CommunicationsEmailSenderProvider;
use iikiti\Extension\Communications\Render\EmailRenderer;
use iikiti\Extension\Communications\Repository\EmailTemplateRepository;
use iikiti\Extension\Communications\Service\CommunicationsSettings;
use iikiti\Extension\Communications\Service\TokenSigner;
use Symfony\Component\Mime\Address;

final readonly class NewsletterSendDispatcher
{
	private const int BATCH_SIZE = 500;
	private const int UNSUB_TTL_SECONDS = 31_536_000;

	public function __construct(
		private Connection $connection,
		private EntityManagerInterface $entityManager,
		private DatabaseTableNameResolver $tableNames,
		private EmailTemplateRepository $templateRepository,
		private EmailRenderer $emailRenderer,
		private CommunicationsSettings $settings,
		private TokenSigner $tokenSigner,
		private EmailSenderInterface $emailSender,
	) {
	}

	public function dispatch(EmailCampaign $campaign, string $baseUrl = ''): int
	{
		$siteId = (int) $campaign->getSiteId();
		$postalAddress = $this->settings->getPostalAddress($siteId);
		if ('' === $postalAddress) {
			throw new \LogicException('Cannot send marketing campaign: site postalAddress setting is required.');
		}

		$listId = $campaign->getListId();
		$templateId = $campaign->getTemplateId();
		if (null === $listId || null === $templateId) {
			throw new \InvalidArgumentException('Campaign must have both a listId and a templateId.');
		}

		$template = $this->templateRepository->find($templateId, null, null, ['filterBySite' => false, 'filterByPublished' => false]);
		if (!$template instanceof EmailTemplate || ((int) $template->getSiteId() !== $siteId && 0 !== (int) $template->getSiteId())) {
			throw new \RuntimeException(sprintf('EmailTemplate #%d not found for site #%d.', $templateId, $siteId));
		}

		$listSlug = '';
		$list = $this->entityManager->find(\iikiti\Extension\Communications\Entity\SubscriberList::class, $listId);
		if (!$list instanceof \iikiti\Extension\Communications\Entity\SubscriberList || (int) $list->getSiteId() !== $siteId) {
			throw new \RuntimeException(sprintf('SubscriberList #%d not found for site #%d.', $listId, $siteId));
		}
		$listSlug = $list->getSlug();

		$campaign->setStatus(EmailCampaign::STATUS_SENDING);
		$this->entityManager->flush();

		$campaignId = (int) $campaign->getId();
		$campaignName = (string) ($campaign->getProperties()->get('name')?->getValue() ?? 'Newsletter #'.$campaignId);
		$subTable = $this->tableNames->resolve('comm_subscribers');
		$memTable = $this->tableNames->resolve('comm_list_memberships');
		$supTable = $this->tableNames->resolve('comm_suppressions');

		$lastId = 0;
		$dispatched = 0;

		while (true) {
			$this->entityManager->refresh($campaign);
			if (EmailCampaign::STATUS_CANCELLED === $campaign->getStatus()) {
				return $dispatched;
			}

			$rows = $this->connection->fetchAllAssociative(
				sprintf(
					'SELECT s.id, s.email, s.email_hash, m.tracking_consented
					 FROM %s s
					 INNER JOIN %s m ON m.subscriber_id = s.id AND m.list_id = :listId AND m.status = \'confirmed\'
					 LEFT JOIN %s sup ON sup.site_id = :siteId AND sup.email_hash = s.email_hash AND (sup.expires_at IS NULL OR sup.expires_at > NOW())
					 WHERE s.site_id = :siteId AND s.status = \'active\' AND sup.id IS NULL AND s.id > :lastId
					 ORDER BY s.id ASC
					 LIMIT %d',
					$subTable,
					$memTable,
					$supTable,
					self::BATCH_SIZE,
				),
				['siteId' => $siteId, 'listId' => $listId, 'lastId' => $lastId],
			);

			if ([] === $rows) {
				break;
			}

			foreach ($rows as $row) {
				$subId = (int) $row['id'];
				$lastId = $subId;
				$email = (string) $row['email'];

				$unsubToken = $this->tokenSigner->sign('unsubscribe', [
					'siteId' => $siteId,
					'listId' => $listId,
					'listSlug' => $listSlug,
					'subId' => $subId,
				], self::UNSUB_TTL_SECONDS);
				$unsubUrl = rtrim($baseUrl, '/').'/communications/unsubscribe/'.rawurlencode($unsubToken);

				$rendered = $this->emailRenderer->render($template, [
					'campaignName' => $campaignName,
					'unsubscribeUrl' => $unsubUrl,
					'postalAddress' => $postalAddress,
				]);

				$this->emailSender->send(new OutboundEmail(
					senderKey: CommunicationsEmailSenderProvider::NEWSLETTER,
					siteId: $siteId,
					recipients: [new Address($email)],
					context: [
						'campaignName' => $campaignName,
						'bodyText' => $rendered->text,
						'unsubscribeUrl' => $unsubUrl,
						'postalAddress' => $postalAddress,
					],
					idempotencyKey: sprintf('campaign:%d:sub:%d', $campaignId, $subId),
					deliveryMode: DeliveryMode::Async,
					subjectOverride: $rendered->subject,
					htmlOverride: $rendered->html,
					textOverride: $rendered->text,
					headers: [
						'List-Unsubscribe' => '<'.$unsubUrl.'>',
						'List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click',
					],
					links: $rendered->links,
					trackingConsented: (bool) $row['tracking_consented'],
					trackingBaseUrl: $baseUrl,
				));
				++$dispatched;
			}
		}

		$campaign->setStatus(EmailCampaign::STATUS_SENT);
		$this->entityManager->flush();

		return $dispatched;
	}
}
