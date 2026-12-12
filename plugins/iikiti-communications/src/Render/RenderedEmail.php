<?php

declare(strict_types=1);

namespace iikiti\Extension\Communications\Render;

final readonly class RenderedEmail
{
	/**
	 * @param list<string> $links
	 */
	public function __construct(
		public string $subject,
		public string $preheader,
		public string $html,
		public string $text,
		public array $links = [],
	) {
	}
}
