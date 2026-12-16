<?php

declare(strict_types=1);

namespace iikiti\CMS\Pipeline\Compiler;

use iikiti\CMS\Pipeline\Model\PipelineGraph;
use iikiti\CMS\Pipeline\Model\PipelineLockPolicy;
use iikiti\CMS\Pipeline\Model\PipelineValidationError;

final class PipelineLockEnforcer
{
	/**
	 * Validates that an incoming graph respects the pipeline's lock policy and
	 * monotonically preserves all node/edge locks from the authoritative baseline graph.
	 *
	 * @return list<PipelineValidationError>
	 */
	public function validate(
		PipelineGraph $incoming,
		?PipelineGraph $baseline,
		PipelineLockPolicy $policy,
	): array {
		$errors = [];

		if (!$policy->editable) {
			if (null === $baseline || $incoming->computeHash() !== $baseline->computeHash()) {
				$errors[] = new PipelineValidationError(
					'pipeline_not_editable',
					'This pipeline is locked and cannot be edited.',
				);
			}

			return $errors;
		}

		if (null === $baseline) {
			return $errors;
		}

		$incomingNodes = $incoming->nodesById();
		$incomingEdgeSignatures = [];
		foreach ($incoming->edges as $edge) {
			$incomingEdgeSignatures[$edge->signature()] = $edge;
		}
		$baselineEdgeSignatures = [];
		foreach ($baseline->edges as $edge) {
			$baselineEdgeSignatures[$edge->signature()] = $edge;
		}

		foreach ($baseline->nodes as $baseNode) {
			$incNode = $incomingNodes[$baseNode->id] ?? null;

			if ($baseNode->locks->lockedDelete && null === $incNode) {
				$errors[] = new PipelineValidationError(
					'node_locked_delete',
					sprintf('Node "%s" is locked and cannot be deleted.', $baseNode->id),
					nodeId: $baseNode->id,
				);
				continue;
			}

			if (null === $incNode) {
				continue;
			}

			// Monotonic lock flag preservation (prevents 2-step lock-stripping bypass)
			if (
				($baseNode->locks->lockedDelete && !$incNode->locks->lockedDelete)
				|| ($baseNode->locks->lockedEdit && !$incNode->locks->lockedEdit)
				|| ($baseNode->locks->lockedConnections && !$incNode->locks->lockedConnections)
				|| ($baseNode->locks->lockedPosition && !$incNode->locks->lockedPosition)
			) {
				$errors[] = new PipelineValidationError(
					'node_lock_downgrade',
					sprintf('Lock flags on node "%s" cannot be weakened or removed.', $baseNode->id),
					nodeId: $baseNode->id,
				);
			}

			if ($baseNode->locks->lockedEdit) {
				$baseCfg = json_encode($baseNode->config, \JSON_THROW_ON_ERROR);
				$incCfg = json_encode($incNode->config, \JSON_THROW_ON_ERROR);
				if ($baseCfg !== $incCfg || $baseNode->key !== $incNode->key || $baseNode->kind !== $incNode->kind) {
					$errors[] = new PipelineValidationError(
						'node_locked_edit',
						sprintf('Node "%s" is locked and its configuration cannot be modified.', $baseNode->id),
						nodeId: $baseNode->id,
					);
				}
			}

			if ($baseNode->locks->lockedConnections) {
				foreach ($baseline->edges as $baseEdge) {
					if ($baseEdge->sourceNodeId === $baseNode->id || $baseEdge->targetNodeId === $baseNode->id) {
						if (!isset($incomingEdgeSignatures[$baseEdge->signature()])) {
							$errors[] = new PipelineValidationError(
								'node_locked_connections',
								sprintf('Connections on locked node "%s" cannot be removed or rewired.', $baseNode->id),
								nodeId: $baseNode->id,
								edgeId: $baseEdge->id,
							);
						}
					}
				}
				// Also reject newly added bypass edges touching a lockedConnections node
				foreach ($incoming->edges as $incEdge) {
					if ($incEdge->sourceNodeId === $baseNode->id || $incEdge->targetNodeId === $baseNode->id) {
						if (!isset($baselineEdgeSignatures[$incEdge->signature()])) {
							$errors[] = new PipelineValidationError(
								'node_locked_connections',
								sprintf('New bypass connections cannot be added to locked node "%s".', $baseNode->id),
								nodeId: $baseNode->id,
								edgeId: $incEdge->id,
							);
						}
					}
				}
			}
		}

		foreach ($baseline->edges as $baseEdge) {
			if (!$baseEdge->locked) {
				continue;
			}
			$incEdge = $incomingEdgeSignatures[$baseEdge->signature()] ?? null;
			if (null === $incEdge) {
				$errors[] = new PipelineValidationError(
					'edge_locked',
					sprintf('Locked edge "%s" (%s) cannot be disconnected.', $baseEdge->id, $baseEdge->signature()),
					edgeId: $baseEdge->id,
				);
			} elseif (!$incEdge->locked) {
				$errors[] = new PipelineValidationError(
					'edge_lock_downgrade',
					sprintf('Lock flag on edge "%s" (%s) cannot be removed.', $baseEdge->id, $baseEdge->signature()),
					edgeId: $baseEdge->id,
				);
			}
		}

		return $errors;
	}
}
