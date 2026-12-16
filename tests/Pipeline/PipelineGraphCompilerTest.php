<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Pipeline;

use iikiti\CMS\Pipeline\Compiler\PipelineGraphCompiler;
use iikiti\CMS\Pipeline\Compiler\PipelineLockEnforcer;
use iikiti\CMS\Pipeline\Contract\PipelineActionDescriptor;
use iikiti\CMS\Pipeline\Contract\PipelineActionHandlerInterface;
use iikiti\CMS\Pipeline\Contract\PipelineActionProviderInterface;
use iikiti\CMS\Pipeline\Contract\PipelineTriggerDescriptor;
use iikiti\CMS\Pipeline\Contract\PipelineTriggerProviderInterface;
use iikiti\CMS\Pipeline\Model\PipelineEdge;
use iikiti\CMS\Pipeline\Model\PipelineExecutionMode;
use iikiti\CMS\Pipeline\Model\PipelineGraph;
use iikiti\CMS\Pipeline\Model\PipelineLockPolicy;
use iikiti\CMS\Pipeline\Model\PipelineNode;
use iikiti\CMS\Pipeline\Model\PipelineNodeKind;
use iikiti\CMS\Pipeline\Model\PipelineNodeLocks;
use iikiti\CMS\Pipeline\Registry\PipelineActionRegistry;
use iikiti\CMS\Pipeline\Registry\PipelineGraphValidatorRegistry;
use iikiti\CMS\Pipeline\Registry\PipelineTriggerRegistry;
use iikiti\CMS\Pipeline\Socket\CoreSocketTypeProvider;
use iikiti\CMS\Pipeline\Socket\PipelineSocketDefinition;
use iikiti\CMS\Pipeline\Socket\PipelineSocketTypeRegistry;
use iikiti\CMS\Pipeline\Socket\SocketCompatibilityChecker;
use PHPUnit\Framework\TestCase;

final class PipelineGraphCompilerTest extends TestCase
{
	private PipelineGraphCompiler $compiler;

	protected function setUp(): void
	{
		$socketRegistry = new PipelineSocketTypeRegistry([new CoreSocketTypeProvider()]);
		$checker = new SocketCompatibilityChecker($socketRegistry);

		$triggerProvider = new class implements PipelineTriggerProviderInterface {
			public function getTriggers(): array
			{
				return [
					new PipelineTriggerDescriptor(
						key: 'test.trigger',
						label: 'Test Trigger',
						executionModes: [PipelineExecutionMode::ASYNC, PipelineExecutionMode::INTERACTIVE],
						outputSockets: [
							new PipelineSocketDefinition('text', 'Text', 'output', 'core.string', maxConnections: null),
							new PipelineSocketDefinition('items', 'Items', 'output', 'core.list', maxConnections: null),
						],
					),
				];
			}
		};

		$actionProvider = new class implements PipelineActionProviderInterface {
			public function getActions(): array
			{
				return [
					new PipelineActionDescriptor(
						key: 'test.mfa_gate',
						label: 'MFA Gate',
						executionModes: [PipelineExecutionMode::ASYNC, PipelineExecutionMode::INTERACTIVE],
						inputSockets: [
							new PipelineSocketDefinition('proof', 'MFA Proof', 'input', 'core.mfa_proof', rejects: ['core.string']),
						],
						outputSockets: [
							new PipelineSocketDefinition('out', 'Out', 'output', 'core.flow', maxConnections: null),
						],
					),
					new PipelineActionDescriptor(
						key: 'core.flow.split',
						label: 'Split',
						kind: PipelineNodeKind::FLOW_CONTROL,
						executionModes: [PipelineExecutionMode::ASYNC],
						inputSockets: [
							new PipelineSocketDefinition('list', 'List', 'input', 'core.list'),
						],
						outputSockets: [
							new PipelineSocketDefinition('items', 'Items', 'output', 'core.list', maxConnections: null),
						],
					),
					new PipelineActionDescriptor(
						key: 'test.http',
						label: 'HTTP',
						executionModes: [PipelineExecutionMode::ASYNC],
						inputSockets: [
							new PipelineSocketDefinition('in', 'In', 'input', 'core.string'),
						],
						outputSockets: [
							new PipelineSocketDefinition('out', 'Out', 'output', 'core.string', maxConnections: null),
						],
						secretReferenceFields: ['credentialRef'],
					),
				];
			}

			public function getHandler(string $actionKey): ?PipelineActionHandlerInterface
			{
				return null;
			}
		};

		$this->compiler = new PipelineGraphCompiler(
			new PipelineTriggerRegistry([$triggerProvider]),
			new PipelineActionRegistry([$actionProvider]),
			$checker,
			new PipelineLockEnforcer(),
			new PipelineGraphValidatorRegistry(),
		);
	}

