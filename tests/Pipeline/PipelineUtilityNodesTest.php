<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Pipeline;

use iikiti\CMS\Pipeline\Model\PipelineExecutionMode;
use iikiti\CMS\Pipeline\Model\PipelineNodeContext;
use iikiti\CMS\Pipeline\Model\PipelineNodeResult;
use iikiti\CMS\Pipeline\Node\ArrayUtilNodeHandler;
use iikiti\CMS\Pipeline\Node\ConditionNodeHandler;
use iikiti\CMS\Pipeline\Node\FlowControlNodeHandler;
use iikiti\CMS\Pipeline\Node\NumberUtilNodeHandler;
use iikiti\CMS\Pipeline\Node\StringUtilNodeHandler;
use PHPUnit\Framework\TestCase;

final class PipelineUtilityNodesTest extends TestCase
{
	public function testStringUtilOperations(): void
	{
		$handler = new StringUtilNodeHandler();

		$res = $handler->execute(new PipelineNodeContext(1, 'n1', 'core.util.string', PipelineExecutionMode::ASYNC, ['value' => '  Hello World!  '], ['operation' => 'slugify']));
		self::assertSame('hello-world', $res->outputs['result']);

		$tpl = $handler->execute(new PipelineNodeContext(1, 'n2', 'core.util.string', PipelineExecutionMode::ASYNC, ['name' => 'Jim'], ['operation' => 'template', 'template' => 'Hi {{ name }}']));
		self::assertSame('Hi Jim', $tpl->outputs['result']);
	}

	public function testNumberUtilDivByZeroGuard(): void
	{
		$handler = new NumberUtilNodeHandler();

		$res = $handler->execute(new PipelineNodeContext(1, 'n1', 'core.util.number', PipelineExecutionMode::ASYNC, ['a' => 10, 'b' => 0], ['operation' => 'divide']));
		self::assertSame(PipelineNodeResult::STATUS_THROW_ERROR, $res->status);
		self::assertSame('division_by_zero', $res->errorCode);

		$clamp = $handler->execute(new PipelineNodeContext(1, 'n2', 'core.util.number', PipelineExecutionMode::ASYNC, ['a' => 150], ['operation' => 'clamp', 'min' => 0, 'max' => 100]));
		self::assertSame(100.0, $clamp->outputs['result']);
	}

	public function testArrayUtilFilterAndPluck(): void
	{
		$handler = new ArrayUtilNodeHandler();
		$items = [
			['name' => 'A', 'price' => 10],
			['name' => 'B', 'price' => 50],
		];

		$filtered = $handler->execute(new PipelineNodeContext(1, 'n1', 'core.util.array', PipelineExecutionMode::ASYNC, ['list' => $items], [
			'operation' => 'filter',
			'rule' => ['field' => 'price', 'op' => 'gt', 'value' => 20],
		]));
		self::assertCount(1, $filtered->outputs['list']);
		self::assertSame('B', $filtered->outputs['list'][0]['name']);
	}

	public function testConditionGateContinueStopSilentlyAndThrowError(): void
	{
		$handler = new ConditionNodeHandler();

		$pass = $handler->execute(new PipelineNodeContext(1, 'g1', 'core.condition.gate', PipelineExecutionMode::ASYNC, ['score' => 90], [
			'rule' => ['field' => 'score', 'op' => 'gte', 'value' => 50],
			'onFail' => 'stop_silently',
		]));
		self::assertSame(PipelineNodeResult::STATUS_CONTINUE, $pass->status);

		$silent = $handler->execute(new PipelineNodeContext(1, 'g2', 'core.condition.gate', PipelineExecutionMode::ASYNC, ['score' => 10], [
			'rule' => ['field' => 'score', 'op' => 'gte', 'value' => 50],
			'onFail' => 'stop_silently',
		]));
		self::assertSame(PipelineNodeResult::STATUS_STOP_SILENTLY, $silent->status);

		$err = $handler->execute(new PipelineNodeContext(1, 'g3', 'core.condition.gate', PipelineExecutionMode::ASYNC, ['score' => 10], [
			'rule' => ['field' => 'score', 'op' => 'gte', 'value' => 50],
			'onFail' => 'throw_error',
			'errorCode' => 'score_too_low',
			'errorMessage' => 'Score below threshold.',
		]));
		self::assertSame(PipelineNodeResult::STATUS_THROW_ERROR, $err->status);
		self::assertSame('score_too_low', $err->errorCode);
	}

	public function testSplitterCapAndCombinerSum(): void
	{
		$handler = new FlowControlNodeHandler();

		$tooMany = $handler->execute(new PipelineNodeContext(1, 's1', 'core.flow.split', PipelineExecutionMode::FRONTEND, ['list' => range(1, 105)], ['maxItems' => 100]));
		self::assertSame(PipelineNodeResult::STATUS_THROW_ERROR, $tooMany->status);
		self::assertSame('split_limit_exceeded', $tooMany->errorCode);

		$sum = $handler->execute(new PipelineNodeContext(1, 'c1', 'core.flow.combine', PipelineExecutionMode::ASYNC, ['items' => [10, 20, 30]], ['mode' => 'sum']));
		self::assertSame(60.0, $sum->outputs['result']);
	}
}
