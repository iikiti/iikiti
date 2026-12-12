<?php

declare(strict_types=1);

namespace iikiti\Extension\Forms\MessageHandler;

use Doctrine\DBAL\Connection;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Forms\Event\FormSubmissionEvent;
use iikiti\CMS\Mail\DeliveryMode;
use iikiti\CMS\Mail\EmailSenderInterface;
use iikiti\CMS\Mail\OutboundEmail;
use iikiti\Extension\Forms\Mail\FormsEmailSenderProvider;
use iikiti\Extension\Forms\Message\SendFormNotification;
use iikiti\Extension\Forms\Service\DeliveryCooldownPolicy;
use iikiti\Extension\Forms\Service\DeliveryFailureAlertDispatcher;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Mime\Address;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

#[AsMessageHandler]
final readonly class SendFormNotificationHandler
{
	public function __construct(
		private EmailSenderInterface $emailSender,
		private Connection $connection,
		private DatabaseTableNameResolver $tableNames,
		private EventDispatcherInterface $eventDispatcher,
		private DeliveryCooldownPolicy $cooldownPolicy,
		private DeliveryFailureAlertDispatcher $failureAlerts,
		private MessageBusInterface $messageBus,
	) {
	}

	public function __invoke(SendFormNotification $message): void
	{
		$table = $this->tableNames->resolve('form_notification_deliveries');

		// Strictly sanitize header values to prevent CRLF header injection.
		$cleanSubject = preg_replace('/[\r\n]+/', ' ', trim($message->subject)) ?? 'Form Submission';
		$replyTo = null;
		if (null !== $message->replyTo && '' !== trim($message->replyTo) && false !== filter_var($message->replyTo, FILTER_VALIDATE_EMAIL)) {
			$replyTo = new Address(trim($message->replyTo));
		}

		$htmlBody = in_array($message->format, ['both', 'html'], true) ? $message->htmlBody : null;
		$textBody = in_array($message->format, ['both', 'text'], true) ? $message->textBody : null;
		if (null === $textBody && null === $htmlBody) {
			$textBody = 'New form submission received.';
		}

		try {
			$this->emailSender->send(new OutboundEmail(
				senderKey: FormsEmailSenderProvider::NOTIFICATION,
				siteId: $message->siteId,
				recipients: [new Address($message->recipientEmail)],
				context: [
					'formSlug' => $message->formSlug,
					'submissionId' => $message->submissionId,
					'bodyText' => $textBody ?? 'New form submission received.',
				],
				replyTo: $replyTo,
				deliveryMode: DeliveryMode::Sync,
				subjectOverride: $cleanSubject,
				htmlOverride: $htmlBody,
				textOverride: $textBody,
			));
			if ($message->deliveryId > 0) {
				$this->connection->executeStatement(
					sprintf('UPDATE %s SET status = :status, attempts = attempts + 1, sent_at = NOW(), last_error = NULL, cooldown_until = NULL WHERE id = :id', $table),
					['status' => 'sent', 'id' => $message->deliveryId],
				);
			}
			$this->eventDispatcher->dispatch(
				new FormSubmissionEvent($message->siteId, $message->formId, $message->formSlug, $message->payload, ['deliveryId' => $message->deliveryId, 'recipient' => $message->recipientEmail], $message->submissionId),
				FormSubmissionEvent::NOTIFICATION_AFTER,
			);
		} catch (\Throwable $exception) {
			$errMsg = mb_substr($exception->getMessage(), 0, 500);
			if ($message->deliveryId <= 0) {
				throw $exception;
			}

			$rawAttempts = $this->connection->fetchOne(
				sprintf('SELECT attempts FROM %s WHERE id = :id', $table),
				['id' => $message->deliveryId],
			);
			$currentAttempts = is_numeric($rawAttempts) ? (int) $rawAttempts : 0;
			$nextAttempt = $currentAttempts + 1;
			$delaySeconds = $this->cooldownPolicy->nextDelaySeconds($nextAttempt);

			if (null !== $delaySeconds) {
				$cooldownUntil = new \DateTimeImmutable('now', new \DateTimeZone('UTC'))->modify(sprintf('+%d seconds', $delaySeconds));
				$this->connection->executeStatement(
					sprintf('UPDATE %s SET status = :status, attempts = :attempts, last_error = :err, cooldown_until = :cd WHERE id = :id', $table),
					[
						'status' => 'retrying',
						'attempts' => $nextAttempt,
						'err' => $errMsg,
						'cd' => $cooldownUntil->format('Y-m-d H:i:sP'),
						'id' => $message->deliveryId,
					],
				);
				$this->messageBus->dispatch($message, [new DelayStamp($delaySeconds * 1000)]);

				return;
			}

			$this->connection->executeStatement(
				sprintf('UPDATE %s SET status = :status, attempts = :attempts, last_error = :err, cooldown_until = NULL, permanently_failed_at = NOW() WHERE id = :id', $table),
				[
					'status' => 'permanently_failed',
					'attempts' => $nextAttempt,
					'err' => $errMsg,
					'id' => $message->deliveryId,
				],
			);
			$this->failureAlerts->notifyPermanentFailure(
				siteId: $message->siteId,
				channelType: 'email_notification',
				deliveryId: $message->deliveryId,
				submissionId: $message->submissionId,
				error: $errMsg,
				details: ['recipient' => $message->recipientEmail, 'formSlug' => $message->formSlug],
			);
		}
	}
}
