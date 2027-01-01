<?php

declare(strict_types=1);

namespace iikiti\Extension\Communications\MessageHandler;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Connectors\ConnectorErrorSanitizer;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Mail\EmailCategory;
use iikiti\CMS\Pipeline\Runtime\AsyncPipelineDispatcher;
use iikiti\Extension\Communications\Entity\CommMessage;
use iikiti\Extension\Communications\Entity\EmailTransport;
use iikiti\Extension\Communications\Message\SendQueuedEmailMessage;
use iikiti\Extension\Communications\Service\CommunicationsSettings;
use iikiti\Extension\Communications\Service\EmailResendService;
use iikiti\Extension\Communications\Service\TransportRouter;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

#[AsMessageHandler]
final readonly class SendQueuedEmailHandler
{
	public function __construct(
		private EntityManagerInterface $entityManager,
		private Connection $connection,
		private DatabaseTableNameResolver $tableNames,
		private TransportRouter $transportRouter,
		private CommunicationsSettings $settings,
		#[Autowire('%mailer_from_email%')]
		private string $defaultFromEmail,
		private ?AsyncPipelineDispatcher $pipelineDispatcher = null,
	) {
	}

	public function __invoke(SendQueuedEmailMessage $message): void
	{
		$record = $this->entityManager->find(CommMessage::class, $message->commMessageId);
		if (!$record instanceof CommMessage) {
			return;
		}
		// Guard against duplicate deliveries on Messenger retries or after failover pipeline succeeds.
		if (in_array($record->getStatus(), [CommMessage::STATUS_SENT, CommMessage::STATUS_DELIVERED, CommMessage::STATUS_SUPPRESSED], true)) {
			return;
		}

		$category = EmailCategory::tryFrom($message->category) ?? EmailCategory::Transactional;
		$resolved = $this->transportRouter->resolve($message->siteId, $category);
		$resolved->resetDelivery();

		$fromEmail = $message->fromEmail ?? $this->defaultFromEmail;
		$from = null !== $message->fromName && '' !== $message->fromName ?
			new Address($fromEmail, $message->fromName) :
			new Address($fromEmail);

		$addresses = array_map(
			static fn (array $r): Address => '' !== $r['name'] ? new Address($r['address'], $r['name']) : new Address($r['address']),
			$message->recipients,
		);

		$email = new Email()->
			from($from)->
			to(...$addresses)->
			subject($message->subject)->
			text($message->textBody, 'utf-8');

		if (null !== $message->htmlBody && '' !== trim($message->htmlBody)) {
			$email->html($message->htmlBody, 'utf-8');
		}
		if (null !== $message->replyTo && '' !== trim($message->replyTo)) {
			$email->replyTo(new Address($message->replyTo));
		}
		foreach ($message->attachments as $attachment) {
			$decoded = base64_decode($attachment['bodyBase64'], true);
			if (false === $decoded) {
				continue;
			}
			/** @var array{filename: string, contentType: string, bodyBase64: string, disposition?: string, contentId?: ?string} $attachment */
			if ('inline' === ($attachment['disposition'] ?? 'attachment') && null !== ($attachment['contentId'] ?? null) && '' !== $attachment['contentId']) {
				$email->embed($decoded, $attachment['contentId'], $attachment['contentType']);
			} else {
				$email->attach($decoded, $attachment['filename'], $attachment['contentType']);
			}
		}
		foreach ($message->headers as $hName => $hVal) {
			$email->getHeaders()->addTextHeader($hName, $hVal);
		}

		$email->getHeaders()->addTextHeader('X-Iikiti-Message-Id', (string) $message->commMessageId);

		$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
		$attemptCount = $record->getAttemptCount() + 1;
		$record->setAttemptCount($attemptCount);
		$record->setLastAttemptAt($now);

		try {
			$sent = $resolved->transport->send($email);
			$actualEntity = $resolved->getActualEntity();
			$transportId = $actualEntity instanceof EmailTransport ? $actualEntity->getId() : null;
			$providerKey = $actualEntity instanceof EmailTransport ? $actualEntity->getProvider() : 'system';
			if (null !== $transportId) {
				$record->setTransportId((int) $transportId);
			}
			$record->setLastProviderKey($providerKey);

			$providerId = null !== $sent ? $sent->getMessageId() : null;
			$record->markSent($providerId);
			$record->setLastErrorCode(null);
			$this->entityManager->flush();

			$this->recordEvent($message->siteId, $message->commMessageId, 'attempt_sent', [
				'attempt' => $attemptCount,
				'transportId' => $transportId,
				'providerKey' => $providerKey,
				'providerMessageId' => $providerId,
			]);
			$this->dispatchPipeline($record, 'comm.email_sent', $transportId, $providerKey, null, null, $attemptCount, $message->headers);
		} catch (\Throwable $e) {
			$actualEntity = $resolved->getActualEntity();
			$transportId = $actualEntity instanceof EmailTransport ? $actualEntity->getId() : null;
			$providerKey = $actualEntity instanceof EmailTransport ? $actualEntity->getProvider() : 'system';
			if (null !== $transportId) {
				$record->setTransportId((int) $transportId);
			}
			$record->setLastProviderKey($providerKey);

			$sanitizedError = ConnectorErrorSanitizer::sanitize($e->getMessage(), 'Email delivery failed.');
			$errorCode = EmailResendService::classifyErrorCode($e);
			$record->setStatus(CommMessage::STATUS_FAILED);
			$record->setError($sanitizedError);
			$record->setLastErrorCode($errorCode);
			$this->entityManager->flush();

			$this->recordEvent($message->siteId, $message->commMessageId, 'attempt_failed', [
				'attempt' => $attemptCount,
				'transportId' => $transportId,
				'providerKey' => $providerKey,
				'error' => mb_substr($sanitizedError, 0, 300),
				'errorCode' => $errorCode,
			]);
			$this->dispatchPipeline($record, 'comm.email_failed', $transportId, $providerKey, $sanitizedError, $errorCode, $attemptCount, $message->headers);

			throw $e;
		}
	}

	/**
	 * @param array<string, mixed> $meta
	 */
	private function recordEvent(int $siteId, int $messageId, string $type, array $meta): void
	{
		try {
			$table = $this->tableNames->resolve('comm_message_events');
			$this->connection->executeStatement(
				sprintf('INSERT INTO %s (site_id, message_id, type, occurred_at, meta) VALUES (:siteId, :mid, :type, NOW(), :meta)', $table),
				['siteId' => $siteId, 'mid' => $messageId, 'type' => $type, 'meta' => json_encode($meta, JSON_THROW_ON_ERROR)],
			);
		} catch (\Throwable) {
			// Best-effort event logging.
		}
	}

	/**
	 * @param array<string, string> $headers
	 */
	private function dispatchPipeline(
		CommMessage $record,
		string $triggerKey,
		?int $transportId,
		string $providerKey,
		?string $errorReason,
		?string $errorCode,
		int $attemptCount,
		array $headers,
	): void {
		if (null === $this->pipelineDispatcher) {
			return;
		}
		if ('comm.email_failed' === $triggerKey && EmailResendService::shouldSuppressFailureTrigger($record->getSenderKey(), $headers)) {
			return;
		}

		$payload = [
			'message_id' => (int) $record->getId(),
			'site_id' => $record->getSiteId(),
			'sender_key' => $record->getSenderKey(),
			'category' => $record->getCategory(),
			'recipient' => $record->getRecipient(),
			'transport_id' => $transportId,
			'provider_key' => $providerKey,
			'attempt_count' => $attemptCount,
			'is_retry' => false,
		];
		if ('comm.email_failed' === $triggerKey) {
			$payload['error_reason'] = $errorReason ?? 'Delivery failed';
			$payload['error_code'] = $errorCode ?? 'delivery_error';
			$payload['can_resend'] = $record->hasValidCopy() && $attemptCount < $this->settings->getMaxResendAttempts($record->getSiteId());
		}

		try {
			$idempotencyKey = 'comm.email_failed' === $triggerKey ?
				sprintf('comm_failed:%d:%d', (int) $record->getId(), $attemptCount) :
				null;
			$this->pipelineDispatcher->dispatch($record->getSiteId(), $triggerKey, $payload, null, $idempotencyKey);
		} catch (\Throwable) {
			// Never mask delivery outcome.
		}
	}
}
