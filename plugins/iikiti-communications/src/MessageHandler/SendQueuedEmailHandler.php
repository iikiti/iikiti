<?php

declare(strict_types=1);

namespace iikiti\Extension\Communications\MessageHandler;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Mail\EmailCategory;
use iikiti\Extension\Communications\Entity\CommMessage;
use iikiti\Extension\Communications\Entity\EmailTransport;
use iikiti\Extension\Communications\Message\SendQueuedEmailMessage;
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
		private TransportRouter $transportRouter,
		#[Autowire('%mailer_from_email%')]
		private string $defaultFromEmail,
	) {
	}

	public function __invoke(SendQueuedEmailMessage $message): void
	{
		$record = $this->entityManager->find(CommMessage::class, $message->commMessageId);
		if (!$record instanceof CommMessage) {
			return;
		}

		$category = EmailCategory::tryFrom($message->category) ?? EmailCategory::Transactional;
		$resolved = $this->transportRouter->resolve($message->siteId, $category);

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
			text($message->textBody);

		if (null !== $message->htmlBody && '' !== trim($message->htmlBody)) {
			$email->html($message->htmlBody);
		}
		if (null !== $message->replyTo && '' !== trim($message->replyTo)) {
			$email->replyTo(new Address($message->replyTo));
		}
		foreach ($message->attachments as $attachment) {
			$decoded = base64_decode($attachment['bodyBase64'], true);
			if (false !== $decoded) {
				$email->attach($decoded, $attachment['filename'], $attachment['contentType']);
			}
		}
		foreach ($message->headers as $hName => $hVal) {
			$email->getHeaders()->addTextHeader($hName, $hVal);
		}

		$email->getHeaders()->addTextHeader('X-Iikiti-Message-Id', (string) $message->commMessageId);

		if ($resolved->entity instanceof EmailTransport) {
			if (null !== $resolved->entity->getId()) {
				$record->setTransportId((int) $resolved->entity->getId());
			}
			$cfg = $resolved->entity->getConfig();
			if (EmailTransport::PROVIDER_POSTMARK === $resolved->entity->getProvider() && is_string($cfg['messageStream'] ?? null) && '' !== $cfg['messageStream']) {
				$email->getHeaders()->addTextHeader('X-PM-Message-Stream', $cfg['messageStream']);
			}
			if (EmailTransport::PROVIDER_SES === $resolved->entity->getProvider() && is_string($cfg['configurationSet'] ?? null) && '' !== $cfg['configurationSet']) {
				$email->getHeaders()->addTextHeader('X-SES-CONFIGURATION-SET', $cfg['configurationSet']);
			}
		}

		try {
			$sent = $resolved->transport->send($email);
			$providerId = null !== $sent ? $sent->getMessageId() : null;
			$record->markSent($providerId);
			$this->entityManager->flush();
		} catch (\Throwable $e) {
			$record->setStatus(CommMessage::STATUS_FAILED);
			$record->setError($e->getMessage());
			$this->entityManager->flush();

			throw $e;
		}
	}
}
