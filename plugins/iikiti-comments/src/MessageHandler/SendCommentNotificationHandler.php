<?php

declare(strict_types=1);

namespace iikiti\Extension\Comments\MessageHandler;

use Doctrine\DBAL\Connection;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Mail\DeliveryMode;
use iikiti\CMS\Mail\EmailSenderInterface;
use iikiti\CMS\Mail\OutboundEmail;
use iikiti\Extension\Comments\Mail\CommentsEmailSenderProvider;
use iikiti\Extension\Comments\Message\SendCommentNotification;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Mime\Address;

#[AsMessageHandler]
final readonly class SendCommentNotificationHandler
{
	public function __construct(
		private EmailSenderInterface $emailSender,
		private Connection $connection,
		private DatabaseTableNameResolver $tableNames,
	) {
	}

	public function __invoke(SendCommentNotification $message): void
	{
		// Strictly sanitize header values to prevent CRLF header injection.
		$safeSubject = trim((string) preg_replace('/[\r\n]+/', ' ', $message->subject));
		$safeRecipient = trim((string) preg_replace('/[\r\n]+/', '', $message->recipient));

		if (!filter_var($safeRecipient, FILTER_VALIDATE_EMAIL)) {
			$this->markDelivery($message->deliveryId, 'failed', 'Invalid recipient email address.');

			return;
		}

		try {
			$this->emailSender->send(new OutboundEmail(
				senderKey: CommentsEmailSenderProvider::NOTIFICATION,
				siteId: $message->siteId,
				recipients: [new Address($safeRecipient)],
				context: [
					'subject' => '' !== $safeSubject ? $safeSubject : 'Comment Notification',
					'bodyText' => $message->bodyText,
				],
				deliveryMode: DeliveryMode::Sync,
			));
			$this->markDelivery($message->deliveryId, 'sent', null);
		} catch (\Throwable $e) {
			$this->markDelivery($message->deliveryId, 'failed', mb_substr($e->getMessage(), 0, 500));
		}
	}

	private function markDelivery(int $deliveryId, string $status, ?string $error): void
	{
		$table = $this->tableNames->resolve('comment_notification_deliveries');
		$this->connection->executeStatement(
			sprintf("UPDATE %s SET status = :status, attempts = attempts + 1, last_error = :error, sent_at = CASE WHEN :status = 'sent' THEN NOW() ELSE sent_at END WHERE id = :id", $table),
			[
				'status' => $status,
				'error' => $error,
				'id' => $deliveryId,
			],
		);
	}
}
