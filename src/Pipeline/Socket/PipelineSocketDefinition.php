<?php

declare(strict_types=1);

namespace iikiti\CMS\Pipeline\Socket;

final readonly class PipelineSocketDefinition
{
	/**
	 * @param list<string> $accepts
	 * @param list<string> $rejects
	 */
	public function __construct(
		public string $name,
		public string $label,
		public string $direction,
		public string $type,
		public array $accepts = [],
		public array $rejects = [],
		public bool $required = false,
		public ?int $maxConnections = 1,
		public bool $sensitive = false,
	) {
	}

	/** @return array<string, mixed> */
	public function toArray(): array
	{
		return [
			'name' => $this->name,
			'label' => $this->label,
			'direction' => $this->direction,
			'type' => $this->type,
			'accepts' => $this->accepts,
			'rejects' => $this->rejects,
			'required' => $this->required,
			'maxConnections' => $this->maxConnections,
			'sensitive' => $this->sensitive,
		];
	}
}
