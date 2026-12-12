<?php

declare(strict_types=1);

namespace iikiti\Extension\MfaEmail\Mail;

use iikiti\CMS\Authentication\Mail\MfaCodeMailerInterface;
use iikiti\CMS\Mail\DeliveryMode;
use iikiti\CMS\Mail\EmailSenderInterface;
use iikiti\CMS\Mail\OutboundEmail;
use iikiti\CMS\Registry\SiteRegistry;
use Symfony\Component\DependencyInjection\Attribute\Autoconfigure;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mime\Address;

/**
 * Sends verification codes by e-mail.
 */
#[Autoconfigure(lazy: true)]
class MfaCodeMailer implements MfaCodeMailerInterface
{
	public function __construct(
		private readonly EmailSenderInterface $emailSender,
		#[Autowire('%mfa.sender_email%')]
		private readonly string $senderEmail,
	) {
	}

	public function sendCode(string $email, string $code): void
	{
		$siteId = SiteRegistry::hasCurrent() ? (int) (SiteRegistry::getCurrent()->getId() ?? 0) : 0;

		$this->emailSender->send(new OutboundEmail(
			senderKey: MfaEmailSenderProvider::MFA_CODE,
			siteId: $siteId,
			recipients: [new Address($email)],
			context: ['code' => $code],
			deliveryMode: DeliveryMode::Sync,
			fromOverride: new Address($this->senderEmail),
		));
	}
}
