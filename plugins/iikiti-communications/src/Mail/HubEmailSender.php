<?php

declare(strict_types=1);

namespace iikiti\Extension\Communications\Mail;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Connectors\ConnectorErrorSanitizer;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Mail\DefaultEmailSender;
use iikiti\CMS\Mail\DeliveryMode;
use iikiti\CMS\Mail\EmailAttachment;
use iikiti\CMS\Mail\EmailCategory;
use iikiti\CMS\Mail\EmailSenderDescriptor;
use iikiti\CMS\Mail\EmailSenderInterface;
use iikiti\CMS\Mail\EmailSenderRegistry;
use iikiti\CMS\Mail\EmailSendResult;
use iikiti\CMS\Mail\OutboundEmail;
use iikiti\CMS\Pipeline\Runtime\AsyncPipelineDispatcher;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\Extension\Communications\Entity\CommMessage;
use iikiti\Extension\Communications\Entity\EmailTemplate;
use iikiti\Extension\Communications\Entity\EmailTransport;
use iikiti\Extension\Communications\Message\SendQueuedEmailMessage;
use iikiti\Extension\Communications\Render\EmailRenderer;
use iikiti\Extension\Communications\Repository\EmailTemplateRepository;
use iikiti\Extension\Communications\Service\CommMessagePayloadCipher;
use iikiti\Extension\Communications\Service\CommunicationsSettings;
use iikiti\Extension\Communications\Service\EmailHasher;
use iikiti\Extension\Communications\Service\EmailResendService;
use iikiti\Extension\Communications\Service\SenderPolicyResolver;
use iikiti\Extension\Communications\Service\TransportRouter;
use iikiti\Extension\Communications\Tracking\TrackingStrategyRegistry;
use iikiti\Extension\Communications\Transport\EmailTransportProviderRegistry;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\AsDecorator;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireDecorated;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\TransportNamesStamp;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Contracts\Service\ResetInterface;
use Twig\Environment;

/**
 * Decorates core EmailSenderInterface when iikiti-communications is active for the target site.
 */
#[AsDecorator(decorates: EmailSenderInterface::class)]
final class HubEmailSender implements EmailSenderInterface, ResetInterface
{
	public const string PLUGIN_SLUG = 'iikiti-communications';

	/** @var array<int, bool> */
	private array $activeCache = [];

	public function __construct(
		#[AutowireDecorated]
		private readonly EmailSenderInterface $inner,
		private readonly PluginActivationChecker $activationChecker,
		private readonly EntityManagerInterface $entityManager,
		private readonly Connection $connection,
		private readonly DatabaseTableNameResolver $tableNames,
		private readonly EmailSenderRegistry $senderRegistry,
		private readonly SenderPolicyResolver $policyResolver,
		private readonly TransportRouter $transportRouter,
		private readonly EmailHasher $emailHasher,
		private readonly CommunicationsSettings $settings,
		private readonly Environment $twig,
		private readonly MessageBusInterface $messageBus,
		#[Autowire('%mailer_from_email%')]
		private readonly string $defaultFromEmail,
		private readonly ?EmailRenderer $emailRenderer = null,
		private readonly ?EmailTemplateRepository $templateRepository = null,
		private readonly ?TrackingStrategyRegistry $trackingRegistry = null,
		private readonly ?AuditRecorder $auditRecorder = null,
		private readonly ?LoggerInterface $logger = null,
		private readonly ?EmailTransportProviderRegistry $providerRegistry = null,
		private readonly ?CommMessagePayloadCipher $payloadCipher = null,
		private readonly ?AsyncPipelineDispatcher $pipelineDispatcher = null,
	) {
	}

