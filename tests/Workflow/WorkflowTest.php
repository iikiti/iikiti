<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Workflow;

use iikiti\CMS\Tests\Fixtures\StubWorkflowStep;
use iikiti\CMS\Workflow\Graph\WorkflowGraph;
use iikiti\CMS\Workflow\Graph\WorkflowGraphTransition;
use iikiti\CMS\Workflow\Workflow;
use iikiti\CMS\Workflow\WorkflowStepInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;

final class WorkflowTest extends TestCase
{
	public function testNextStepAdvancesAndCompletes(): void
	{
		$workflow = $this->createWorkflow([new StubWorkflowStep('a'), new StubWorkflowStep('b')]);

		self::assertSame('a', $workflow->getCurrentStep()?->getId());
		self::assertFalse($workflow->isComplete());

		$workflow->nextStep();

		self::assertSame('b', $workflow->getCurrentStep()?->getId());
		self::assertFalse($workflow->isComplete());

		$workflow->nextStep();

		self::assertNull($workflow->getCurrentStep());
		self::assertTrue($workflow->isComplete());
		self::assertSame(2, $workflow->getCurrentStepIndex());
	}

	public function testPreviousStepMovesBack(): void
	{
		$workflow = $this->createWorkflow([new StubWorkflowStep('a'), new StubWorkflowStep('b')]);

		$workflow->nextStep();
		$workflow->previousStep();

		self::assertSame('a', $workflow->getCurrentStep()?->getId());
	}

	public function testGoToStepCannotSkipDisabledTransitions(): void
	{
		$workflow = $this->createWorkflow([
			new StubWorkflowStep('a'),
			new StubWorkflowStep('b'),
			new StubWorkflowStep('c'),
		]);

		$workflow->goToStep('c');

		self::assertSame('a', $workflow->getCurrentStep()?->getId());
		self::assertSame(0, $workflow->getCurrentStepIndex());

		$workflow->goToStep('b');

		self::assertSame('a', $workflow->getCurrentStep()?->getId());
		$workflow->nextStep();
		$workflow->goToStep('a');

		self::assertSame('a', $workflow->getCurrentStep()?->getId());
		self::assertSame(0, $workflow->getCurrentStepIndex());
	}

	public function testBranchSubmissionRequiresAnExplicitEnabledTransition(): void
	{
		$graph = new WorkflowGraph(
			['choice', 'left', 'right', 'complete'],
			[
				new WorkflowGraphTransition('choose_left', ['choice'], ['left']),
				new WorkflowGraphTransition('choose_right', ['choice'], ['right']),
				new WorkflowGraphTransition('finish_left', ['left'], ['complete']),
				new WorkflowGraphTransition('finish_right', ['right'], ['complete']),
			],
			['choice'],
			['complete'],
		);
		$workflow = new Workflow(
			'branching',
			new EventDispatcher(),
			[
				new StubWorkflowStep('choice', true, ['answer' => 'left']),
				new StubWorkflowStep('left'),
				new StubWorkflowStep('right'),
			],
			$graph,
		);

		self::assertSame(['choose_left', 'choose_right'], $workflow->getEnabledTransitionNames());
		self::assertFalse($workflow->submitCurrentStep(['answer' => 'left']));
		self::assertSame('choice', $workflow->getCurrentStep()?->getId());
		self::assertSame([], $workflow->getContext());

		self::assertTrue($workflow->submitCurrentStepWithTransition(['answer' => 'left'], 'choose_left'));
		self::assertSame('left', $workflow->getCurrentStep()->getId());
		self::assertSame(['answer' => 'left'], $workflow->getContext());
	}

	public function testRestoringMarkingResumesAtTheSameStep(): void
	{
		$steps = [new StubWorkflowStep('a'), new StubWorkflowStep('b'), new StubWorkflowStep('c')];
		$workflow = $this->createWorkflow($steps);
		$workflow->nextStep();
		$marking = $workflow->getWorkflowMarking();

		$restored = $this->createWorkflow($steps);
		$restored->restoreMarking($marking);

		self::assertSame(['b' => 1], $restored->getWorkflowMarking());
		$currentStep = $restored->getCurrentStep();
		self::assertNotNull($currentStep);
		self::assertSame('b', $currentStep->getId());
		self::assertSame(1, $restored->getCurrentStepIndex());
	}

