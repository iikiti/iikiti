<?php

declare(strict_types=1);

namespace iikiti\Extension\Communications\Mail;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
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
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\Extension\Communications\Entity\CommMessage;
use iikiti\Extension\Communications\Entity\EmailTemplate;
use iikiti\Extension\Communications\Entity\EmailTransport;
use iikiti\Extension\Communications\Message\SendQueuedEmailMessage;
use iikiti\Extension\Communications\Render\EmailRenderer;
use iikiti\Extension\Communications\Repository\EmailTemplateRepository;
use iikiti\Extension\Communications\Service\CommunicationsSettings;
use iikiti\Extension\Communications\Service\EmailHasher;
use iikiti\Extension\Communications\Service\SenderPolicyResolver;
use iikiti\Extension\Communications\Service\TransportRouter;
use iikiti\Extension\Communications\Tracking\TrackingStrategyRegistry;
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
					'error' => $e->getMessage(),
				]);
				$this->auditRecorder?->record(
					summary: sprintf('Critical sender "%s" fell back to core mailer due to hub error.', $email->senderKey),
					action: 'comm_hub_fallback',
					objectType: 'CommMessage',
					siteId: $email->siteId,
					actorType: 'system',
					details: ['senderKey' => $email->senderKey, 'error' => mb_substr($e->getMessage(), 0, 200)],
				);

				return $this->inner->send($email);
			}

			return EmailSendResult::failed($e->getMessage());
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
					'error' => $e->getMessage(),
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

		$isSync = EmailCategory::Security === $descriptor->category || DeliveryMode::Sync === $email->deliveryMode;
		if ($isSync) {
			$resolved = $this->transportRouter->resolve($email->siteId, $descriptor->category);
			$from = null !== $fromName && '' !== $fromName ? new Address($fromEmail, $fromName) : new Address($fromEmail);
			$mime = new Email()->
				from($from)->
				to(...$allowedRecipients)->
				subject($subject)->
				text($textBody);
			if (null !== $htmlBody && '' !== trim($htmlBody)) {
				$mime->html($htmlBody);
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

			$transportId = null;
			if ($resolved->entity instanceof EmailTransport) {
				$transportId = null !== $resolved->entity->getId() ? (int) $resolved->entity->getId() : null;
				$cfg = $resolved->entity->getConfig();
				if (EmailTransport::PROVIDER_POSTMARK === $resolved->entity->getProvider() && is_string($cfg['messageStream'] ?? null) && '' !== $cfg['messageStream']) {
					$mime->getHeaders()->addTextHeader('X-PM-Message-Stream', $cfg['messageStream']);
				}
				if (EmailTransport::PROVIDER_SES === $resolved->entity->getProvider() && is_string($cfg['configurationSet'] ?? null) && '' !== $cfg['configurationSet']) {
					$mime->getHeaders()->addTextHeader('X-SES-CONFIGURATION-SET', $cfg['configurationSet']);
				}
			}

			try {
				$sent = $resolved->transport->send($mime);
				$providerId = null !== $sent ? $sent->getMessageId() : null;
				$this->connection->executeStatement(
					sprintf('UPDATE %s SET status = :status, transport_id = :tid, provider_message_id = :pid, sent_at = NOW() WHERE id = :id', $msgTable),
					['status' => CommMessage::STATUS_SENT, 'tid' => $transportId, 'pid' => $providerId, 'id' => $commMessageId],
				);

				return EmailSendResult::sent((string) $commMessageId, $providerId);
			} catch (\Throwable $e) {
				$this->connection->executeStatement(
					sprintf('UPDATE %s SET status = :status, transport_id = :tid, error = :err WHERE id = :id', $msgTable),
					['status' => CommMessage::STATUS_FAILED, 'tid' => $transportId, 'err' => mb_substr($e->getMessage(), 0, 500), 'id' => $commMessageId],
				);

				throw $e;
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
			],
			$email->attachments,
		);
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
