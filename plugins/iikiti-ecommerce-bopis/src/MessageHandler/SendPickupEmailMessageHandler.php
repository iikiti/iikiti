<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceBopis\MessageHandler;

use iikiti\CMS\Mail\EmailSenderInterface;
use iikiti\Extension\EcommerceBopis\Message\SendPickupEmailMessage;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class SendPickupEmailMessageHandler
{
	public function __construct(
		private EmailSenderInterface $emailSender,
	) {
	}

	public function __invoke(SendPickupEmailMessage $message): void
	{
		$this->emailSender->send(
			senderKey: $message->senderKey,
			to: $message->recipientEmail,
			context: $message->context,
			siteId: $message->siteId,
		);
	}
}
