<?php

declare(strict_types=1);

namespace iikiti\CMS\Pipeline\Model;

final readonly class PipelineNode
{
	/**
	 * @param array<string, mixed>      $config
	 * @param array{x: float, y: float} $position
	 */
	public function __construct(
		public string $id,
		public string $key,
		public PipelineNodeKind $kind,
		public string $label = '',
		public array $config = [],
		public array $position = ['x' => 0.0, 'y' => 0.0],
		public PipelineNodeLocks $locks = new PipelineNodeLocks(),
	) {
	}

	/** @param array<string, mixed> $data */
	public static function fromArray(array $data): self
	{
		$pos = is_array($data['position'] ?? null) ? $data['position'] : [];
		$locks = is_array($data['locks'] ?? null) ? PipelineNodeLocks::fromArray($data['locks']) : new PipelineNodeLocks();
		$kindStr = is_string($data['kind'] ?? null) ? $data['kind'] : PipelineNodeKind::ACTION->value;
		$kind = PipelineNodeKind::tryFrom($kindStr) ?? PipelineNodeKind::ACTION;

		return new self(
			id: is_string($data['id'] ?? null) ? $data['id'] : '',
			key: is_string($data['key'] ?? null) ? $data['key'] : '',
			kind: $kind,
			label: is_string($data['label'] ?? null) ? $data['label'] : '',
			config: is_array($data['config'] ?? null) ? $data['config'] : [],
			position: [
				'x' => is_numeric($pos['x'] ?? null) ? (float) $pos['x'] : 0.0,
				'y' => is_numeric($pos['y'] ?? null) ? (float) $pos['y'] : 0.0,
			],
			locks: $locks,
		);
	}

	/** @return array<string, mixed> */
	public function toArray(): array
	{
		return [
			'id' => $this->id,
			'key' => $this->key,
			'kind' => $this->kind->value,
			'label' => $this->label,
			'config' => $this->config,
			'position' => $this->position,
			'locks' => $this->locks->toArray(),
		];
	}
}
