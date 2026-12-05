<?php

declare(strict_types=1);

namespace iikiti\Extension\Captcha\Driver;

final readonly class CaptchaVerificationResult
{
	/**
	 * @param list<string>        $errorCodes
	 * @param array<string,mixed> $rawMeta
	 */
	public function __construct(
		public bool $success,
		public ?float $score = null,
		public array $errorCodes = [],
		public bool $upstreamError = false,
		public array $rawMeta = [],
	) {
	}
}
