<?php

declare(strict_types=1);

namespace iikiti\Extension\Translation\Dto;

final readonly class ApplyTranslationResult
{
	/**
	 * @param list<string> $warnings
	 */
	public function __construct(
		public bool $ok,
		public int $appliedUnits,
		public ?int $version = null,
		public bool $published = false,
		public array $warnings = [],
		public ?string $error = null,
	) {
	}
}
