<?php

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

		$this->assertSame('a', $workflow->getCurrentStep()?->getId());
		$this->assertFalse($workflow->isComplete());

		$workflow->nextStep();

		$this->assertSame('b', $workflow->getCurrentStep()?->getId());
		$this->assertFalse($workflow->isComplete());

		$workflow->nextStep();

		$this->assertNull($workflow->getCurrentStep());
		$this->assertTrue($workflow->isComplete());
		$this->assertSame(2, $workflow->getCurrentStepIndex());
	}

	public function testPreviousStepMovesBack(): void
	{
		$workflow = $this->createWorkflow([new StubWorkflowStep('a'), new StubWorkflowStep('b')]);

		$workflow->nextStep();
		$workflow->previousStep();

		$this->assertSame('a', $workflow->getCurrentStep()?->getId());
	}

	public function testGoToStepCannotSkipDisabledTransitions(): void
	{
		$workflow = $this->createWorkflow([
			new StubWorkflowStep('a'),
			new StubWorkflowStep('b'),
			new StubWorkflowStep('c'),
		]);

		$workflow->goToStep('c');

		$this->assertSame('a', $workflow->getCurrentStep()?->getId());
		$this->assertSame(0, $workflow->getCurrentStepIndex());

		$workflow->goToStep('b');

		$this->assertSame('a', $workflow->getCurrentStep()?->getId());
		$workflow->nextStep();
		$workflow->goToStep('a');

		$this->assertSame('a', $workflow->getCurrentStep()?->getId());
		$this->assertSame(0, $workflow->getCurrentStepIndex());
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

		$this->assertSame(['choose_left', 'choose_right'], $workflow->getEnabledTransitionNames());
		$this->assertFalse($workflow->submitCurrentStep(['answer' => 'left']));
		$this->assertSame('choice', $workflow->getCurrentStep()?->getId());
		$this->assertSame([], $workflow->getContext());

		$this->assertTrue($workflow->submitCurrentStepWithTransition(['answer' => 'left'], 'choose_left'));
		$this->assertSame('left', $workflow->getCurrentStep()->getId());
		$this->assertSame(['answer' => 'left'], $workflow->getContext());
	}

	public function testRestoringMarkingResumesAtTheSameStep(): void
	{
		$steps = [new StubWorkflowStep('a'), new StubWorkflowStep('b'), new StubWorkflowStep('c')];
		$workflow = $this->createWorkflow($steps);
		$workflow->nextStep();
		$marking = $workflow->getWorkflowMarking();

		$restored = $this->createWorkflow($steps);
		$restored->restoreMarking($marking);

		$this->assertSame(['b' => 1], $restored->getWorkflowMarking());
		$currentStep = $restored->getCurrentStep();
		$this->assertNotNull($currentStep);
		$this->assertSame('b', $currentStep->getId());
		$this->assertSame(1, $restored->getCurrentStepIndex());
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

		$this->assertSame('left', $workflow->getCurrentStep()?->getId());
		$this->assertSame(['finish_left'], $workflow->getEnabledTransitionNamesForPlace('left'));
		$this->assertTrue($workflow->submitCurrentStepWithTransition([], 'finish_left'));
		$this->assertSame('right', $workflow->getCurrentStep()->getId());
		$this->assertFalse($workflow->isComplete());

		$this->assertTrue($workflow->submitCurrentStepWithTransition([], 'finish_right'));
		$this->assertTrue($workflow->isComplete());
		$this->assertSame(['complete' => 1], $workflow->getWorkflowMarking());
	}

	public function testGoToUnknownStepIsIgnored(): void
	{
		$workflow = $this->createWorkflow([new StubWorkflowStep('a')]);

		$workflow->goToStep('missing');

		$this->assertSame('a', $workflow->getCurrentStep()?->getId());
	}

	public function testMergeContextCombinesValues(): void
	{
		$workflow = $this->createWorkflow([new StubWorkflowStep('a')]);

		$workflow->mergeContext(['first' => 'value']);
		$workflow->mergeContext(['second' => 'value']);

		$this->assertSame(['first' => 'value', 'second' => 'value'], $workflow->getContext());
	}

	public function testSubmitCurrentStepAdvancesAndMergesResult(): void
	{
		$workflow = $this->createWorkflow([
			new StubWorkflowStep('a', true, ['verified' => true]),
			new StubWorkflowStep('b'),
		]);

		$this->assertTrue($workflow->submitCurrentStep(['code' => '123456']));
		$this->assertSame('b', $workflow->getCurrentStep()?->getId());
		$this->assertSame(['verified' => true], $workflow->getContext());
	}

	public function testSubmitCurrentStepRejectsInvalidDataWithoutAdvancing(): void
	{
		$workflow = $this->createWorkflow([
			new StubWorkflowStep('a', false),
			new StubWorkflowStep('b'),
		]);

		$this->assertFalse($workflow->submitCurrentStep(['code' => '000000']));
		$this->assertSame('a', $workflow->getCurrentStep()?->getId());
		$this->assertSame([], $workflow->getContext());
	}

	public function testSubmitCurrentStepCompletesFinalStep(): void
	{
		$workflow = $this->createWorkflow([new StubWorkflowStep('only')]);

		$this->assertTrue($workflow->submitCurrentStep([]));
		$this->assertTrue($workflow->isComplete());
	}

	public function testValidateCurrentStepReportsResult(): void
	{
		$workflow = $this->createWorkflow([new StubWorkflowStep('a', true)]);

		$this->assertTrue($workflow->validateCurrentStep());
	}

	public function testGetStepByIdAndIndex(): void
	{
		$workflow = $this->createWorkflow([new StubWorkflowStep('a'), new StubWorkflowStep('b')]);

		$this->assertInstanceOf(WorkflowStepInterface::class, $workflow->getStepById('b'));
		$this->assertSame(1, $workflow->getStepIndex('b'));
		$this->assertNull($workflow->getStepById('missing'));
		$this->assertSame(-1, $workflow->getStepIndex('missing'));
	}

	/**
	 * @param list<WorkflowStepInterface> $steps
	 */
	private function createWorkflow(array $steps): Workflow
	{
		return new Workflow('test_workflow', new EventDispatcher(), $steps);
	}
}
