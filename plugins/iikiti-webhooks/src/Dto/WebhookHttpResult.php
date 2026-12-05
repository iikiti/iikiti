<?php

declare(strict_types=1);

namespace iikiti\Extension\Webhooks\Dto;

/**
 * Bounded outcome of a single outbound webhook HTTP delivery attempt.
 */
final readonly class WebhookHttpResult
{
	/**
	 * @param array<string,string>|null $responseHeadersExcerpt
	 */
	public function __construct(
		public ?int $httpStatus,
		public int $durationMs,
		public ?array $responseHeadersExcerpt,
		public ?string $responseBodyExcerpt,
		public ?string $errorMessage,
		public bool $ssrfBlocked = false,
		public ?int $retryAfterSeconds = null,
	) {
	}

	public function isSuccess(): bool
	{
		return null !== $this->httpStatus && $this->httpStatus >= 200 && $this->httpStatus < 300;
	}

	public function isRetryable(): bool
	{
		if ($this->ssrfBlocked) {
			return false;
		}
		if (null === $this->httpStatus) {
			return true;
		}

		return $this->httpStatus >= 500 || 408 === $this->httpStatus || 429 === $this->httpStatus;
	}
}
