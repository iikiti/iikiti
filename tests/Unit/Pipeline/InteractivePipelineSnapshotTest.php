<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Pipeline;

use iikiti\CMS\Pipeline\Contract\InteractiveStepActionInterface;
use iikiti\CMS\Pipeline\Contract\PipelineActionDescriptor;
use iikiti\CMS\Pipeline\Contract\PipelineActionHandlerInterface;
use iikiti\CMS\Pipeline\Contract\PipelineActionProviderInterface;
use iikiti\CMS\Pipeline\Contract\PipelineTriggerDescriptor;
use iikiti\CMS\Pipeline\Contract\PipelineTriggerProviderInterface;
use iikiti\CMS\Pipeline\Model\PipelineAccessPolicy;
use iikiti\CMS\Pipeline\Model\PipelineEdge;
use iikiti\CMS\Pipeline\Model\PipelineExecutionMode;
use iikiti\CMS\Pipeline\Model\PipelineGraph;
use iikiti\CMS\Pipeline\Model\PipelineNode;
use iikiti\CMS\Pipeline\Model\PipelineNodeContext;
use iikiti\CMS\Pipeline\Model\PipelineNodeKind;
use iikiti\CMS\Pipeline\Model\PipelineNodeResult;
use iikiti\CMS\Pipeline\Model\PipelineStepResponse;
use iikiti\CMS\Pipeline\Registry\PipelineActionRegistry;
use iikiti\CMS\Pipeline\Registry\PipelineTriggerRegistry;
use iikiti\CMS\Pipeline\Runtime\InteractivePipelineRunner;
use iikiti\CMS\Pipeline\Runtime\PipelineSessionStorage;
use PHPUnit\Framework\TestCase;

final class InteractivePipelineSnapshotTest extends TestCase
{
	public function testSnapshotStripsNonceAndRedactsSecretsAndResumeIssuesFreshNonce(): void
	{
		$storage = new PipelineSessionStorage();
		$triggerProvider = new class implements PipelineTriggerProviderInterface {
			public function getTriggers(): array
			{
				return [
					new PipelineTriggerDescriptor(
						key: 'forms.interactive_start',
						label: 'Form Start',
						pluginSlug: 'iikiti-forms',
						group: 'Forms',
						executionModes: [PipelineExecutionMode::INTERACTIVE],
						accessPolicy: PipelineAccessPolicy::PUBLIC,
					),
				];
			}
		};

		$stepHandler = new class implements InteractiveStepActionInterface {
			public function execute(PipelineNodeContext $context): PipelineNodeResult
			{
				return PipelineNodeResult::suspend(new PipelineStepResponse(
					type: PipelineStepResponse::TYPE_SUSPENDED,
					nodeId: $context->nodeId,
					payload: ['step' => 'details'],
				));
			}

			public function handleSubmission(PipelineNodeContext $context, array $submission): PipelineNodeResult
			{
				return PipelineNodeResult::continue(['data' => $submission]);
			}

			public function onStepCommitted(PipelineNodeContext $context, PipelineNodeResult $result): void
			{
			}
		};

		$actionProvider = new class($stepHandler) implements PipelineActionProviderInterface {
			public function __construct(private readonly InteractiveStepActionInterface $handler)
			{
			}

			public function getActions(): array
			{
				return [
					new PipelineActionDescriptor(
						key: 'forms.render_page',
						label: 'Render Page',
						kind: PipelineNodeKind::ACTION,
						pluginSlug: 'iikiti-forms',
						group: 'Forms',
						executionModes: [PipelineExecutionMode::INTERACTIVE],
						isInteractiveStep: true,
					),
				];
			}

			public function getHandler(string $actionKey): ?PipelineActionHandlerInterface
			{
				return 'forms.render_page' === $actionKey ? $this->handler : null;
			}
		};

		$runner = new InteractivePipelineRunner(
			new PipelineTriggerRegistry([$triggerProvider]),
			new PipelineActionRegistry([$actionProvider]),
			$storage,
		);

		$graph = new PipelineGraph(
			nodes: [
				new PipelineNode('t1', 'forms.interactive_start', PipelineNodeKind::TRIGGER, 'Start', [], ['x' => 0.0, 'y' => 0.0]),
				new PipelineNode('s1', 'forms.render_page', PipelineNodeKind::ACTION, 'Step 1', [], ['x' => 100.0, 'y' => 0.0]),
			],
			edges: [
				new PipelineEdge('e1', 't1', 'out', 's1', 'in'),
			],
		);

		$start = $runner->start('flow-1', 1, $graph, 'fp-abc', ['name' => 'Alice', 'password' => 'secret123']);
		self::assertSame(PipelineStepResponse::TYPE_SUSPENDED, $start->type);
		self::assertNotNull($start->stepNonce);

		$snapshot = $runner->snapshotState('flow-1');
		self::assertIsArray($snapshot);
		self::assertArrayNotHasKey('stepNonce', $snapshot);
		self::assertSame('fp-abc', $snapshot['fingerprint']);
		self::assertSame('s1', $snapshot['currentNodeId']);
		self::assertSame('[REDACTED]', $snapshot['outputs']['t1']['password']);

		// Drift check must fail closed.
		$drift = $runner->resumeFromSnapshot('flow-2', 1, $graph, 'fp-CHANGED', $snapshot);
		self::assertSame(PipelineStepResponse::TYPE_ERROR, $drift->type);
		self::assertSame('policy_changed', $drift->errorCode);

		// Valid resume issues a brand-new single-use stepNonce.
		$resumed = $runner->resumeFromSnapshot('flow-3', 1, $graph, 'fp-abc', $snapshot);
		self::assertSame(PipelineStepResponse::TYPE_SUSPENDED, $resumed->type);
		self::assertNotNull($resumed->stepNonce);
		self::assertNotSame($start->stepNonce, $resumed->stepNonce);
	}
}
