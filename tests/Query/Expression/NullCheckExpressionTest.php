<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Query\Expression;

use iikiti\CMS\Query\Expression\NullCheckExpression;
use iikiti\CMS\Query\Identifier\Column;
use iikiti\CMS\Tests\Query\CreatesQueryBuilders;
use PHPUnit\Framework\TestCase;

final class NullCheckExpressionTest extends TestCase
{
	use CreatesQueryBuilders;

	public function testIsNull(): void
	{
		$expression = new NullCheckExpression(new Column('deleted_at'), false, $this->createStrategy());

		self::assertSame('deleted_at IS NULL', (string) $expression);
		self::assertTrue($expression->getParameters()->isEmpty());
	}

	public function testIsNotNull(): void
	{
		$expression = new NullCheckExpression(new Column('published_at'), true, $this->createStrategy());

		self::assertSame('published_at IS NOT NULL', (string) $expression);
	}
}
