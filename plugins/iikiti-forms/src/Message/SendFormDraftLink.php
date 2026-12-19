<?php

declare(strict_types=1);

namespace iikiti\Extension\Forms\Message;

final readonly class SendFormDraftLink
{
	public function __construct(
		public int $siteId,
		public string $recipientEmail,
		public string $formTitle,
		public string $formSlug,
		public string $resumeUrl,
		public string $expiresAtIso,
		public string $idempotencyKey,
	) {
	}
}
