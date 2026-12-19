<?php

declare(strict_types=1);

namespace iikiti\CMS\Pipeline\Runtime;

use iikiti\CMS\Pipeline\Contract\InteractiveStepActionInterface;
use iikiti\CMS\Pipeline\Model\PipelineAccessPolicy;
use iikiti\CMS\Pipeline\Model\PipelineExecutionMode;
use iikiti\CMS\Pipeline\Model\PipelineGraph;
use iikiti\CMS\Pipeline\Model\PipelineNodeContext;
use iikiti\CMS\Pipeline\Model\PipelineNodeKind;
use iikiti\CMS\Pipeline\Model\PipelineNodeResult;
use iikiti\CMS\Pipeline\Model\PipelineStepResponse;
use iikiti\CMS\Pipeline\Registry\PipelineActionRegistry;
use iikiti\CMS\Pipeline\Registry\PipelineTriggerRegistry;
use iikiti\CMS\Pipeline\Security\PipelinePayloadRedactor;

final readonly class InteractivePipelineRunner
{
	private const MAX_NON_INTERACTIVE_HOPS = 32;
	private const MAX_STEP_ATTEMPTS = 5;

	public function __construct(
		private PipelineTriggerRegistry $triggerRegistry,
		private PipelineActionRegistry $actionRegistry,
		private PipelineSessionStorage $sessionStorage,
		private PipelinePayloadRedactor $redactor = new PipelinePayloadRedactor(),
	) {
	}

	/**
	 * Starts or resumes an interactive pipeline.
	 *
	 * @param array<string, mixed> $initialPayload
	 */
	public function start(
		string $flowKey,
		int $siteId,
		PipelineGraph $graph,
		string $policyFingerprint,
		array $initialPayload = [],
		bool $allowInternalOnly = false,
		bool $isAuthenticated = false,
	): PipelineStepResponse {
		$authError = $this->verifyAccessPolicy($graph, $allowInternalOnly, $isAuthenticated);
		if (null !== $authError) {
			return $authError;
		}

		$triggerNode = $this->findTriggerNode($graph);
		if (null === $triggerNode) {
			return new PipelineStepResponse(PipelineStepResponse::TYPE_ERROR, errorCode: 'missing_trigger', errorMessage: 'Interactive pipeline has no trigger.');
		}

		$state = [
			'fingerprint' => $policyFingerprint,
			'outputs' => [$triggerNode->id => $initialPayload],
			'completed' => [$triggerNode->id => true],
			'currentNodeId' => null,
			'stepNonce' => null,
			'attempts' => 0,
		];

		return $this->advance($flowKey, $siteId, $graph, $state);
	}

	/**
	 * Submits user input to a suspended interactive step with single-use step-nonce CAS guard.
	 *
	 * @param array<string, mixed> $submission
	 */
	public function submitStep(
		string $flowKey,
		int $siteId,
		PipelineGraph $graph,
		string $policyFingerprint,
		string $stepNonce,
		array $submission,
		bool $allowInternalOnly = false,
		bool $isAuthenticated = false,
	): PipelineStepResponse {
		$authError = $this->verifyAccessPolicy($graph, $allowInternalOnly, $isAuthenticated);
		if (null !== $authError) {
			return $authError;
		}

		$state = $this->sessionStorage->get($flowKey);
		if (null === $state) {
			return new PipelineStepResponse(PipelineStepResponse::TYPE_ERROR, errorCode: 'session_expired', errorMessage: 'Interactive pipeline session not found.');
		}

		if (($state['fingerprint'] ?? null) !== $policyFingerprint) {
			$this->sessionStorage->clear($flowKey);

			return new PipelineStepResponse(PipelineStepResponse::TYPE_ERROR, errorCode: 'policy_changed', errorMessage: 'Pipeline policy changed; please restart.');
		}

		$expectedNonce = is_string($state['stepNonce'] ?? null) ? $state['stepNonce'] : '';
		if ('' === $expectedNonce || !hash_equals($expectedNonce, $stepNonce)) {
			return new PipelineStepResponse(PipelineStepResponse::TYPE_ERROR, errorCode: 'invalid_step_nonce', errorMessage: 'Duplicate or stale step submission rejected.');
		}

		// Consume nonce immediately (CAS guard against concurrent POSTs)
		$state['stepNonce'] = null;
		$this->sessionStorage->set($flowKey, $state);

		$currentNodeId = is_string($state['currentNodeId'] ?? null) ? $state['currentNodeId'] : '';
		$node = $graph->nodesById()[$currentNodeId] ?? null;
		if (null === $node) {
			return new PipelineStepResponse(PipelineStepResponse::TYPE_ERROR, errorCode: 'invalid_node', errorMessage: 'Suspended node no longer exists.');
		}

		$handler = $this->actionRegistry->getHandler($node->key);
		if (!$handler instanceof InteractiveStepActionInterface) {
			return new PipelineStepResponse(PipelineStepResponse::TYPE_ERROR, errorCode: 'not_interactive_step', errorMessage: 'Node does not support interactive submission.');
		}

		$inputs = $this->collectInputs($graph, $node->id, is_array($state['outputs'] ?? null) ? $state['outputs'] : []);
		$ctx = new PipelineNodeContext($siteId, $node->id, $node->key, PipelineExecutionMode::INTERACTIVE, $inputs, $node->config);
		$result = $handler->handleSubmission($ctx, $submission);

		if (PipelineNodeResult::STATUS_THROW_ERROR === $result->status) {
			$attempts = (int) ($state['attempts'] ?? 0) + 1;
			if ($attempts >= self::MAX_STEP_ATTEMPTS) {
				$this->sessionStorage->clear($flowKey);

				return new PipelineStepResponse(
					type: PipelineStepResponse::TYPE_ERROR,
					nodeId: $node->id,
					errorCode: 'too_many_attempts',
					errorMessage: 'Maximum step attempts exceeded; please restart.',
				);
			}
			$freshNonce = bin2hex(random_bytes(16));
			$state['stepNonce'] = $freshNonce;
			$state['attempts'] = $attempts;
			$this->sessionStorage->set($flowKey, $state);

			return new PipelineStepResponse(
				type: PipelineStepResponse::TYPE_ERROR,
				nodeId: $node->id,
				stepNonce: $freshNonce,
				errorCode: $result->errorCode,
				errorMessage: $result->errorMessage,
			);
		}

		if (PipelineNodeResult::STATUS_STOP_SILENTLY === $result->status) {
			$this->sessionStorage->clear($flowKey);

			return new PipelineStepResponse(PipelineStepResponse::TYPE_COMPLETED, nodeId: $node->id, payload: ['stopped_silently' => true]);
		}

		$handler->onStepCommitted($ctx, $result);

		$outputs = $result->outputs;
		if (null !== $result->activeBranches) {
			$outputs['__active_branches'] = $result->activeBranches;
		}
		$state['outputs'][$node->id] = $outputs;
		$state['completed'][$node->id] = true;
		$state['currentNodeId'] = null;
		$state['attempts'] = 0;

		return $this->advance($flowKey, $siteId, $graph, $state);
	}

	/**
	 * Advances through ready nodes in topological frontier order until an interactive
	 * step suspends or all reachable nodes complete.
	 *
	 * @param array<string, mixed> $state
	 */
	private function advance(
		string $flowKey,
		int $siteId,
		PipelineGraph $graph,
		array $state,
	): PipelineStepResponse {
		$nodesById = $graph->nodesById();
		$hops = 0;

		while (true) {
			$nextNodeId = $this->findNextReadyNode($graph, $state);
			if (null === $nextNodeId) {
				break;
			}
			if (++$hops > self::MAX_NON_INTERACTIVE_HOPS) {
				$this->sessionStorage->clear($flowKey);

				return new PipelineStepResponse(
					type: PipelineStepResponse::TYPE_ERROR,
					nodeId: $nextNodeId,
					errorCode: 'max_hops_exceeded',
					errorMessage: 'Interactive pipeline exceeded maximum non-interactive step hops.',
				);
			}

			$node = $nodesById[$nextNodeId];
			$handler = $this->actionRegistry->getHandler($node->key);
			if (null === $handler) {
				return new PipelineStepResponse(PipelineStepResponse::TYPE_ERROR, nodeId: $node->id, errorCode: 'missing_handler', errorMessage: sprintf('No handler registered for "%s".', $node->key));
			}

			$inputs = $this->collectInputs($graph, $node->id, is_array($state['outputs'] ?? null) ? $state['outputs'] : []);
			$ctx = new PipelineNodeContext($siteId, $node->id, $node->key, PipelineExecutionMode::INTERACTIVE, $inputs, $node->config);
			$result = $handler->execute($ctx);

			if (PipelineNodeResult::STATUS_SUSPEND === $result->status) {
				$nonce = bin2hex(random_bytes(16));
				$state['currentNodeId'] = $node->id;
				$state['stepNonce'] = $nonce;
				$this->sessionStorage->set($flowKey, $state);

				return new PipelineStepResponse(
					type: PipelineStepResponse::TYPE_SUSPENDED,
					nodeId: $node->id,
					stepNonce: $nonce,
					payload: null !== $result->stepResponse ? $result->stepResponse->payload : $result->outputs,
				);
			}

			if (PipelineNodeResult::STATUS_THROW_ERROR === $result->status) {
				$this->sessionStorage->clear($flowKey);

				return new PipelineStepResponse(
					type: PipelineStepResponse::TYPE_ERROR,
					nodeId: $node->id,
					errorCode: $result->errorCode,
					errorMessage: $result->errorMessage,
				);
			}

			if (PipelineNodeResult::STATUS_STOP_SILENTLY === $result->status) {
				$this->sessionStorage->clear($flowKey);

				return new PipelineStepResponse(PipelineStepResponse::TYPE_COMPLETED, nodeId: $node->id, payload: ['stopped_silently' => true]);
			}

			$outputs = $result->outputs;
			if (null !== $result->activeBranches) {
				$outputs['__active_branches'] = $result->activeBranches;
			}
			$state['outputs'][$node->id] = $outputs;
			$state['completed'][$node->id] = true;
		}

		$this->sessionStorage->clear($flowKey);

		return new PipelineStepResponse(
			type: PipelineStepResponse::TYPE_COMPLETED,
			payload: $this->redactor->redact(is_array($state['outputs'] ?? null) ? $state['outputs'] : [], ['session', 'proof']),
		);
	}

	/**
	 * Captures a redacted, nonce-free snapshot of an active interactive pipeline session
	 * suitable for persisted save-and-resume storage.
	 *
	 * @return array<string, mixed>|null
	 */
	public function snapshotState(string $flowKey): ?array
	{
		$state = $this->sessionStorage->get($flowKey);
		if (null === $state) {
			return null;
		}

		$rawOutputs = is_array($state['outputs'] ?? null) ? $state['outputs'] : [];
		$redactedOutputs = $this->redactor->redact($rawOutputs, ['session', 'proof', 'secret', 'password', 'token']);

		return [
			'fingerprint' => is_string($state['fingerprint'] ?? null) ? $state['fingerprint'] : '',
			'outputs' => $redactedOutputs,
			'completed' => is_array($state['completed'] ?? null) ? $state['completed'] : [],
			'currentNodeId' => is_string($state['currentNodeId'] ?? null) ? $state['currentNodeId'] : null,
			'attempts' => is_int($state['attempts'] ?? null) ? $state['attempts'] : 0,
		];
	}

	/**
	 * Hydrates a previously persisted snapshot into ephemeral session storage and
	 * re-suspends the current interactive step with a fresh single-use step nonce.
	 *
	 * @param array<string, mixed> $snapshot
	 */
	public function resumeFromSnapshot(
		string $flowKey,
		int $siteId,
		PipelineGraph $graph,
		string $policyFingerprint,
		array $snapshot,
		bool $allowInternalOnly = false,
		bool $isAuthenticated = false,
	): PipelineStepResponse {
		$authError = $this->verifyAccessPolicy($graph, $allowInternalOnly, $isAuthenticated);
		if (null !== $authError) {
			return $authError;
		}

		if (($snapshot['fingerprint'] ?? null) !== $policyFingerprint) {
			return new PipelineStepResponse(
				PipelineStepResponse::TYPE_ERROR,
				errorCode: 'policy_changed',
				errorMessage: 'Pipeline policy changed since this draft was saved; please restart.',
			);
		}

		$currentNodeId = is_string($snapshot['currentNodeId'] ?? null) ? $snapshot['currentNodeId'] : null;
		if (null !== $currentNodeId && !isset($graph->nodesById()[$currentNodeId])) {
			return new PipelineStepResponse(
				PipelineStepResponse::TYPE_ERROR,
				errorCode: 'invalid_node',
				errorMessage: 'Saved step no longer exists in this pipeline.',
			);
		}

		$state = [
			'fingerprint' => $policyFingerprint,
			'outputs' => is_array($snapshot['outputs'] ?? null) ? $snapshot['outputs'] : [],
			'completed' => is_array($snapshot['completed'] ?? null) ? $snapshot['completed'] : [],
			'currentNodeId' => $currentNodeId,
			'stepNonce' => null,
			'attempts' => 0,
		];
		$this->sessionStorage->set($flowKey, $state);

		return $this->advance($flowKey, $siteId, $graph, $state);
	}

	private function verifyAccessPolicy(PipelineGraph $graph, bool $allowInternalOnly, bool $isAuthenticated): ?PipelineStepResponse
	{
		$triggerNode = $this->findTriggerNode($graph);
		if (null === $triggerNode) {
			return new PipelineStepResponse(PipelineStepResponse::TYPE_ERROR, errorCode: 'missing_trigger', errorMessage: 'Interactive pipeline has no trigger.');
		}

		$triggerDesc = $this->triggerRegistry->get($triggerNode->key);
		// Fail closed when trigger descriptor is unknown or inactive
		if (null === $triggerDesc) {
			return new PipelineStepResponse(PipelineStepResponse::TYPE_ERROR, errorCode: 'access_denied', errorMessage: 'Interactive trigger is unavailable.');
		}

		if (PipelineAccessPolicy::INTERNAL_ONLY === $triggerDesc->accessPolicy && !$allowInternalOnly) {
			return new PipelineStepResponse(PipelineStepResponse::TYPE_ERROR, errorCode: 'access_denied', errorMessage: 'This interactive pipeline is internal-only.');
		}
		if (PipelineAccessPolicy::AUTHENTICATED === $triggerDesc->accessPolicy && !$isAuthenticated) {
			return new PipelineStepResponse(PipelineStepResponse::TYPE_ERROR, errorCode: 'authentication_required', errorMessage: 'Authentication required.');
		}

		return null;
	}

	private function findTriggerNode(PipelineGraph $graph): ?\iikiti\CMS\Pipeline\Model\PipelineNode
	{
		foreach ($graph->nodes as $node) {
			if (PipelineNodeKind::TRIGGER === $node->kind) {
				return $node;
			}
		}

		return null;
	}

	/**
	 * Finds the next non-completed node whose upstream dependencies are all completed
	 * (and at least one incoming active edge reaches it).
	 *
	 * @param array<string, mixed> $state
	 */
	private function findNextReadyNode(PipelineGraph $graph, array $state): ?string
	{
		$completed = is_array($state['completed'] ?? null) ? $state['completed'] : [];
		$outputs = is_array($state['outputs'] ?? null) ? $state['outputs'] : [];

		foreach ($graph->nodes as $node) {
			if (PipelineNodeKind::TRIGGER === $node->kind || isset($completed[$node->id])) {
				continue;
			}
			$incoming = $graph->incomingEdges($node->id);
			if ([] === $incoming) {
				continue;
			}
			$allDepsDone = true;
			$anyActive = false;
			foreach ($incoming as $edge) {
				if (!isset($completed[$edge->sourceNodeId])) {
					$allDepsDone = false;
					break;
				}
				$srcOut = is_array($outputs[$edge->sourceNodeId] ?? null) ? $outputs[$edge->sourceNodeId] : [];
				if (isset($srcOut['__active_branches']) && is_array($srcOut['__active_branches'])) {
					if (in_array($edge->sourceSocket, $srcOut['__active_branches'], true)) {
						$anyActive = true;
					}
				} else {
					$anyActive = true;
				}
			}
			if ($allDepsDone && $anyActive) {
				return $node->id;
			}
		}

		return null;
	}

	/**
	 * @param array<string, array<string, mixed>> $outputsByNode
	 *
	 * @return array<string, mixed>
	 */
	private function collectInputs(PipelineGraph $graph, string $nodeId, array $outputsByNode): array
	{
		$inputs = [];
		foreach ($graph->incomingEdges($nodeId) as $edge) {
			$srcOutputs = $outputsByNode[$edge->sourceNodeId] ?? [];
			if (array_key_exists($edge->sourceSocket, $srcOutputs)) {
				$inputs[$edge->targetSocket] = $srcOutputs[$edge->sourceSocket];
			}
		}

		return $inputs;
	}
}
