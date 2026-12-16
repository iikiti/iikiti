<?php

declare(strict_types=1);

namespace iikiti\CMS\Pipeline\Model;

final readonly class PipelineGraph
{
	/**
	 * @param list<PipelineNode>   $nodes
	 * @param list<PipelineEdge>   $edges
	 * @param array<string, mixed> $viewport
	 */
	public function __construct(
		public array $nodes = [],
		public array $edges = [],
		public array $viewport = ['x' => 0.0, 'y' => 0.0, 'zoom' => 1.0],
	) {
	}

	/** @param array<string, mixed> $data */
	public static function fromArray(array $data): self
	{
		$nodes = [];
		if (is_array($data['nodes'] ?? null)) {
			foreach ($data['nodes'] as $nodeData) {
				if (is_array($nodeData)) {
					$nodes[] = PipelineNode::fromArray($nodeData);
				}
			}
		}

		$edges = [];
		if (is_array($data['edges'] ?? null)) {
			foreach ($data['edges'] as $edgeData) {
				if (is_array($edgeData)) {
					$edges[] = PipelineEdge::fromArray($edgeData);
				}
			}
		}

		$viewport = is_array($data['viewport'] ?? null) ? $data['viewport'] : ['x' => 0.0, 'y' => 0.0, 'zoom' => 1.0];

		return new self($nodes, $edges, $viewport);
	}

	/** @return array<string, mixed> */
	public function toArray(): array
	{
		return [
			'nodes' => array_map(static fn (PipelineNode $n): array => $n->toArray(), $this->nodes),
			'edges' => array_map(static fn (PipelineEdge $e): array => $e->toArray(), $this->edges),
			'viewport' => $this->viewport,
		];
	}

	/** @return array<string, PipelineNode> */
	public function nodesById(): array
	{
		$map = [];
		foreach ($this->nodes as $node) {
			$map[$node->id] = $node;
		}

		return $map;
	}

	/** @return list<PipelineEdge> */
	public function incomingEdges(string $nodeId): array
	{
		return array_values(array_filter(
			$this->edges,
			static fn (PipelineEdge $e): bool => $e->targetNodeId === $nodeId,
		));
	}

	/** @return list<PipelineEdge> */
	public function outgoingEdges(string $nodeId): array
	{
		return array_values(array_filter(
			$this->edges,
			static fn (PipelineEdge $e): bool => $e->sourceNodeId === $nodeId,
		));
	}

	public function computeHash(): string
	{
		$json = json_encode($this->toArray(), \JSON_THROW_ON_ERROR);

		return hash('sha256', $json);
	}
}
