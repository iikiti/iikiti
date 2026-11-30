<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Query;

use Doctrine\DBAL\ArrayParameterType;
use iikiti\CMS\Query\Expression\CastExpression;
use iikiti\CMS\Query\Expression\CompositeExpression;
use iikiti\CMS\Query\Expression\FunctionExpression;
use iikiti\CMS\Query\Expression\RawExpression;
use iikiti\CMS\Query\ParameterBag;
use PHPUnit\Framework\TestCase;

final class ExpressionBuilderTest extends TestCase
{
	use CreatesQueryBuilders;

	public function testComparisonHelpersBindValues(): void
	{
		$expr = $this->createExpressionBuilder();

		self::assertSame('u.id = :qp1', $expr->eq('u.id', 5));
		self::assertSame('u.id <> :qp2', $expr->neq('u.id', 5));
		self::assertSame('u.id < :qp3', $expr->lt('u.id', 5));
		self::assertSame('u.id <= :qp4', $expr->lte('u.id', 5));
		self::assertSame('u.id > :qp5', $expr->gt('u.id', 5));
		self::assertSame('u.id >= :qp6', $expr->gte('u.id', 5));
	}

	public function testNullHelpers(): void
	{
		$expr = $this->createExpressionBuilder();

		self::assertSame('u.deleted_at IS NULL', $expr->isNull('u.deleted_at'));
		self::assertSame('u.deleted_at IS NOT NULL', $expr->isNotNull('u.deleted_at'));
	}

	public function testLikeHelpers(): void
	{
		$expr = $this->createExpressionBuilder();

		self::assertSame('u.name LIKE :qp1', $expr->like('u.name', 'A%'));
		self::assertSame('u.name NOT LIKE :qp2', $expr->notLike('u.name', 'A%'));
		self::assertSame('u.name LIKE :qp3 ESCAPE :qp4', $expr->like('u.name', 'A\\%', '\\'));
		self::assertSame('\\', $expr->getParameterBag()->get('qp4')?->getValue());
	}

	public function testInWithArrayParameter(): void
	{
		$parameters = new ParameterBag();
		$expr = $this->createExpressionBuilder(parameters: $parameters);

		self::assertSame('u.id IN (:qp1)', $expr->in('u.id', [1, 2, 3]));
		self::assertSame(ArrayParameterType::INTEGER, $parameters->get('qp1')?->getType());

		self::assertSame('u.name IN (:qp2)', $expr->in('u.name', ['a', 'b']));
		self::assertSame(ArrayParameterType::STRING, $parameters->get('qp2')?->getType());
	}

	public function testInWithSingleValueAndSubquery(): void
	{
		$expr = $this->createExpressionBuilder();

		self::assertSame('u.id IN (:qp1)', $expr->in('u.id', 1));
		self::assertSame('u.id NOT IN (:qp2)', $expr->notIn('u.id', 1));
		self::assertSame('u.id IN (SELECT id FROM x)', $expr->in('u.id', new RawExpression('SELECT id FROM x')));
	}

	public function testRegexHelpers(): void
	{
		$expr = $this->createExpressionBuilder();

		self::assertSame('u.slug ~ :qp1', $expr->regex('u.slug', '^news-'));
		self::assertSame('u.slug !~ :qp2', $expr->notRegex('u.slug', '^news-'));
		self::assertSame('u.slug ~* :qp3', $expr->iregex('u.slug', '^NEWS-'));
		self::assertSame('u.slug !~* :qp4', $expr->notIregex('u.slug', '^NEWS-'));
	}

	public function testJsonHelpers(): void
	{
		$expr = $this->createExpressionBuilder();

		self::assertSame('u.data -> :qp1', $expr->jsonExtract('u.data', 'key'));
		self::assertSame('u.data ->> :qp2', $expr->jsonGetText('u.data', 'key'));
		self::assertSame('u.data @> (:qp3)::jsonb', $expr->jsonContains('u.data', ['a' => 1]));
	}

	public function testFullTextSearch(): void
	{
		$expr = $this->createExpressionBuilder();

		self::assertSame('u.content @@ PLAINTO_TSQUERY(:qp1)', $expr->ftsMatch('u.content', 'hello'));
		self::assertSame(
			'u.content @@ WEBSEARCH_TO_TSQUERY(:qp2)',
			$expr->ftsMatch('u.content', 'hello', 'websearchToTsquery')
		);
	}

	public function testArrayHelpers(): void
	{
		$expr = $this->createExpressionBuilder();

		self::assertSame('u.tags @> :qp1', $expr->arrayContains('u.tags', ['a']));
		self::assertSame('u.tags && :qp2', $expr->arrayOverlaps('u.tags', ['a']));
	}

	public function testCastHelpers(): void
	{
		$expr = $this->createExpressionBuilder();

		self::assertSame('(u.created_at)::date', $expr->cast('u.created_at', 'date'));

		$cast = $expr->castExpression('u.created_at', 'numeric(10,2)');
		self::assertInstanceOf(CastExpression::class, $cast);
		self::assertSame('(u.created_at)::numeric(10,2)', (string) $cast);
	}

	public function testFunctionHelper(): void
	{
		$expr = $this->createExpressionBuilder();

		$function = $expr->func('coalesce', $expr->column('u.name'), 'anonymous');

		self::assertInstanceOf(FunctionExpression::class, $function);
		self::assertSame('COALESCE(u.name, :qp1)', (string) $function);
	}

	public function testRawAndLiteralHelpers(): void
	{
		$expr = $this->createExpressionBuilder();

		self::assertInstanceOf(RawExpression::class, $expr->raw('1 = 1'));
		self::assertSame('1 = 1', (string) $expr->raw('1 = 1'));
		self::assertSame("'hello'", (string) $expr->literalExpression('hello'));
	}

	public function testCombinators(): void
	{
		$expr = $this->createExpressionBuilder();

		$composite = $expr->conjunction(
			$expr->condition($expr->column('a'), \iikiti\CMS\Query\Operator::EQ, 1),
			$expr->condition($expr->column('b'), \iikiti\CMS\Query\Operator::EQ, 2)
		);

		self::assertInstanceOf(CompositeExpression::class, $composite);
		self::assertSame('(a = :qp1) AND (b = :qp2)', (string) $composite);
		self::assertSame('(a = :qp3) OR (b = :qp4)', (string) $expr->disjunction(
			$expr->condition($expr->column('a'), \iikiti\CMS\Query\Operator::EQ, 1),
			$expr->condition($expr->column('b'), \iikiti\CMS\Query\Operator::EQ, 2)
		));
	}

	public function testIdentifierFactories(): void
	{
		$expr = $this->createExpressionBuilder();

		self::assertSame('u.id', (string) $expr->column('id', 'u'));
		self::assertSame('public.objects', (string) $expr->table('objects', 'public'));
		self::assertSame('u', (string) $expr->alias('u'));
	}
}
