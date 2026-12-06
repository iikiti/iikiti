<?php

declare(strict_types=1);

namespace iikiti\Extension\Comments\Service;

final readonly class CommentEligibilityResult
{
	public function __construct(
		public bool $allowed,
		public ?string $reasonCode = null,
		public ?string $message = null,
	) {
	}

	public static function allow(): self
	{
		return new self(true);
	}

	public static function deny(string $reasonCode, string $message): self
	{
		return new self(false, $reasonCode, $message);
	}
}
