<?php

declare(strict_types=1);

namespace iikiti\CMS\Forms\Spam;

use Symfony\Component\HttpFoundation\Request;

final readonly class FormSpamContext
{
	/**
	 * @param array<string,mixed>       $formSpamConfig
	 * @param array<string,mixed>       $normalizedPayload
	 * @param list<array<string,mixed>> $fieldsSchema
	 * @param array<string,mixed>       $meta
	 */
	public function __construct(
		public int $siteId,
		public int $formId,
		public string $formSlug,
		public array $formSpamConfig,
		public Request $request,
		public array $normalizedPayload,
		public string $clientIp,
		public ?string $rawSubmissionToken = null,
		public ?string $contentHash = null,
		public ?string $ipHash = null,
		public array $fieldsSchema = [],
		public array $meta = [],
	) {
	}
}
