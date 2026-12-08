<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\Release\Adapter;

final readonly class ReleaseItemBaseline
{
	public function __construct(
		public ?int $revisionNumber,
		public ?string $hash,
	) {
	}
}
