<?php

declare(strict_types=1);

namespace iikiti\CMS\Cache\Edge;

/**
 * Outcome of a CDN purge or connectivity test operation.
 */
final readonly class PurgeResult
{
	public function __construct(
		public bool $success,
		public string $provider,
		public int $purgedCount = 0,
		public ?string $error = null,
		public ?int $httpStatus = null,
		public bool $retryable = false,
	) {
	}

	public static function ok(string $provider, int $purgedCount = 0, ?int $httpStatus = null): self
	{
		return new self(true, $provider, $purgedCount, null, $httpStatus, false);
	}

	public static function failure(
		string $provider,
		string $error,
		?int $httpStatus = null,
		bool $retryable = false,
	): self {
		return new self(false, $provider, 0, $error, $httpStatus, $retryable);
	}

	/** @return array{success:bool,provider:string,purgedCount:int,error:?string,httpStatus:?int,retryable:bool} */
	public function toArray(): array
	{
		return [
			'success' => $this->success,
			'provider' => $this->provider,
			'purgedCount' => $this->purgedCount,
			'error' => $this->error,
			'httpStatus' => $this->httpStatus,
			'retryable' => $this->retryable,
		];
	}
}
