<?php

declare(strict_types=1);

namespace iikiti\Extension\Forms\Service;

use Doctrine\DBAL\Connection;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Webhook\OutboundWebhookEvent;
use Psr\Log\LoggerInterface;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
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
		private MailerInterface $mailer,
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
					$mail = (new Email())->
						to(new Address(trim($recipient)))->
						subject(sprintf('[iikiti] Permanent %s delivery failure (#%d)', $channelType, $deliveryId))->
						text(sprintf(
							"A %s delivery permanently failed after exhausting all cooldown retries (1m, 5m, 10m, 1h, 1d).\nDelivery ID: %d\nSubmission ID: %s\nLast error: %s",
							$channelType,
							$deliveryId,
							null !== $submissionId ? (string) $submissionId : 'n/a',
							mb_substr($error, 0, 500),
						));
					$this->mailer->send($mail);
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