	public function send(OutboundEmail $email): EmailSendResult
	{
		if (!$this->isActiveForSiteId($email->siteId)) {
			return $this->inner->send($email);
		}

		$descriptor = $this->senderRegistry->get($email->senderKey);

		try {
			return $this->sendThroughHub($email, $descriptor);
		} catch (\Throwable $e) {
			if ($descriptor->critical) {
				$this->logger?->error('Critical email hub failure; falling back to core DefaultEmailSender.', [
					'senderKey' => $email->senderKey,
					'siteId' => $email->siteId,
					'error' => ConnectorErrorSanitizer::sanitize($e->getMessage(), 'Hub send error.'),
				]);
				$this->auditRecorder?->record(
					summary: sprintf('Critical sender "%s" fell back to core mailer due to hub error.', $email->senderKey),
					action: 'comm_hub_fallback',
					objectType: 'CommMessage',
					siteId: $email->siteId,
					actorType: 'system',
					details: ['senderKey' => $email->senderKey, 'error' => mb_substr(ConnectorErrorSanitizer::sanitize($e->getMessage(), 'Hub error'), 0, 200)],
				);

				return $this->inner->send($email);
			}

			return EmailSendResult::failed(ConnectorErrorSanitizer::sanitize($e->getMessage(), 'Email delivery failed.'));
		}
	}

	public function reset(): void
	{
		$this->activeCache = [];
	}

	private function isActiveForSiteId(int $siteId): bool
	{
		if (isset($this->activeCache[$siteId])) {
			return $this->activeCache[$siteId];
		}

		if (0 === $siteId) {
			return $this->activeCache[0] = $this->activationChecker->isActiveForApplication(self::PLUGIN_SLUG);
		}

		$site = $this->entityManager->find(Site::class, $siteId);
		if (!$site instanceof Site) {
			return $this->activeCache[$siteId] = false;
		}

		return $this->activeCache[$siteId] = $this->activationChecker->isActiveForSite(self::PLUGIN_SLUG, $site);
	}

