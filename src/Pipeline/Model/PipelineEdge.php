<?php

declare(strict_types=1);

namespace iikiti\CMS\Pipeline\Model;

final readonly class PipelineEdge
{
	public function __construct(
		public string $id,
		public string $sourceNodeId,
		public string $sourceSocket,
		public string $targetNodeId,
		public string $targetSocket,
		public bool $locked = false,
	) {
	}

	/** @param array<string, mixed> $data */
	public static function fromArray(array $data): self
	{
		return new self(
			id: is_string($data['id'] ?? null) ? $data['id'] : '',
			sourceNodeId: is_string($data['sourceNodeId'] ?? $data['source_node_id'] ?? null) ? (string) ($data['sourceNodeId'] ?? $data['source_node_id']) : '',
			sourceSocket: is_string($data['sourceSocket'] ?? $data['source_socket'] ?? null) ? (string) ($data['sourceSocket'] ?? $data['source_socket']) : '',
			targetNodeId: is_string($data['targetNodeId'] ?? $data['target_node_id'] ?? null) ? (string) ($data['targetNodeId'] ?? $data['target_node_id']) : '',
			targetSocket: is_string($data['targetSocket'] ?? $data['target_socket'] ?? null) ? (string) ($data['targetSocket'] ?? $data['target_socket']) : '',
			locked: (bool) ($data['locked'] ?? false),
		);
	}

	/** @return array<string, mixed> */
	public function toArray(): array
	{
		return [
			'id' => $this->id,
			'sourceNodeId' => $this->sourceNodeId,
			'sourceSocket' => $this->sourceSocket,
			'targetNodeId' => $this->targetNodeId,
			'targetSocket' => $this->targetSocket,
			'locked' => $this->locked,
		];
	}

	public function signature(): string
	{
		return sprintf('%s:%s->%s:%s', $this->sourceNodeId, $this->sourceSocket, $this->targetNodeId, $this->targetSocket);
	}
}
