<?php

declare(strict_types=1);

namespace iikiti\CMS\Forms\Spam;

final readonly class FormSpamFeedbackContext
{
	/**
	 * @param array<string,mixed>       $normalizedPayload
	 * @param list<array<string,mixed>> $fieldsSchema
	 */
	public function __construct(
		public int $siteId,
		public int $formId,
		public string $formSlug,
		public int $submissionId,
		public array $normalizedPayload,
		public array $fieldsSchema = [],
		public ?string $userAgent = null,
		public ?string $refererUrl = null,
		public ?string $pageUrl = null,
		public ?string $locale = null,
		public ?string $clientIp = null,
	) {
	}
}