	private function sendThroughHub(OutboundEmail $email, EmailSenderDescriptor $descriptor): EmailSendResult
	{
		// Evaluate policy and suppression for EVERY recipient (no multi-recipient bypass).
		$allowedRecipients = [];
		$templateId = null;
		$lastSuppressionReason = null;

		foreach ($email->recipients as $recipient) {
			$hash = $this->emailHasher->hash($recipient->getAddress());
			$policy = $this->policyResolver->evaluate($email->siteId, $descriptor, $hash);
			$templateId = $policy['templateId'];
			if ($policy['allowed']) {
				$allowedRecipients[] = $recipient;
			} else {
				$lastSuppressionReason = $policy['reason'];
			}
		}

		$primaryRecipient = $email->recipients[0]->getAddress();
		$primaryHash = $this->emailHasher->hash($primaryRecipient);
		$msgTable = $this->tableNames->resolve('comm_messages');

		if ([] === $allowedRecipients) {
			$suppressedId = $this->insertMessageRow(
				$msgTable,
				$email->siteId,
				$email->senderKey,
				$descriptor->category->value,
				$primaryRecipient,
				$primaryHash,
				CommMessage::STATUS_SUPPRESSED,
				$email->idempotencyKey,
				null,
				$lastSuppressionReason,
			);

			return EmailSendResult::suppressed(null !== $suppressedId ? (string) $suppressedId : null, $lastSuppressionReason);
		}

		$subject = null;
		$textBody = null;
		$htmlBody = null;
		$links = $email->links;

		if (null !== $templateId && null !== $this->emailRenderer && null !== $this->templateRepository) {
			try {
				$template = $this->templateRepository->find($templateId, null, null, ['filterBySite' => false, 'filterByPublished' => false]);
				if ($template instanceof EmailTemplate && ((int) $template->getSiteId() === $email->siteId || 0 === (int) $template->getSiteId())) {
					$rendered = $this->emailRenderer->render($template, $email->context, $descriptor);
					$subject = $rendered->subject;
					$textBody = $rendered->text;
					$htmlBody = $rendered->html;
					$links = $rendered->links;
				}
			} catch (\Throwable $e) {
				$this->logger?->warning('Custom email template failed to render; falling back to shipped default.', [
					'senderKey' => $email->senderKey,
					'templateId' => $templateId,
					'error' => ConnectorErrorSanitizer::sanitize($e->getMessage(), 'Template render error.'),
				]);
				$this->auditRecorder?->record(
					summary: sprintf('Custom template #%d failed for sender "%s"; fell back to default.', $templateId, $email->senderKey),
					action: 'comm_template_fallback',
					objectType: 'EmailTemplate',
					objectId: $templateId,
					siteId: $email->siteId,
					actorType: 'system',
				);
			}
		}

		if (null === $subject) {
			$rawSubject = null !== $email->subjectOverride ?
				$email->subjectOverride :
				DefaultEmailSender::interpolateSubject($descriptor->defaultSubject, $email->context);
			$subject = DefaultEmailSender::sanitizeSubject($rawSubject);
		}
		$textBody ??= (null !== $email->textOverride ?
			$email->textOverride :
			$this->twig->render($descriptor->defaultTextTemplate, $email->context));
		$htmlBody ??= (null !== $email->htmlOverride ?
			$email->htmlOverride :
			(null !== $descriptor->defaultHtmlTemplate ?
				$this->twig->render($descriptor->defaultHtmlTemplate, $email->context) :
				null));

		$fromEmail = $email->fromOverride?->getAddress() ?? $this->settings->getFromEmail($email->siteId) ?? $this->defaultFromEmail;
		$fromName = $email->fromOverride?->getName() ?? $this->settings->getFromName($email->siteId);

		// Atomic DBAL insert with ON CONFLICT DO NOTHING so Doctrine's EntityManager is never closed on idempotency collision.
		$commMessageId = $this->insertMessageRow(
			$msgTable,
			$email->siteId,
			$email->senderKey,
			$descriptor->category->value,
			$allowedRecipients[0]->getAddress(),
			$this->emailHasher->hash($allowedRecipients[0]->getAddress()),
			CommMessage::STATUS_QUEUED,
			$email->idempotencyKey,
			$links,
			null,
		);
		if (null === $commMessageId) {
			return EmailSendResult::suppressed(null, 'duplicate_idempotency_key');
		}

		// Apply optional per-site tracking strategy (defaults to 'none').
		if (null !== $htmlBody && '' !== trim($htmlBody) && null !== $this->trackingRegistry && '' !== $email->trackingBaseUrl) {
			$strategyKey = $this->settings->getTrackingStrategy($email->siteId);
			if ('none' !== $strategyKey) {
				$htmlBody = $this->trackingRegistry->getClickStrategy($strategyKey)->
					rewriteLinks($htmlBody, $commMessageId, $email->siteId, $links ?? [], $email->trackingBaseUrl);
				$htmlBody = $this->trackingRegistry->getOpenStrategy($strategyKey)->
					injectOpenPixel($htmlBody, $commMessageId, $email->siteId, $email->trackingConsented, $email->trackingBaseUrl);
			}
		}

		$serializedRecipients = array_map(
			static fn (Address $a): array => ['address' => $a->getAddress(), 'name' => $a->getName()],
			$allowedRecipients,
		);
		$serializedAttachments = array_map(
			static fn (EmailAttachment $a): array => [
				'filename' => $a->filename,
				'contentType' => $a->contentType,
				'bodyBase64' => base64_encode($a->body),
				'disposition' => 'attachment',
				'contentId' => null,
			],
			$email->attachments,
		);

		$hasStoredCopy = $this->persistMessageCopyIfAllowed(
			$msgTable,
			$email->siteId,
			$commMessageId,
			$descriptor->category,
			$subject,
			$fromEmail,
			$fromName,
			$email->replyTo?->getAddress(),
			$serializedRecipients,
			$textBody,
			$htmlBody,
			$email->headers,
			$serializedAttachments,
		);

		$isSync = EmailCategory::Security === $descriptor->category || DeliveryMode::Sync === $email->deliveryMode;
		if ($isSync) {
			$resolved = $this->transportRouter->resolve($email->siteId, $descriptor->category);
			$resolved->resetDelivery();
			$from = null !== $fromName && '' !== $fromName ? new Address($fromEmail, $fromName) : new Address($fromEmail);
			$mime = new Email()->
				from($from)->
				to(...$allowedRecipients)->
				subject($subject)->
				text($textBody, 'utf-8');
			if (null !== $htmlBody && '' !== trim($htmlBody)) {
				$mime->html($htmlBody, 'utf-8');
			}
			if (null !== $email->replyTo) {
				$mime->replyTo($email->replyTo);
			}
			foreach ($email->attachments as $attachment) {
				$mime->attach($attachment->body, $attachment->filename, $attachment->contentType);
			}
			foreach ($email->headers as $hName => $hVal) {
				$mime->getHeaders()->addTextHeader($hName, $hVal);
			}
			$mime->getHeaders()->addTextHeader('X-Iikiti-Message-Id', (string) $commMessageId);

			try {
				$sent = $resolved->transport->send($mime);
				$actualEntity = $resolved->getActualEntity();
				$transportId = $actualEntity instanceof EmailTransport && null !== $actualEntity->getId() ? (int) $actualEntity->getId() : null;
				$providerKey = $actualEntity instanceof EmailTransport ? $actualEntity->getProvider() : 'system';
				$providerId = null !== $sent ? $sent->getMessageId() : null;
				$this->connection->executeStatement(
					sprintf(
						'UPDATE %s SET status = :status, transport_id = :tid, last_provider_key = :pkey, provider_message_id = :pid, attempt_count = attempt_count + 1, last_attempt_at = NOW(), sent_at = NOW() WHERE id = :id',
						$msgTable,
					),
					['status' => CommMessage::STATUS_SENT, 'tid' => $transportId, 'pkey' => $providerKey, 'pid' => $providerId, 'id' => $commMessageId],
				);
				$this->recordAttemptEvent($email->siteId, $commMessageId, 'attempt_sent', ['transportId' => $transportId, 'providerKey' => $providerKey, 'providerMessageId' => $providerId]);
				$this->dispatchPipelineOutcome($email->siteId, $commMessageId, $email->senderKey, $descriptor->category->value, $allowedRecipients[0]->getAddress(), $transportId, $providerKey, 'comm.email_sent', null, null, $hasStoredCopy, $email->headers);

				return EmailSendResult::sent((string) $commMessageId, $providerId);
			} catch (\Throwable $e) {
				$actualEntity = $resolved->getActualEntity();
				$transportId = $actualEntity instanceof EmailTransport && null !== $actualEntity->getId() ? (int) $actualEntity->getId() : null;
				$providerKey = $actualEntity instanceof EmailTransport ? $actualEntity->getProvider() : 'system';
				$sanitizedErr = ConnectorErrorSanitizer::sanitize($e->getMessage(), 'Email delivery failed.');
				$errorCode = EmailResendService::classifyErrorCode($e);

				if ($descriptor->critical) {
					// Attempt core fallback before marking failed or triggering comm.email_failed.
					try {
						$fallbackResult = $this->inner->send($email);
						if ('sent' === $fallbackResult->status) {
							$this->connection->executeStatement(
								sprintf(
									'UPDATE %s SET status = :status, transport_id = NULL, last_provider_key = :pkey, error = NULL, last_error_code = NULL, attempt_count = attempt_count + 1, last_attempt_at = NOW(), sent_at = NOW() WHERE id = :id',
									$msgTable,
								),
								['status' => CommMessage::STATUS_SENT, 'pkey' => 'core_fallback', 'id' => $commMessageId],
							);
							$this->recordAttemptEvent($email->siteId, $commMessageId, 'attempt_sent', ['providerKey' => 'core_fallback', 'afterError' => $errorCode]);

							return $fallbackResult;
						}
					} catch (\Throwable) {
						// Fall through to mark failed and re-throw original error.
					}
				}

				$this->connection->executeStatement(
					sprintf(
						'UPDATE %s SET status = :status, transport_id = :tid, last_provider_key = :pkey, error = :err, last_error_code = :code, attempt_count = attempt_count + 1, last_attempt_at = NOW() WHERE id = :id',
						$msgTable,
					),
					['status' => CommMessage::STATUS_FAILED, 'tid' => $transportId, 'pkey' => $providerKey, 'err' => mb_substr($sanitizedErr, 0, 500), 'code' => $errorCode, 'id' => $commMessageId],
				);
				$this->recordAttemptEvent($email->siteId, $commMessageId, 'attempt_failed', ['transportId' => $transportId, 'providerKey' => $providerKey, 'error' => mb_substr($sanitizedErr, 0, 300), 'errorCode' => $errorCode]);
				$this->dispatchPipelineOutcome($email->siteId, $commMessageId, $email->senderKey, $descriptor->category->value, $allowedRecipients[0]->getAddress(), $transportId, $providerKey, 'comm.email_failed', $sanitizedErr, $errorCode, $hasStoredCopy, $email->headers);

				throw $e;
			}
		}

		$queuedMsg = new SendQueuedEmailMessage(
			commMessageId: $commMessageId,
			siteId: $email->siteId,
			senderKey: $email->senderKey,
			category: $descriptor->category->value,
			recipients: $serializedRecipients,
			subject: $subject,
			textBody: $textBody,
			htmlBody: $htmlBody,
			replyTo: $email->replyTo?->getAddress(),
			fromEmail: $fromEmail,
			fromName: $fromName,
			attachments: $serializedAttachments,
			headers: $email->headers,
		);

		$stamps = EmailCategory::Marketing === $descriptor->category ?
			[new TransportNamesStamp(['communications_bulk'])] :
			[];
		$this->messageBus->dispatch($queuedMsg, $stamps);

		return EmailSendResult::queued((string) $commMessageId);
	}

