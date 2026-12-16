<?php

declare(strict_types=1);

namespace iikiti\CMS\Pipeline\Compiler;

use iikiti\CMS\Pipeline\Model\PipelineCompilationResult;
use iikiti\CMS\Pipeline\Model\PipelineExecutionMode;
use iikiti\CMS\Pipeline\Model\PipelineGraph;
use iikiti\CMS\Pipeline\Model\PipelineLockPolicy;
use iikiti\CMS\Pipeline\Model\PipelineNode;
use iikiti\CMS\Pipeline\Model\PipelineNodeKind;
use iikiti\CMS\Pipeline\Model\PipelineValidationError;
use iikiti\CMS\Pipeline\Registry\PipelineActionRegistry;
use iikiti\CMS\Pipeline\Registry\PipelineGraphValidatorRegistry;
use iikiti\CMS\Pipeline\Registry\PipelineTriggerRegistry;
use iikiti\CMS\Pipeline\Socket\SocketCompatibilityChecker;

final readonly class PipelineGraphCompiler
{
	public const MAX_NODES = 100;
	public const MAX_EDGES = 250;
	public const MAX_JSON_BYTES = 262144; // 256 KiB

	public function __construct(
		private PipelineTriggerRegistry $triggerRegistry,
		private PipelineActionRegistry $actionRegistry,
		private SocketCompatibilityChecker $socketCompatibilityChecker,
		private PipelineLockEnforcer $lockEnforcer,
		private PipelineGraphValidatorRegistry $validatorRegistry,
	) {
	}

	public function compile(
		PipelineGraph $graph,
		PipelineExecutionMode $mode,
		?PipelineGraph $baseline = null,
		PipelineLockPolicy $lockPolicy = new PipelineLockPolicy(),
		?string $policyKey = null,
	): PipelineCompilationResult {
		$errors = [];
		$encoded = json_encode($graph->toArray(), \JSON_THROW_ON_ERROR);
		$graphHash = hash('sha256', $encoded);

		if (strlen($encoded) > self::MAX_JSON_BYTES) {
			$errors[] = new PipelineValidationError('graph_too_large', 'Pipeline graph exceeds the 256 KiB size limit.');
		}
		if (count($graph->nodes) > self::MAX_NODES) {
			$errors[] = new PipelineValidationError('too_many_nodes', sprintf('Pipeline exceeds maximum of %d nodes.', self::MAX_NODES));
		}
		if (count($graph->edges) > self::MAX_EDGES) {
			$errors[] = new PipelineValidationError('too_many_edges', sprintf('Pipeline exceeds maximum of %d edges.', self::MAX_EDGES));
		}

		$nodesById = [];
		$triggerKeys = [];
		$actionKeys = [];
		$triggerCount = 0;

		foreach ($graph->nodes as $node) {
			if ('' === $node->id) {
				$errors[] = new PipelineValidationError('empty_node_id', 'Every node must have a non-empty id.');
				continue;
			}
			if (isset($nodesById[$node->id])) {
				$errors[] = new PipelineValidationError('duplicate_node_id', sprintf('Duplicate node id "%s".', $node->id), nodeId: $node->id);
				continue;
			}
			$nodesById[$node->id] = $node;

			if (PipelineNodeKind::TRIGGER === $node->kind) {
				++$triggerCount;
				$trigger = $this->triggerRegistry->get($node->key, checkActive: true);
				if (null === $trigger) {
					$errors[] = new PipelineValidationError('unknown_trigger', sprintf('Unknown or inactive trigger "%s".', $node->key), nodeId: $node->id);
					continue;
				}
				if (!$trigger->supportsMode($mode)) {
					$errors[] = new PipelineValidationError(
						'incompatible_execution_mode',
						sprintf('Trigger "%s" does not support "%s" execution mode.', $node->key, $mode->value),
						nodeId: $node->id,
					);
				}
				$triggerKeys[] = $node->key;
			} else {
				$action = $this->actionRegistry->get($node->key, checkActive: true);
				if (null === $action) {
					$errors[] = new PipelineValidationError('unknown_action', sprintf('Unknown or inactive action "%s".', $node->key), nodeId: $node->id);
					continue;
				}
				if (!$action->supportsMode($mode)) {
					$errors[] = new PipelineValidationError(
						'incompatible_execution_mode',
						sprintf('Node "%s" (%s) does not support "%s" execution mode.', $node->id, $node->key, $mode->value),
						nodeId: $node->id,
					);
				}
				if (PipelineExecutionMode::ASYNC === $mode && $action->isInteractiveStep) {
					$errors[] = new PipelineValidationError(
						'interactive_step_in_async',
						sprintf('Interactive step "%s" cannot be placed in an async pipeline.', $node->key),
						nodeId: $node->id,
					);
				}
				foreach ($action->secretReferenceFields as $secretField) {
					$val = $node->config[$secretField] ?? null;
					if (null !== $val && '' !== $val && (!is_string($val) || !$this->isValidSecretReference($val))) {
						$errors[] = new PipelineValidationError(
							'plaintext_secret_prohibited',
							sprintf('Field "%s" on node "%s" must reference an encrypted credential/connected-account ID (e.g., "cred:<id>" or "account:<id>"), never a raw secret.', $secretField, $node->id),
							nodeId: $node->id,
						);
					}
				}
				$actionKeys[] = $node->key;
			}
		}

		if (PipelineExecutionMode::INTERACTIVE === $mode && $triggerCount > 1) {
			$errors[] = new PipelineValidationError('multiple_interactive_triggers', 'Interactive pipelines may have at most one trigger node.');
		}

		// Validate edges & socket compatibility + connection cardinality
		$incomingCountBySocket = [];
		foreach ($graph->edges as $edge) {
			$sourceNode = $nodesById[$edge->sourceNodeId] ?? null;
			$targetNode = $nodesById[$edge->targetNodeId] ?? null;

			if (null === $sourceNode || null === $targetNode) {
				$errors[] = new PipelineValidationError(
					'dangling_edge',
					sprintf('Edge "%s" references a non-existent node.', $edge->id),
					edgeId: $edge->id,
				);
				continue;
			}

			if ($edge->sourceNodeId === $edge->targetNodeId) {
				$errors[] = new PipelineValidationError(
					'self_loop',
					sprintf('Node "%s" cannot connect to itself.', $edge->sourceNodeId),
					nodeId: $edge->sourceNodeId,
					edgeId: $edge->id,
				);
				continue;
			}

			$sourceSocket = $this->resolveOutputSocket($sourceNode, $edge->sourceSocket);
			$targetSocket = $this->resolveInputSocket($targetNode, $edge->targetSocket);

			if (null === $sourceSocket) {
				$errors[] = new PipelineValidationError(
					'unknown_source_socket',
					sprintf('Unknown output socket "%s" on node "%s".', $edge->sourceSocket, $sourceNode->id),
					nodeId: $sourceNode->id,
					edgeId: $edge->id,
					socketName: $edge->sourceSocket,
				);
				continue;
			}

			if (null === $targetSocket) {
				$errors[] = new PipelineValidationError(
					'unknown_target_socket',
					sprintf('Unknown input socket "%s" on node "%s".', $edge->targetSocket, $targetNode->id),
					nodeId: $targetNode->id,
					edgeId: $edge->id,
					socketName: $edge->targetSocket,
				);
				continue;
			}

			$compatError = $this->socketCompatibilityChecker->check($sourceSocket, $targetSocket);
			if (null !== $compatError) {
				$errors[] = new PipelineValidationError(
					'incompatible_sockets',
					$compatError,
					nodeId: $targetNode->id,
					edgeId: $edge->id,
					socketName: $targetSocket->name,
				);
			}

			$socketKey = $targetNode->id . ':' . $targetSocket->name;
			$incomingCountBySocket[$socketKey] = ($incomingCountBySocket[$socketKey] ?? 0) + 1;
			if (null !== $targetSocket->maxConnections && $incomingCountBySocket[$socketKey] > $targetSocket->maxConnections) {
				$errors[] = new PipelineValidationError(
					'max_connections_exceeded',
					sprintf('Input socket "%s" on node "%s" allows at most %d connection(s).', $targetSocket->name, $targetNode->id, $targetSocket->maxConnections),
					nodeId: $targetNode->id,
					edgeId: $edge->id,
					socketName: $targetSocket->name,
				);
			}
		}

		// Kahn's topological sort for DAG acyclicity
		$topologicalOrder = $this->topologicalSort($nodesById, $graph->edges);
		if (null === $topologicalOrder) {
			$errors[] = new PipelineValidationError('cycle_detected', 'Pipeline graph contains a cycle; DAGs must be acyclic.');
			$topologicalOrder = [];
		} else {
			// Disallow nested core.flow.split scopes (prevent maxItems * maxItems DoS)
			$errors = [...$errors, ...$this->validateNoNestedSplits($nodesById, $graph, $topologicalOrder)];
		}

		// Lock enforcement
		$errors = [...$errors, ...$this->lockEnforcer->validate($graph, $baseline, $lockPolicy)];

		// Domain-specific graph validators
		$errors = [...$errors, ...$this->validatorRegistry->validate($graph, $mode, $policyKey)];

		return new PipelineCompilationResult(
			valid: [] === $errors,
			graph: $graph,
			graphHash: $graphHash,
			topologicalOrder: $topologicalOrder,
			triggerKeys: array_values(array_unique($triggerKeys)),
			actionKeys: array_values(array_unique($actionKeys)),
			errors: $errors,
		);
	}

	private function resolveOutputSocket(PipelineNode $node, string $socketName): ?\iikiti\CMS\Pipeline\Socket\PipelineSocketDefinition
	{
		if (PipelineNodeKind::TRIGGER === $node->kind) {
			return $this->triggerRegistry->get($node->key)?->getOutputSocket($socketName);
		}

		$socket = $this->actionRegistry->get($node->key)?->getOutputSocket($socketName);
		if (null !== $socket) {
			return $socket;
		}

		// Support dynamic case branch sockets on core.condition.switch
		if ('core.condition.switch' === $node->key && is_array($node->config['cases'] ?? null) && array_key_exists($socketName, $node->config['cases'])) {
			return new \iikiti\CMS\Pipeline\Socket\PipelineSocketDefinition($socketName, $socketName, 'output', 'core.flow', maxConnections: null);
		}

		return null;
	}

	private function resolveInputSocket(PipelineNode $node, string $socketName): ?\iikiti\CMS\Pipeline\Socket\PipelineSocketDefinition
	{
		if (PipelineNodeKind::TRIGGER === $node->kind) {
			return null;
		}

		return $this->actionRegistry->get($node->key)?->getInputSocket($socketName);
	}

	/**
	 * @param array<string, PipelineNode>                         $nodesById
	 * @param list<\iikiti\CMS\Pipeline\Model\PipelineEdge>       $edges
	 *
	 * @return list<string>|null Null if cycle detected
	 */
	private function topologicalSort(array $nodesById, array $edges): ?array
	{
		$inDegree = [];
		$adj = [];
		foreach ($nodesById as $id => $_node) {
			$inDegree[$id] = 0;
			$adj[$id] = [];
		}

		foreach ($edges as $edge) {
			if (!isset($nodesById[$edge->sourceNodeId], $nodesById[$edge->targetNodeId])) {
				continue;
			}
			$adj[$edge->sourceNodeId][] = $edge->targetNodeId;
			++$inDegree[$edge->targetNodeId];
		}

		$queue = [];
		foreach ($inDegree as $id => $deg) {
			if (0 === $deg) {
				$queue[] = $id;
			}
		}

		$order = [];
		while ([] !== $queue) {
			$current = array_shift($queue);
			$order[] = $current;
			foreach ($adj[$current] as $next) {
				--$inDegree[$next];
				if (0 === $inDegree[$next]) {
					$queue[] = $next;
				}
			}
		}

		return count($order) === count($nodesById) ? $order : null;
	}

	/**
	 * @param array<string, PipelineNode> $nodesById
	 * @param list<string>                $topologicalOrder
	 *
	 * @return list<PipelineValidationError>
	 */
	private function validateNoNestedSplits(array $nodesById, PipelineGraph $graph, array $topologicalOrder): array
	{
		$errors = [];
		$splitDepth = [];

		foreach ($topologicalOrder as $nodeId) {
			$node = $nodesById[$nodeId];
			$maxIncomingDepth = 0;
			foreach ($graph->incomingEdges($nodeId) as $edge) {
				$srcDepth = $splitDepth[$edge->sourceNodeId] ?? 0;
				if ($srcDepth > $maxIncomingDepth) {
					$maxIncomingDepth = $srcDepth;
				}
			}

			if ('core.flow.split' === $node->key) {
				if ($maxIncomingDepth >= 1) {
					$errors[] = new PipelineValidationError(
						'nested_split_prohibited',
						sprintf('Nested splitter node "%s" is prohibited to prevent multiplicative fan-out.', $nodeId),
						nodeId: $nodeId,
					);
				}
				$splitDepth[$nodeId] = $maxIncomingDepth + 1;
			} elseif ('core.flow.combine' === $node->key) {
				$splitDepth[$nodeId] = max(0, $maxIncomingDepth - 1);
			} else {
				$splitDepth[$nodeId] = $maxIncomingDepth;
			}
		}

		return $errors;
	}

	private function isValidSecretReference(string $value): bool
	{
		return 1 === preg_match('/^(cred|account|secret):[a-zA-Z0-9_.-]{1,120}$/', $value);
	}
}
