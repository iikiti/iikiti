<?php

declare(strict_types=1);

namespace iikiti\CMS\Pipeline\Model;

final readonly class PipelineStepResponse
{
	public const TYPE_SUSPENDED = 'suspended';
	public const TYPE_COMPLETED = 'completed';
	public const TYPE_REDIRECT = 'redirect';
	public const TYPE_ERROR = 'error';

	/**
	 * @param array<string, mixed> $payload
	 */
	public function __construct(
		public string $type,
		public ?string $nodeId = null,
		public ?string $stepNonce = null,
		public array $payload = [],
		public ?string $redirectUrl = null,
		public ?string $errorCode = null,
		public ?string $errorMessage = null,
	) {
	}
}
