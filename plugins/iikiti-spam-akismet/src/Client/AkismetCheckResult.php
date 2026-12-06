<?php

declare(strict_types=1);

namespace iikiti\Extension\SpamAkismet\Client;

final readonly class AkismetCheckResult
{
	public function __construct(
		public bool $isSpam,
		public bool $proTipDiscard = false,
		public bool $upstreamError = false,
		public ?string $debugHelp = null,
	) {
	}
}
