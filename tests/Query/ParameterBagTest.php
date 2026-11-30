<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Query;

use iikiti\CMS\Query\Parameter;
use iikiti\CMS\Query\ParameterBag;
use PHPUnit\Framework\TestCase;

final class ParameterBagTest extends TestCase
{
	public function testAddAssignsSequentialNames(): void
	{
		$bag = new ParameterBag();

		$first = $bag->add(new Parameter('a'));
		$second = $bag->add(new Parameter('b'));

		self::assertSame('qp1', $first->getName());
		self::assertSame('qp2', $second->getName());
		self::assertSame(':qp1', $first->getPlaceholder());
	}

	public function testAddKeepsExistingName(): void
	{
		$bag = new ParameterBag();
		$named = (new Parameter('a'))->setName('custom');

		$bag->add($named);

		self::assertSame('custom', $named->getName());
		self::assertTrue($bag->has('custom'));
	}

	public function testNamesAreDeterministicPerBag(): void
	{
		$first = new ParameterBag();
		$second = new ParameterBag();

		self::assertSame('qp1', $first->add(new Parameter('a'))->getName());
		self::assertSame('qp2', $first->add(new Parameter('b'))->getName());
		// A second bag starts from the same sequence, so identical queries
		// render identical SQL text.
		self::assertSame('qp1', $second->add(new Parameter('x'))->getName());
		self::assertSame('qp2', $second->add(new Parameter('y'))->getName());
	}

	public function testMergeRenamesCollidingParameters(): void
	{
		$first = new ParameterBag();
		$first->add(new Parameter('a'));

		$second = new ParameterBag();
		$incoming = $second->add(new Parameter('b'));

		$first->merge($second);

		self::assertSame('qp2', $incoming->getName());
		self::assertCount(2, $first->all());
		self::assertSame('a', $first->get('qp1')?->getValue());
		self::assertSame('b', $first->get('qp2')?->getValue());
		self::assertFalse($first->isEmpty());
	}

	public function testImportRenamesCollidingParameter(): void
	{
		$bag = new ParameterBag();
		$bag->add(new Parameter('a'));

		$imported = $bag->import((new Parameter('b'))->setName('qp1'));

		self::assertSame('qp2', $imported->getName());
	}

	public function testGetAndHas(): void
	{
		$bag = new ParameterBag();
		$parameter = $bag->add(new Parameter('a'));

		self::assertTrue($bag->has('qp1'));
		self::assertSame($parameter, $bag->get('qp1'));
		self::assertNull($bag->get('missing'));
	}

	public function testEmptyBag(): void
	{
		self::assertTrue((new ParameterBag())->isEmpty());
	}
}