	public function testParallelFormBranchesAutoJoinAfterEachBranchCompletes(): void
	{
		$graph = new WorkflowGraph(
			['left', 'right', 'left_done', 'right_done', 'complete'],
			[
				new WorkflowGraphTransition('finish_left', ['left'], ['left_done']),
				new WorkflowGraphTransition('finish_right', ['right'], ['right_done']),
				new WorkflowGraphTransition('join', ['left_done', 'right_done'], ['complete'], ['automatic' => true]),
			],
			['left', 'right'],
			['complete'],
		);
		$workflow = new Workflow(
			'parallel_forms',
			new EventDispatcher(),
			[new StubWorkflowStep('left'), new StubWorkflowStep('right')],
			$graph,
		);

		self::assertSame('left', $workflow->getCurrentStep()?->getId());
		self::assertSame(['finish_left'], $workflow->getEnabledTransitionNamesForPlace('left'));
		self::assertTrue($workflow->submitCurrentStepWithTransition([], 'finish_left'));
		self::assertSame('right', $workflow->getCurrentStep()->getId());
		self::assertFalse($workflow->isComplete());

		self::assertTrue($workflow->submitCurrentStepWithTransition([], 'finish_right'));
		self::assertTrue($workflow->isComplete());
		self::assertSame(['complete' => 1], $workflow->getWorkflowMarking());
	}

	public function testGoToUnknownStepIsIgnored(): void
	{
		$workflow = $this->createWorkflow([new StubWorkflowStep('a')]);

		$workflow->goToStep('missing');

		self::assertSame('a', $workflow->getCurrentStep()?->getId());
	}

	public function testMergeContextCombinesValues(): void
	{
		$workflow = $this->createWorkflow([new StubWorkflowStep('a')]);

		$workflow->mergeContext(['first' => 'value']);
		$workflow->mergeContext(['second' => 'value']);

		self::assertSame(['first' => 'value', 'second' => 'value'], $workflow->getContext());
	}

	public function testSubmitCurrentStepAdvancesAndMergesResult(): void
	{
		$workflow = $this->createWorkflow([
			new StubWorkflowStep('a', true, ['verified' => true]),
			new StubWorkflowStep('b'),
		]);

		self::assertTrue($workflow->submitCurrentStep(['code' => '123456']));
		self::assertSame('b', $workflow->getCurrentStep()?->getId());
		self::assertSame(['verified' => true], $workflow->getContext());
	}

	public function testSubmitCurrentStepRejectsInvalidDataWithoutAdvancing(): void
	{
		$workflow = $this->createWorkflow([
			new StubWorkflowStep('a', false),
			new StubWorkflowStep('b'),
		]);

		self::assertFalse($workflow->submitCurrentStep(['code' => '000000']));
		self::assertSame('a', $workflow->getCurrentStep()?->getId());
		self::assertSame([], $workflow->getContext());
	}

	public function testSubmitCurrentStepCompletesFinalStep(): void
	{
		$workflow = $this->createWorkflow([new StubWorkflowStep('only')]);

		self::assertTrue($workflow->submitCurrentStep([]));
		self::assertTrue($workflow->isComplete());
	}

	public function testValidateCurrentStepReportsResult(): void
	{
		$workflow = $this->createWorkflow([new StubWorkflowStep('a', true)]);

		self::assertTrue($workflow->validateCurrentStep());
	}

	public function testGetStepByIdAndIndex(): void
	{
		$workflow = $this->createWorkflow([new StubWorkflowStep('a'), new StubWorkflowStep('b')]);

		self::assertInstanceOf(WorkflowStepInterface::class, $workflow->getStepById('b'));
		self::assertSame(1, $workflow->getStepIndex('b'));
		self::assertNull($workflow->getStepById('missing'));
		self::assertSame(-1, $workflow->getStepIndex('missing'));
	}

	/**
	 * @param list<WorkflowStepInterface> $steps
	 */
	private function createWorkflow(array $steps): Workflow
	{
		return new Workflow('test_workflow', new EventDispatcher(), $steps);
	}
}
