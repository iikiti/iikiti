<?php

declare(strict_types=1);

namespace iikiti\Extension\Forms\Message;

final readonly class SendFormNotification
{
	/**
	 * @param array<string,mixed> $payload
	 * @param list<int>           $documentIds
	 */
	public function __construct(
		public int $deliveryId,
		public int $siteId,
		public int $formId,
		public string $formSlug,
		public string $formTitle,
		public ?int $submissionId,
		public string $recipientEmail,
		public string $subject,
		public string $format = 'both',
		public ?string $htmlBody = null,
		public ?string $textBody = null,
		public ?string $replyTo = null,
		public array $payload = [],
		public array $documentIds = [],
	) {
	}
}
