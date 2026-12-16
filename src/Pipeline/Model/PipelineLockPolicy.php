<?php

declare(strict_types=1);

namespace iikiti\CMS\Pipeline\Model;

final readonly class PipelineLockPolicy
{
	public function __construct(
		public bool $deletable = true,
		public bool $editable = true,
		public bool $disableable = true,
		public bool $duplicatable = true,
	) {
	}

	/** @return array{deletable: bool, editable: bool, disableable: bool, duplicatable: bool} */
	public function toArray(): array
	{
		return [
			'deletable' => $this->deletable,
			'editable' => $this->editable,
			'disableable' => $this->disableable,
			'duplicatable' => $this->duplicatable,
		];
	}
}
