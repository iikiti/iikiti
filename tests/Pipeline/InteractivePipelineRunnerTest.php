<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Pipeline;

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

final class InteractivePipelineRunnerTest extends TestCase
{
	public function testEnforcesInternalOnlyAccessPolicyAndStepNonceCas(): void
	{
		$committedCount = 0;

		$stepHandler = new class($committedCount) implements InteractiveStepActionInterface {
			public function __construct(public int &$committedCount)
			{
			}

			public function execute(PipelineNodeContext $context): PipelineNodeResult
			{
				return PipelineNodeResult::suspend(new PipelineStepResponse(PipelineStepResponse::TYPE_SUSPENDED, payload: ['prompt' => 'enter_code']));
			}

			public function handleSubmission(PipelineNodeContext $context, array $submission): PipelineNodeResult
			{
				if (($submission['code'] ?? '') !== '123456') {
					return PipelineNodeResult::throwError('invalid_code', 'Invalid code.');
				}

				return PipelineNodeResult::continue(['verified' => true]);
			}

			public function onStepCommitted(PipelineNodeContext $context, PipelineNodeResult $result): void
			{
				++$this->committedCount;
			}
		};

		$triggerProvider = new class implements PipelineTriggerProviderInterface {
			public function getTriggers(): array
			{
				return [
					new PipelineTriggerDescriptor(
						key: 'mfa.start',
						label: 'MFA Start',
						executionModes: [PipelineExecutionMode::INTERACTIVE],
						accessPolicy: PipelineAccessPolicy::INTERNAL_ONLY,
					),
				];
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
						key: 'mfa.step',
						label: 'MFA Step',
						executionModes: [PipelineExecutionMode::INTERACTIVE],
						isInteractiveStep: true,
					),
				];
			}

			public function getHandler(string $actionKey): ?PipelineActionHandlerInterface
			{
				return 'mfa.step' === $actionKey ? $this->handler : null;
			}
		};

		$graph = new PipelineGraph(
			nodes: [
				new PipelineNode('t1', 'mfa.start', PipelineNodeKind::TRIGGER),
				new PipelineNode('s1', 'mfa.step', PipelineNodeKind::ACTION),
			],
			edges: [
				new PipelineEdge('e1', 't1', 'out', 's1', 'in'),
			],
		);

		$runner = new InteractivePipelineRunner(
			new PipelineTriggerRegistry([$triggerProvider]),
			new PipelineActionRegistry([$actionProvider]),
			new PipelineSessionStorage(),
		);

		// Direct public call to internal_only fails closed
		$denied = $runner->start('mfa_flow', 1, $graph, 'fp1', allowInternalOnly: false);
		self::assertSame(PipelineStepResponse::TYPE_ERROR, $denied->type);
		self::assertSame('access_denied', $denied->errorCode);

		// Facade call succeeds and suspends with a single-use nonce
		$suspended = $runner->start('mfa_flow', 1, $graph, 'fp1', allowInternalOnly: true);
		self::assertSame(PipelineStepResponse::TYPE_SUSPENDED, $suspended->type);
		self::assertNotNull($suspended->stepNonce);

		// Fingerprint mismatch invalidates session
		$mismatch = $runner->submitStep('mfa_flow', 1, $graph, 'fp2', $suspended->stepNonce, ['code' => '123456'], allowInternalOnly: true);
		self::assertSame('policy_changed', $mismatch->errorCode);

		// Restart and submit valid code
		$suspended2 = $runner->start('mfa_flow', 1, $graph, 'fp1', allowInternalOnly: true);
		self::assertNotNull($suspended2->stepNonce);
		$completed = $runner->submitStep('mfa_flow', 1, $graph, 'fp1', $suspended2->stepNonce, ['code' => '123456'], allowInternalOnly: true);
		self::assertSame(PipelineStepResponse::TYPE_COMPLETED, $completed->type);
		self::assertSame(1, $committedCount);

		// Replaying same nonce is rejected
		$replay = $runner->submitStep('mfa_flow', 1, $graph, 'fp1', $suspended2->stepNonce, ['code' => '123456'], allowInternalOnly: true);
		self::assertSame(PipelineStepResponse::TYPE_ERROR, $replay->type);
	}
}
