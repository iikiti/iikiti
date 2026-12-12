<?php

declare(strict_types=1);

namespace iikiti\CMS\Mail;

interface EmailSenderInterface
{
	public function send(OutboundEmail $email): EmailSendResult;
}
