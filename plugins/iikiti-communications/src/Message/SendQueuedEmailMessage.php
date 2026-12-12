<?php

declare(strict_types=1);

namespace iikiti\Extension\Communications\Message;

final readonly class SendQueuedEmailMessage
{
	/**
	 * @param list<array{address: string, name: string}>                             $recipients
	 * @param list<array{filename: string, contentType: string, bodyBase64: string}> $attachments
	 * @param array<string, string>                                                  $headers
	 */
	public function __construct(
		public int $commMessageId,
		public int $siteId,
		public string $senderKey,
		public string $category,
		public array $recipients,
		public string $subject,
		public string $textBody,
		public ?string $htmlBody = null,
		public ?string $replyTo = null,
		public ?string $fromEmail = null,
		public ?string $fromName = null,
		public array $attachments = [],
		public array $headers = [],
	) {
	}
}
