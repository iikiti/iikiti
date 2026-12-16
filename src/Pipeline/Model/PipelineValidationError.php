<?php

declare(strict_types=1);

namespace iikiti\CMS\Pipeline\Model;

final readonly class PipelineValidationError
{
	public function __construct(
		public string $code,
		public string $message,
		public ?string $nodeId = null,
		public ?string $edgeId = null,
		public ?string $socketName = null,
	) {
	}

	/** @return array<string, ?string> */
	public function toArray(): array
	{
		return [
			'code' => $this->code,
			'message' => $this->message,
			'nodeId' => $this->nodeId,
			'edgeId' => $this->edgeId,
			'socketName' => $this->socketName,
		];
	}
}
