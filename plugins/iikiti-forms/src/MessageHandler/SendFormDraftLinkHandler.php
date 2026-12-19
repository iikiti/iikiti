<?php

declare(strict_types=1);

namespace iikiti\Extension\Forms\MessageHandler;

use iikiti\CMS\Mail\DeliveryMode;
use iikiti\CMS\Mail\EmailSenderInterface;
use iikiti\CMS\Mail\OutboundEmail;
use iikiti\Extension\Forms\Mail\FormsEmailSenderProvider;
use iikiti\Extension\Forms\Message\SendFormDraftLink;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Mime\Address;

#[AsMessageHandler]
final readonly class SendFormDraftLinkHandler
{
	public function __construct(
		private EmailSenderInterface $emailSender,
	) {
	}

	public function __invoke(SendFormDraftLink $message): void
	{
		$email = new OutboundEmail(
			senderKey: FormsEmailSenderProvider::DRAFT_RESUME_LINK,
			siteId: $message->siteId,
			recipients: [new Address($message->recipientEmail)],
			context: [
				'formTitle' => $message->formTitle,
				'formSlug' => $message->formSlug,
				'resumeUrl' => $message->resumeUrl,
				'expiresAt' => $message->expiresAtIso,
			],
			idempotencyKey: $message->idempotencyKey,
			deliveryMode: DeliveryMode::Sync,
		);

		$this->emailSender->send($email);
	}
}
