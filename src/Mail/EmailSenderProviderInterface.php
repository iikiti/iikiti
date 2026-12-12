<?php

declare(strict_types=1);

namespace iikiti\CMS\Mail;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

#[AutoconfigureTag('iikiti.mail.sender_provider')]
interface EmailSenderProviderInterface
{
	/**
	 * @return list<EmailSenderDescriptor>
	 */
	public function getEmailSenders(): array;
}
