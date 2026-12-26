<?php

declare(strict_types=1);

namespace iikiti\CMS\DigitalAsset\PerceptualHash;

final readonly class PerceptualHashResult
{
	public function __construct(
		public string $dhash,
		public string $phash,
	) {
	}
}