	/**
	 * @param list<array{address: string, name: string}>                                                                        $recipients
	 * @param array<string, string>                                                                                             $headers
	 * @param list<array{filename: string, contentType: string, bodyBase64: string, disposition?: string, contentId?: ?string}> $attachments
	 */
	private function persistMessageCopyIfAllowed(
		string $msgTable,
		int $siteId,
		int $commMessageId,
		EmailCategory $category,
		string $subject,
		string $fromEmail,
		?string $fromName,
		?string $replyTo,
		array $recipients,
		string $textBody,
		?string $htmlBody,
		array $headers,
		array $attachments,
	): bool {
		// Always persist lightweight metadata for delivery monitor readability (truncated to column limits).
		$metaParams = [
			'subject' => mb_substr($subject, 0, 255),
			'fromEmail' => mb_substr($fromEmail, 0, 320),
			'fromName' => null !== $fromName ? mb_substr($fromName, 0, 255) : null,
			'replyTo' => null !== $replyTo ? mb_substr($replyTo, 0, 320) : null,
			'recipients' => json_encode($recipients, JSON_THROW_ON_ERROR),
			'id' => $commMessageId,
		];
		$this->connection->executeStatement(
			sprintf('UPDATE %s SET subject = :subject, from_email = :fromEmail, from_name = :fromName, reply_to = :replyTo, recipients_json = :recipients WHERE id = :id', $msgTable),
			$metaParams,
		);

		if (null === $this->payloadCipher || !$this->settings->shouldStoreMessageCopies($siteId)) {
			return false;
		}
		if (EmailCategory::Security === $category && !$this->settings->shouldStoreSecurityEmailCopies($siteId)) {
			return false;
		}

		$retentionDays = $this->settings->getMessageCopyRetentionDays($siteId);
		if ($retentionDays <= 0) {
			return false;
		}

		$rawPayload = [
			'textBody' => $textBody,
			'htmlBody' => $htmlBody,
			'headers' => $headers,
			'attachments' => $attachments,
		];
		$estimatedBytes = strlen(json_encode($rawPayload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
		$maxBytes = $this->settings->getMaxStoredCopyBytes($siteId);
		if ($estimatedBytes > $maxBytes) {
			$this->logger?->info('Skipping stored email copy because payload exceeds maxStoredCopyBytes.', [
				'commMessageId' => $commMessageId,
				'siteId' => $siteId,
				'bytes' => $estimatedBytes,
				'maxBytes' => $maxBytes,
			]);

			return false;
		}

		try {
			$encrypted = $this->payloadCipher->encrypt($siteId, $commMessageId, $rawPayload);
			$expiresAt = new \DateTimeImmutable(sprintf('+%d days', $retentionDays), new \DateTimeZone('UTC'));
			$this->connection->executeStatement(
				sprintf('UPDATE %s SET payload_encrypted = :payload, payload_expires_at = :expires WHERE id = :id', $msgTable),
				[
					'payload' => $encrypted,
					'expires' => $expiresAt->format('Y-m-d H:i:sP'),
					'id' => $commMessageId,
				],
			);

			return true;
		} catch (\Throwable $e) {
			$this->logger?->warning('Failed to encrypt and store email copy; continuing delivery.', [
				'commMessageId' => $commMessageId,
				'error' => ConnectorErrorSanitizer::sanitize($e->getMessage(), 'Encryption error.'),
			]);

			return false;
		}
	}

	/**
	 * @param array<string, mixed> $meta
	 */
	private function recordAttemptEvent(int $siteId, int $messageId, string $type, array $meta): void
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
	private function dispatchPipelineOutcome(
		int $siteId,
		int $messageId,
		string $senderKey,
		string $category,
		string $recipient,
		?int $transportId,
		?string $providerKey,
		string $triggerKey,
		?string $errorReason,
		?string $errorCode,
		bool $hasStoredCopy,
		array $headers,
	): void {
		if (null === $this->pipelineDispatcher) {
			return;
		}
		if ('comm.email_failed' === $triggerKey && EmailResendService::shouldSuppressFailureTrigger($senderKey, $headers)) {
			return;
		}

		$payload = [
			'message_id' => $messageId,
			'site_id' => $siteId,
			'sender_key' => $senderKey,
			'category' => $category,
			'recipient' => $recipient,
			'transport_id' => $transportId,
			'provider_key' => $providerKey,
			'attempt_count' => 1,
			'is_retry' => false,
		];
		if ('comm.email_failed' === $triggerKey) {
			$payload['error_reason'] = $errorReason ?? 'Delivery failed';
			$payload['error_code'] = $errorCode ?? 'delivery_error';
			$payload['can_resend'] = $hasStoredCopy && 1 < $this->settings->getMaxResendAttempts($siteId);
		}

		try {
			$this->pipelineDispatcher->dispatch($siteId, $triggerKey, $payload);
		} catch (\Throwable) {
			// Never mask delivery outcome.
		}
	}

	/**
	 * @param list<string>|null $links
	 */
	private function insertMessageRow(
		string $table,
		int $siteId,
		string $senderKey,
		string $category,
		string $recipient,
		string $recipientHash,
		string $status,
		?string $idempotencyKey,
		?array $links,
		?string $error,
	): ?int {
		$sql = sprintf(
			'INSERT INTO %s (site_id, sender_key, category, recipient, recipient_hash, status, idempotency_key, links, error, queued_at)
			 VALUES (:siteId, :senderKey, :category, :recipient, :recipientHash, :status, :idem, :links, :error, NOW())
			 ON CONFLICT (site_id, idempotency_key) DO NOTHING
			 RETURNING id',
			$table,
		);
		$id = $this->connection->fetchOne($sql, [
			'siteId' => $siteId,
			'senderKey' => $senderKey,
			'category' => $category,
			'recipient' => $recipient,
			'recipientHash' => $recipientHash,
			'status' => $status,
			'idem' => $idempotencyKey,
			'links' => null !== $links ? json_encode($links, JSON_THROW_ON_ERROR) : null,
			'error' => null !== $error ? mb_substr($error, 0, 500) : null,
		]);

		return false !== $id && null !== $id ? (int) $id : null;
	}
}
