<?php

declare(strict_types=1);

namespace iikiti\Extension\ContentHealth\Message;

final readonly class EvaluateStalenessMessage
{
	public function __construct(
		public int $siteId,
	) {
	}
}