	public function testRejectsIncompatibleSocketConnection(): void
	{
		$graph = new PipelineGraph(
			nodes: [
				new PipelineNode('t1', 'test.trigger', PipelineNodeKind::TRIGGER),
				new PipelineNode('a1', 'test.mfa_gate', PipelineNodeKind::ACTION),
			],
			edges: [
				new PipelineEdge('e1', 't1', 'text', 'a1', 'proof'),
			],
		);

		$result = $this->compiler->compile($graph, PipelineExecutionMode::ASYNC);
		self::assertFalse($result->valid);
		self::assertSame('incompatible_sockets', $result->errors[0]->code);
	}

	public function testRejectsCycleInDag(): void
	{
		$graph = new PipelineGraph(
			nodes: [
				new PipelineNode('a1', 'test.http', PipelineNodeKind::ACTION),
				new PipelineNode('a2', 'test.http', PipelineNodeKind::ACTION),
			],
			edges: [
				new PipelineEdge('e1', 'a1', 'out', 'a2', 'in'),
				new PipelineEdge('e2', 'a2', 'out', 'a1', 'in'),
			],
		);

		$result = $this->compiler->compile($graph, PipelineExecutionMode::ASYNC);
		self::assertFalse($result->valid);
		self::assertContains('cycle_detected', array_map(static fn ($e): string => $e->code, $result->errors));
	}

	public function testRejectsNestedSplitters(): void
	{
		$graph = new PipelineGraph(
			nodes: [
				new PipelineNode('t1', 'test.trigger', PipelineNodeKind::TRIGGER),
				new PipelineNode('s1', 'core.flow.split', PipelineNodeKind::FLOW_CONTROL),
				new PipelineNode('s2', 'core.flow.split', PipelineNodeKind::FLOW_CONTROL),
			],
			edges: [
				new PipelineEdge('e1', 't1', 'items', 's1', 'list'),
				new PipelineEdge('e2', 's1', 'items', 's2', 'list'),
			],
		);

		$result = $this->compiler->compile($graph, PipelineExecutionMode::ASYNC);
		self::assertFalse($result->valid);
		self::assertContains('nested_split_prohibited', array_map(static fn ($e): string => $e->code, $result->errors));
	}

	public function testRejectsPlaintextSecretInSecretReferenceField(): void
	{
		$graph = new PipelineGraph(
			nodes: [
				new PipelineNode('a1', 'test.http', PipelineNodeKind::ACTION, config: ['credentialRef' => 'sk_live_plaintext_secret']),
			],
		);

		$result = $this->compiler->compile($graph, PipelineExecutionMode::ASYNC);
		self::assertFalse($result->valid);
		self::assertSame('plaintext_secret_prohibited', $result->errors[0]->code);
	}

	public function testEnforcesNodeAndEdgeLocks(): void
	{
		$baseline = new PipelineGraph(
			nodes: [
				new PipelineNode('t1', 'test.trigger', PipelineNodeKind::TRIGGER, locks: new PipelineNodeLocks(lockedDelete: true)),
				new PipelineNode('a1', 'test.http', PipelineNodeKind::ACTION, config: ['url' => 'https://a.example'], locks: new PipelineNodeLocks(lockedEdit: true)),
			],
			edges: [
				new PipelineEdge('e1', 't1', 'text', 'a1', 'in', locked: true),
			],
		);

		$mutated = new PipelineGraph(
			nodes: [
				new PipelineNode('a1', 'test.http', PipelineNodeKind::ACTION, config: ['url' => 'https://b.example']),
			],
			edges: [],
		);

		$result = $this->compiler->compile($mutated, PipelineExecutionMode::ASYNC, $baseline, new PipelineLockPolicy(editable: true));
		self::assertFalse($result->valid);
		$codes = array_map(static fn ($e): string => $e->code, $result->errors);
		self::assertContains('node_locked_delete', $codes);
		self::assertContains('node_locked_edit', $codes);
		self::assertContains('edge_locked', $codes);
	}
}
