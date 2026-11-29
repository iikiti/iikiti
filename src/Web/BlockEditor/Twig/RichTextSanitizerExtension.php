<?php

declare(strict_types=1);

namespace iikiti\CMS\Web\BlockEditor\Twig;

use iikiti\CMS\Web\BlockEditor\Sanitize\RichTextSanitizer;
use Twig\Attribute\AsTwigFilter;

final readonly class RichTextSanitizerExtension
{
	public function __construct(
		private RichTextSanitizer $sanitizer,
	) {
	}

	#[AsTwigFilter('iikiti_sanitize_richtext', isSafe: ['html'])]
	public function sanitize(mixed $value): string
	{
		if (!is_string($value)) {
			return '';
		}

		return $this->sanitizer->sanitize($value);
	}
}
