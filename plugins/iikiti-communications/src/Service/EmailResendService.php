<?php

declare(strict_types=1);

namespace iikiti\Extension\Communications\Service;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Connectors\ConnectorErrorSanitizer;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Mail\EmailCategory;
use iikiti\CMS\Mail\EmailSendResult;
use iikiti\CMS\Pipeline\Runtime\AsyncPipelineDispatcher;
use iikiti\Extension\Communications\Entity\CommMessage;
use iikiti\Extension\Communications\Entity\EmailTransport;
use iikiti\Extension\Communications\Repository\EmailTransportRepository;
use iikiti\Extension\Communications\Transport\EmailTransportProviderRegistry;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

/**
 * Handles manual and pipeline-driven email resends using encrypted temporary copies.
 * Enforces atomic attempt caps, suppression re-checks, transport ownership, and post-commit pipeline triggers.
 */
final readonly class EmailResendService
{
	public const string STRATEGY_DEFAULT = 'default';
	public const string STRATEGY_NEXT_PRIORITY = 'next_priority_transport';
	public const string STRATEGY_SPECIFIC = 'specific_transport';

	public function __construct(
		private Connection $connection,
		private EntityManagerInterface $entityManager,
		private DatabaseTableNameResolver $tableNames,
		private CommMessagePayloadCipher $payloadCipher,
		private CommunicationsSettings $settings,
		private TransportRouter $transportRouter,
		private EmailTransportRepository $transportRepository,
		private EmailTransportProviderRegistry $providerRegistry,
		private EmailHasher $emailHasher,
		private AuditRecorder $auditRecorder,
		private ?AsyncPipelineDispatcher $pipelineDispatcher = null,
	) {
	}

	public function resend(
		CommMessage $message,
		?int $transportIdOverride = null,
		string $strategy = self::STRATEGY_DEFAULT,
		string $triggerSource = 'manual',
		?int $maxAttemptsOverride = null,
		int $recursionDepth = 0,
	): EmailSendResult {
		$messageId = $message->getId();
		if (null === $messageId) {
			return EmailSendResult::failed('Message is not persisted.');
		}
		$siteId = $message->getSiteId();

		if (!$message->hasValidCopy()) {
			return EmailSendResult::failed('Stored email copy is unavailable or has expired.');
		}

		// Re-check hard suppressions / complaints for ALL recipients BEFORE consuming an attempt slot.
		$rawRecipients = $message->getRecipientsJson();
		$candidateRecipients = (null !== $rawRecipients && [] !== $rawRecipients) ?
			$rawRecipients :
			[['address' => $message->getRecipient(), 'name' => '']];
		$supTable = $this->tableNames->resolve('comm_suppressions');
		$allowedRecipients = [];
		$lastSuppressionReason = null;
		foreach ($candidateRecipients as $r) {
			$recipientHash = $this->emailHasher->hash($r['address']);
			$suppressed = $this->connection->fetchOne(
				sprintf('SELECT reason FROM %s WHERE site_id = :siteId AND email_hash = :hash AND (expires_at IS NULL OR expires_at > NOW()) LIMIT 1', $supTable),
				['siteId' => $siteId, 'hash' => $recipientHash],
			);
			if (is_string($suppressed) && '' !== $suppressed) {
				$lastSuppressionReason = $suppressed;
				continue;
			}
			$allowedRecipients[] = $r;
		}
		if ([] === $allowedRecipients) {
			$this->recordEvent($siteId, $messageId, 'attempt_failed', ['source' => $triggerSource, 'reason' => 'suppressed:'.($lastSuppressionReason ?? 'policy')]);

			return EmailSendResult::suppressed((string) $messageId, $lastSuppressionReason);
		}

		$settingsMax = $this->settings->getMaxResendAttempts($siteId);
		$maxAttempts = max(1, min($maxAttemptsOverride ?? $settingsMax, 10));

		// Atomic SQL guard so concurrent triggers or double-clicks cannot race past maxAttempts.
		$msgTable = $this->tableNames->resolve('comm_messages');
		$claimed = $this->connection->executeStatement(
			sprintf(
				'UPDATE %s SET attempt_count = attempt_count + 1, last_attempt_at = NOW() WHERE id = :id AND attempt_count < :max',
				$msgTable,
			),
			['id' => $messageId, 'max' => $maxAttempts],
		);
		if (0 === $claimed) {
			return EmailSendResult::failed(sprintf('Max resend attempts (%d) reached.', $maxAttempts));
		}

		$newAttemptCount = (int) $this->connection->fetchOne(
			sprintf('SELECT attempt_count FROM %s WHERE id = :id', $msgTable),
			['id' => $messageId],
		);

		try {
			$payload = $this->payloadCipher->decrypt($siteId, $messageId, (string) $message->getPayloadEncrypted());
		} catch (\Throwable $e) {
			$error = ConnectorErrorSanitizer::sanitize($e->getMessage(), 'Failed to decrypt stored email copy.');
			$this->recordFailure($msgTable, $siteId, $messageId, null, null, $error, 'decrypt_failed', $triggerSource, $newAttemptCount, $message);

			return EmailSendResult::failed($error);
		}

		$category = EmailCategory::tryFrom($message->getCategory()) ?? EmailCategory::Transactional;

		try {
			[$transportEntity, $mailerTransport] = $this->resolveResendTransport($message, $category, $transportIdOverride, $strategy);
		} catch (\Throwable $e) {
			$error = ConnectorErrorSanitizer::sanitize($e->getMessage(), 'No eligible email transport available for resend.');
			$this->recordFailure($msgTable, $siteId, $messageId, null, null, $error, 'transport_unavailable', $triggerSource, $newAttemptCount, $message);
			$this->dispatchOutcomeTrigger($message, 'comm.email_failed', null, null, $error, 'transport_unavailable', $newAttemptCount, true, $recursionDepth, $payload['headers'] ?? []);

			return EmailSendResult::failed($error);
		}

		$mime = $this->rebuildEmail($message, $payload, $allowedRecipients);
		$transportId = $transportEntity instanceof EmailTransport ? $transportEntity->getId() : null;
		$providerKey = $transportEntity instanceof EmailTransport ? $transportEntity->getProvider() : 'system';

		if ($transportEntity instanceof EmailTransport) {
			$this->providerRegistry->find($providerKey)?->prepareMessage($mime, $transportEntity);
		}

		$this->recordEvent($siteId, $messageId, 'resent', [
			'source' => $triggerSource,
			'strategy' => $strategy,
			'attempt' => $newAttemptCount,
			'transportId' => $transportId,
			'providerKey' => $providerKey,
		]);

		$this->auditRecorder->record(
			summary: sprintf('Resent email message #%d (attempt %d, %s).', $messageId, $newAttemptCount, $triggerSource),
			action: 'comm_message_resent',
			objectType: 'CommMessage',
			objectId: $messageId,
			siteId: $siteId,
			actorType: 'manual' === $triggerSource ? 'user' : 'system',
			details: ['strategy' => $strategy, 'transportId' => $transportId, 'providerKey' => $providerKey, 'attempt' => $newAttemptCount],
		);

		try {
			$sent = $mailerTransport->send($mime);
			$providerMsgId = null !== $sent ? $sent->getMessageId() : null;

			$this->connection->executeStatement(
				sprintf(
					'UPDATE %s SET status = :status, transport_id = :tid, last_provider_key = :pkey, provider_message_id = :pid, error = NULL, last_error_code = NULL, sent_at = NOW() WHERE id = :id',
					$msgTable,
				),
				[
					'status' => CommMessage::STATUS_SENT,
					'tid' => $transportId,
					'pkey' => $providerKey,
					'pid' => $providerMsgId,
					'id' => $messageId,
				],
			);
			$this->recordEvent($siteId, $messageId, 'attempt_sent', [
				'source' => $triggerSource,
				'attempt' => $newAttemptCount,
				'transportId' => $transportId,
				'providerKey' => $providerKey,
				'providerMessageId' => $providerMsgId,
			]);

			$this->dispatchOutcomeTrigger($message, 'comm.email_sent', $transportId, $providerKey, null, null, $newAttemptCount, true, $recursionDepth, $payload['headers'] ?? []);

			return EmailSendResult::sent((string) $messageId, $providerMsgId);
		} catch (\Throwable $e) {
			$error = ConnectorErrorSanitizer::sanitize($e->getMessage(), 'Email resend failed.');
			$errorCode = self::classifyErrorCode($e);
			$this->recordFailure($msgTable, $siteId, $messageId, $transportId, $providerKey, $error, $errorCode, $triggerSource, $newAttemptCount, $message);
			$this->dispatchOutcomeTrigger($message, 'comm.email_failed', $transportId, $providerKey, $error, $errorCode, $newAttemptCount, true, $recursionDepth, $payload['headers'] ?? []);

			return EmailSendResult::failed($error);
		}
	}

	/**
	 * @return array{0: ?EmailTransport, 1: \Symfony\Component\Mailer\Transport\TransportInterface}
	 */
	private function resolveResendTransport(
		CommMessage $message,
		EmailCategory $category,
		?int $transportIdOverride,
		string $strategy,
	): array {
		$siteId = $message->getSiteId();

		if (self::STRATEGY_SPECIFIC === $strategy || null !== $transportIdOverride) {
			if (null === $transportIdOverride || $transportIdOverride <= 0) {
				throw new \InvalidArgumentException('transportId is required for specific_transport strategy.');
			}
			$entity = $this->transportRepository->find($transportIdOverride, null, null, ['filterBySite' => false, 'filterByPublished' => false]);
			if (!$entity instanceof EmailTransport || !$entity->isEnabled()) {
				throw new \InvalidArgumentException(sprintf('Transport #%d not found or disabled.', $transportIdOverride));
			}
			$entitySiteId = (int) $entity->getSiteId();
			if ($entitySiteId !== $siteId && 0 !== $entitySiteId) {
				throw new \InvalidArgumentException(sprintf('Transport #%d is not authorized for site #%d.', $transportIdOverride, $siteId));
			}

			return [$entity, $this->transportRouter->buildTransport($entity)];
		}

		if (self::STRATEGY_NEXT_PRIORITY === $strategy) {
			$backup = $this->transportRouter->resolveNextCandidate($siteId, $category, $message->getTransportId());
			if (!$backup instanceof EmailTransport) {
				throw new \RuntimeException('No alternate backup email transport is available.');
			}

			return [$backup, $this->transportRouter->buildTransport($backup)];
		}

		$resolved = $this->transportRouter->resolve($siteId, $category);

		return [$resolved->entity, $resolved->transport];
	}

	/**
	 * @param array{
	 *     textBody: string,
	 *     htmlBody: ?string,
	 *     headers: array<string, string>,
	 *     attachments: list<array{filename: string, contentType: string, bodyBase64: string, disposition?: string, contentId?: ?string}>
	 * } $payload
	 * @param list<array{address: string, name: string}> $allowedRecipients
	 */
	private function rebuildEmail(CommMessage $message, array $payload, array $allowedRecipients): Email
	{
		$fromEmail = $message->getFromEmail() ?? 'noreply@localhost';
		$fromName = $message->getFromName();
		$from = null !== $fromName && '' !== $fromName ? new Address($fromEmail, $fromName) : new Address($fromEmail);

		$to = array_map(
			static fn (array $r): Address => '' !== $r['name'] ? new Address($r['address'], $r['name']) : new Address($r['address']),
			$allowedRecipients,
		);

		$email = new Email()->
			from($from)->
			to(...$to)->
			subject($message->getSubject() ?? '')->
			text($payload['textBody'], 'utf-8');

		if (null !== $payload['htmlBody'] && '' !== trim($payload['htmlBody'])) {
			$email->html($payload['htmlBody'], 'utf-8');
		}
		if (null !== $message->getReplyTo() && '' !== trim($message->getReplyTo())) {
			$email->replyTo(new Address($message->getReplyTo()));
		}
		foreach ($payload['attachments'] as $att) {
			$bytes = base64_decode($att['bodyBase64'], true);
			if (false === $bytes) {
				continue;
			}
			if ('inline' === ($att['disposition'] ?? 'attachment') && null !== ($att['contentId'] ?? null) && '' !== $att['contentId']) {
				$email->embed($bytes, $att['contentId'], $att['contentType']);
			} else {
				$email->attach($bytes, $att['filename'], $att['contentType']);
			}
		}
		foreach ($payload['headers'] as $name => $val) {
			$email->getHeaders()->addTextHeader($name, $val);
		}
		$email->getHeaders()->addTextHeader('X-Iikiti-Message-Id', (string) $message->getId());

		return $email;
	}

	private function recordFailure(
		string $msgTable,
		int $siteId,
		int $messageId,
		?int $transportId,
		?string $providerKey,
		string $error,
		string $errorCode,
		string $triggerSource,
		int $attemptCount,
		CommMessage $message,
	): void {
		$this->connection->executeStatement(
			sprintf(
				'UPDATE %s SET status = :status, transport_id = :tid, last_provider_key = :pkey, error = :err, last_error_code = :code WHERE id = :id',
				$msgTable,
			),
			[
				'status' => CommMessage::STATUS_FAILED,
				'tid' => $transportId,
				'pkey' => $providerKey,
				'err' => mb_substr($error, 0, 500),
				'code' => mb_substr($errorCode, 0, 64),
				'id' => $messageId,
			],
		);
		$this->recordEvent($siteId, $messageId, 'attempt_failed', [
			'source' => $triggerSource,
			'attempt' => $attemptCount,
			'transportId' => $transportId,
			'providerKey' => $providerKey,
			'error' => mb_substr($error, 0, 300),
			'errorCode' => $errorCode,
		]);
		$message->setStatus(CommMessage::STATUS_FAILED);
	}

	/**
	 * @param array<string, mixed> $meta
	 */
	private function recordEvent(int $siteId, int $messageId, string $type, array $meta): void
	{
		$table = $this->tableNames->resolve('comm_message_events');
		$this->connection->executeStatement(
			sprintf('INSERT INTO %s (site_id, message_id, type, occurred_at, meta) VALUES (:siteId, :mid, :type, NOW(), :meta)', $table),
			[
				'siteId' => $siteId,
				'mid' => $messageId,
				'type' => $type,
				'meta' => json_encode($meta, JSON_THROW_ON_ERROR),
			],
		);
	}

	/**
	 * @param array<string, string> $headers
	 */
	private function dispatchOutcomeTrigger(
		CommMessage $message,
		string $triggerKey,
		?int $transportId,
		?string $providerKey,
		?string $errorReason,
		?string $errorCode,
		int $attemptCount,
		bool $isRetry,
		int $recursionDepth,
		array $headers,
	): void {
		if (null === $this->pipelineDispatcher) {
			return;
		}
		if ('comm.email_failed' === $triggerKey && self::shouldSuppressFailureTrigger($message->getSenderKey(), $headers)) {
			return;
		}

		$payload = [
			'message_id' => (int) $message->getId(),
			'site_id' => $message->getSiteId(),
			'sender_key' => $message->getSenderKey(),
			'category' => $message->getCategory(),
			'recipient' => $message->getRecipient(),
			'transport_id' => $transportId,
			'provider_key' => $providerKey,
			'attempt_count' => $attemptCount,
			'is_retry' => $isRetry,
		];
		if ('comm.email_failed' === $triggerKey) {
			$payload['error_reason'] = $errorReason ?? 'Unknown error';
			$payload['error_code'] = $errorCode ?? 'delivery_error';
			$payload['can_resend'] = $message->hasValidCopy() && $attemptCount < $this->settings->getMaxResendAttempts($message->getSiteId());
		}

		try {
			$this->pipelineDispatcher->dispatch(
				siteId: $message->getSiteId(),
				triggerKey: $triggerKey,
				triggerPayload: $payload,
				recursionDepth: $recursionDepth,
			);
		} catch (\Throwable) {
			// Pipeline dispatch errors must never mask the primary delivery outcome.
		}
	}

	/**
	 * Suppresses failure triggers for explicit pipeline alert senders to prevent infinite failure->alert->failure storms.
	 *
	 * @param array<string, string> $headers
	 */
	public static function shouldSuppressFailureTrigger(string $senderKey, array $headers): bool
	{
		if (
			in_array($senderKey, ['comm.failure_alert', 'pipeline.alert', 'core.pipeline_alert'], true) ||
			str_starts_with($senderKey, 'pipeline.')
		) {
			return true;
		}
		foreach ($headers as $k => $v) {
			if ('x-iikiti-pipeline-alert' === strtolower($k) && '1' === trim($v)) {
				return true;
			}
		}

		return false;
	}

	public static function classifyErrorCode(\Throwable $e): string
	{
		$msg = strtolower($e->getMessage());
		if (str_contains($msg, 'timeout') || str_contains($msg, 'timed out')) {
			return 'timeout';
		}
		if (str_contains($msg, '429') || str_contains($msg, 'rate limit') || str_contains($msg, 'throttl')) {
			return 'rate_limited';
		}
		if (str_contains($msg, '401') || str_contains($msg, '403') || str_contains($msg, 'auth') || str_contains($msg, 'credential')) {
			return 'auth_error';
		}
		if (str_contains($msg, 'connect') || str_contains($msg, 'refused') || str_contains($msg, 'resolve')) {
			return 'connection_error';
		}

		return 'delivery_error';
	}
}
