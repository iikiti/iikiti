<?php

declare(strict_types=1);

namespace iikiti\CMS\Message;

final readonly class TranslationJobCreatedMessage
{
	public function __construct(
		public int $jobId,
		public int $siteId,
		public string $sourceObjectType,
		public int $sourceObjectId,
		public string $targetLocale,
		public ?string $providerKey = null,
	) {
	}
}
