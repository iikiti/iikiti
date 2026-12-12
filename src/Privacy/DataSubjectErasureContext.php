<?php

declare(strict_types=1);

namespace iikiti\CMS\Privacy;

final readonly class DataSubjectErasureContext
{
	public function __construct(
		public ErasureStrategy $strategy = ErasureStrategy::ANONYMIZE,
		public bool $allowLegalHoldOverride = false,
		public int $siteId = 0,
		public string $requestUuid = '',
	) {
	}
}
