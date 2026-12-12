<?php

declare(strict_types=1);

namespace iikiti\Extension\Forms\Service;

use Doctrine\DBAL\Connection;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Mail\DeliveryMode;
use iikiti\CMS\Mail\EmailSenderInterface;
use iikiti\CMS\Mail\OutboundEmail;
use iikiti\CMS\Webhook\OutboundWebhookEvent;
use iikiti\Extension\Forms\Mail\FormsEmailSenderProvider;
use Psr\Log\LoggerInterface;
use Symfony\Component\Mime\Address;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * Dispatches configurable Email, Webhook (`delivery.permanently_failed`), and
 * Integration alerts when a delivery exhausts the 1m->5m->10m->1h->1d cooldown
 * schedule and becomes permanently failed. Strictly loop-guarded.
 */
final readonly class DeliveryFailureAlertDispatcher
{
	public const WEBHOOK_EVENT = 'delivery.permanently_failed';

	public function __construct(
		private Connection $connection,
		private DatabaseTableNameResolver $tableNames,
		private EmailSenderInterface $emailSender,
		private EventDispatcherInterface $eventDispatcher,
		private ?LoggerInterface $logger = null,
	) {
	}

	/**
	 * @param array<string,mixed> $details
	 */
	public function notifyPermanentFailure(
		int $siteId,
		string $channelType,
		int $deliveryId,
		?int $submissionId,
		string $error,
		array $details = [],
		bool $isFailureAlert = false,
	): void {
		// Strict loop guard: a failure while delivering a failure alert never recurses.
		if ($isFailureAlert) {
			$this->logger?->error('Permanent failure alert delivery itself failed; suppressing recursion.', [
				'siteId' => $siteId,
				'channelType' => $channelType,
				'deliveryId' => $deliveryId,
				'error' => $error,
			]);

			return;
		}

		$settingsTable = $this->tableNames->resolve('form_site_settings');
		$rawCfg = $this->connection->fetchOne(
			sprintf('SELECT failure_alert_config FROM %s WHERE site_id = :siteId LIMIT 1', $settingsTable),
			['siteId' => $siteId],
		);
		$cfg = is_string($rawCfg) ? json_decode($rawCfg, true) : (is_array($rawCfg) ? $rawCfg : []);
		if (!is_array($cfg) || [] === $cfg) {
			return;
		}

		if (true === ($cfg['emailEnabled'] ?? false) && is_array($cfg['emailRecipients'] ?? null)) {
			foreach (array_slice($cfg['emailRecipients'], 0, 5) as $recipient) {
				if (!is_string($recipient) || false === filter_var(trim($recipient), FILTER_VALIDATE_EMAIL)) {
					continue;
				}
				try {
					$this->emailSender->send(new OutboundEmail(
						senderKey: FormsEmailSenderProvider::DELIVERY_FAILURE_ALERT,
						siteId: $siteId,
						recipients: [new Address(trim($recipient))],
						context: [
							'channelType' => $channelType,
							'deliveryId' => $deliveryId,
							'submissionId' => null !== $submissionId ? (string) $submissionId : 'n/a',
							'error' => mb_substr($error, 0, 500),
						],
						deliveryMode: DeliveryMode::Sync,
					));
				} catch (\Throwable $e) {
					$this->logger?->error('Failed to send permanent failure alert email.', ['error' => $e->getMessage()]);
				}
			}
		}

		if (true === ($cfg['webhookEnabled'] ?? false)) {
			$this->eventDispatcher->dispatch(new OutboundWebhookEvent(
				siteId: $siteId,
				eventType: self::WEBHOOK_EVENT,
				data: [
					'channel_type' => $channelType,
					'delivery_id' => $deliveryId,
					'submission_id' => $submissionId,
					'last_error' => mb_substr($error, 0, 500),
					'details' => $details,
					'is_failure_alert' => true,
				],
			));
		}
	}
}
