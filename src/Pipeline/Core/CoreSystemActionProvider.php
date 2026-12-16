<?php

declare(strict_types=1);

namespace iikiti\CMS\Pipeline\Core;

use iikiti\CMS\Pipeline\Contract\PipelineActionDescriptor;
use iikiti\CMS\Pipeline\Contract\PipelineActionHandlerInterface;
use iikiti\CMS\Pipeline\Contract\PipelineActionProviderInterface;
use iikiti\CMS\Pipeline\Event\PipelineActionDispatchedEvent;
use iikiti\CMS\Pipeline\Model\PipelineExecutionMode;
use iikiti\CMS\Pipeline\Model\PipelineNodeContext;
use iikiti\CMS\Pipeline\Model\PipelineNodeKind;
use iikiti\CMS\Pipeline\Model\PipelineNodeResult;
use iikiti\CMS\Pipeline\Socket\PipelineSocketDefinition;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

final readonly class CoreSystemActionProvider implements PipelineActionProviderInterface
{
	public function __construct(
		private ?EventDispatcherInterface $eventDispatcher = null,
	) {
	}

	/**
	 * @return list<PipelineActionDescriptor>
	 */
	public function getActions(): array
	{
		return [
			new PipelineActionDescriptor(
				key: 'core.mfa.proof_gate',
				label: 'MFA Proof Gate',
				kind: PipelineNodeKind::CONDITION,
				group: 'Authentication',
				description: 'Verifies required MFA proof sockets before allowing session completion.',
				executionModes: [PipelineExecutionMode::INTERACTIVE],
				inputSockets: [
					new PipelineSocketDefinition('session', 'Auth Session', 'input', 'core.auth_session', required: true, sensitive: true),
					new PipelineSocketDefinition('proof', 'MFA Proof', 'input', 'core.mfa_proof', rejects: ['core.string', 'core.any'], maxConnections: null, sensitive: true),
				],
				outputSockets: [
					new PipelineSocketDefinition('out', 'Verified', 'output', 'core.flow', maxConnections: null),
				],
			),
			new PipelineActionDescriptor(
				key: 'core.auth.complete_session',
				label: 'Complete Auth Session',
				kind: PipelineNodeKind::ACTION,
				group: 'Authentication',
				description: 'Marks the authenticated session complete and records RFC 8176 proofs.',
				executionModes: [PipelineExecutionMode::INTERACTIVE],
				inputSockets: [
					new PipelineSocketDefinition('in', 'Verified Flow', 'input', 'core.flow', required: true),
				],
				outputSockets: [
					new PipelineSocketDefinition('completed', 'Completed', 'output', 'core.boolean', maxConnections: null),
				],
			),
			new PipelineActionDescriptor(
				key: 'core.auth.redirect_target',
				label: 'Redirect to Target Path',
				kind: PipelineNodeKind::ACTION,
				group: 'Authentication',
				executionModes: [PipelineExecutionMode::INTERACTIVE],
				inputSockets: [
					new PipelineSocketDefinition('in', 'Flow', 'input', 'core.flow'),
				],
				outputSockets: [],
			),
			new PipelineActionDescriptor(
				key: 'core.user.revoke_sessions',
				label: 'Revoke User Sessions',
				kind: PipelineNodeKind::ACTION,
				group: 'Users',
				executionModes: [PipelineExecutionMode::ASYNC],
				inputSockets: [
					new PipelineSocketDefinition('user', 'User', 'input', 'core.user'),
				],
				outputSockets: [
					new PipelineSocketDefinition('revoked', 'Revoked', 'output', 'core.boolean', maxConnections: null),
				],
			),
			new PipelineActionDescriptor(
				key: 'core.workflow.apply_transition',
				label: 'Apply Workflow Transition',
				kind: PipelineNodeKind::ACTION,
				group: 'Editorial & Workflows',
				description: 'Bridges a Pipeline into src/Workflow/ by applying a named transition to a WorkflowInstance.',
				executionModes: [PipelineExecutionMode::ASYNC],
				inputSockets: [
					new PipelineSocketDefinition('record', 'Transition Payload', 'input', 'core.record'),
				],
				outputSockets: [
					new PipelineSocketDefinition('applied', 'Applied', 'output', 'core.boolean', maxConnections: null),
				],
			),
			new PipelineActionDescriptor(
				key: 'core.workflow.start_instance',
				label: 'Start Workflow Instance',
				kind: PipelineNodeKind::ACTION,
				group: 'Editorial & Workflows',
				description: 'Starts a stateful WorkflowInstance from a Pipeline.',
				executionModes: [PipelineExecutionMode::ASYNC],
				inputSockets: [
					new PipelineSocketDefinition('record', 'Context', 'input', 'core.record'),
				],
				outputSockets: [
					new PipelineSocketDefinition('instanceId', 'Instance ID', 'output', 'core.number', maxConnections: null),
				],
			),
			new PipelineActionDescriptor(
				key: 'core.asset.trigger_processing',
				label: 'Trigger Digital Asset Processing',
				kind: PipelineNodeKind::ACTION,
				group: 'Digital Assets',
				executionModes: [PipelineExecutionMode::ASYNC],
				inputSockets: [
					new PipelineSocketDefinition('asset', 'Digital Asset', 'input', 'core.digital_asset'),
				],
				outputSockets: [
					new PipelineSocketDefinition('queued', 'Queued', 'output', 'core.boolean', maxConnections: null),
				],
			),
		];
	}

	public function getHandler(string $actionKey): ?PipelineActionHandlerInterface
	{
		return match ($actionKey) {
			'core.mfa.proof_gate' => new class implements PipelineActionHandlerInterface {
				public function execute(PipelineNodeContext $context): PipelineNodeResult
				{
					$proof = $context->inputs['proof'] ?? null;
					if (null === $proof || false === $proof || '' === $proof || [] === $proof) {
						return PipelineNodeResult::throwError('mfa_proof_missing', 'Required MFA proof is missing.');
					}

					return PipelineNodeResult::continue(['out' => true]);
				}
			},
			'core.auth.complete_session',
			'core.auth.redirect_target',
			'core.user.revoke_sessions',
			'core.workflow.apply_transition',
			'core.workflow.start_instance',
			'core.asset.trigger_processing' => new class($this->eventDispatcher) implements PipelineActionHandlerInterface {
				public function __construct(private readonly ?EventDispatcherInterface $dispatcher)
				{
				}

				public function execute(PipelineNodeContext $context): PipelineNodeResult
				{
					if (null !== $this->dispatcher) {
						$event = new PipelineActionDispatchedEvent($context);
						$this->dispatcher->dispatch($event, 'iikiti.pipeline.action.'.$context->nodeKey);
						if ($event->isHandled() && null !== $event->getResult()) {
							return $event->getResult();
						}
					}

					return PipelineNodeResult::throwError(
						'action_handler_not_bound',
						sprintf('No runtime listener handled core system action "%s".', $context->nodeKey),
					);
				}
			},
			default => null,
		};
	}
}
