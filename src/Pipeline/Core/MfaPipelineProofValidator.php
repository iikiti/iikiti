<?php

declare(strict_types=1);

namespace iikiti\CMS\Pipeline\Core;

use iikiti\CMS\Pipeline\Contract\PipelineGraphValidatorInterface;
use iikiti\CMS\Pipeline\Model\PipelineExecutionMode;
use iikiti\CMS\Pipeline\Model\PipelineGraph;
use iikiti\CMS\Pipeline\Model\PipelineNodeKind;
use iikiti\CMS\Pipeline\Model\PipelineValidationError;

/**
 * Ensures every path from primary login trigger to auth completion in an MFA pipeline
 * passes through a verified MFA proof gate output socket (`out`/`verified`/`passed`)
 * and cannot bypass via failed/denied branches or direct edges.
 */
final class MfaPipelineProofValidator implements PipelineGraphValidatorInterface
{
	public const POLICY_KEY = 'core.mfa_proof_gate';

	/** @var list<string> */
	private const VERIFIED_SOCKETS = ['out', 'verified', 'passed'];

	public function supports(?string $policyKey, PipelineExecutionMode $mode): bool
	{
		return self::POLICY_KEY === $policyKey && PipelineExecutionMode::INTERACTIVE === $mode;
	}

	/**
	 * @return list<PipelineValidationError>
	 */
	public function validate(PipelineGraph $graph, PipelineExecutionMode $mode, ?string $policyKey = null): array
	{
		$errors = [];
		$nodesById = $graph->nodesById();

		$triggerNode = null;
		$proofGateNode = null;

		foreach ($graph->nodes as $node) {
			if (PipelineNodeKind::TRIGGER === $node->kind && 'core.login.authenticated' === $node->key) {
				$triggerNode = $node;
			}
			if ('core.mfa.proof_gate' === $node->key) {
				$proofGateNode = $node;
			}
		}

		if (null === $triggerNode) {
			$errors[] = new PipelineValidationError('mfa_missing_trigger', 'MFA pipeline must contain the primary login trigger.');
		}
		if (null === $proofGateNode) {
			$errors[] = new PipelineValidationError('mfa_missing_proof_gate', 'MFA pipeline must contain a core.mfa.proof_gate node.');
		}

		if (null !== $triggerNode && null !== $proofGateNode) {
			$stack = [[$triggerNode->id, false]];
			$visited = [];
			while ([] !== $stack) {
				[$curId, $seenProof] = array_pop($stack);
				$visitKey = $curId . ':' . ($seenProof ? '1' : '0');
				if (isset($visited[$visitKey])) {
					continue;
				}
				$visited[$visitKey] = true;

				$curNode = $nodesById[$curId] ?? null;
				if (null === $curNode) {
					continue;
				}
				if ('core.auth.complete_session' === $curNode->key && !$seenProof) {
					$errors[] = new PipelineValidationError(
						'mfa_proof_bypass_detected',
						'A path reaches session completion without passing through a verified core.mfa.proof_gate output socket.',
						nodeId: $curNode->id,
					);
					break;
				}
				foreach ($graph->outgoingEdges($curId) as $edge) {
					$nextSeenProof = $seenProof;
					if ('core.mfa.proof_gate' === $curNode->key && in_array($edge->sourceSocket, self::VERIFIED_SOCKETS, true)) {
						$nextSeenProof = true;
					}
					$stack[] = [$edge->targetNodeId, $nextSeenProof];
				}
			}
		}

		return $errors;
	}
}
