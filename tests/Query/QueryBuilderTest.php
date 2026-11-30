<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Query;

use iikiti\CMS\Query\Clause\OffsetLimitClause;
use iikiti\CMS\Query\Clause\OrderByClause;
use iikiti\CMS\Query\Cte;
use iikiti\CMS\Query\Exception\IdentifierValidationException;
use iikiti\CMS\Query\Exception\UnionException;
use iikiti\CMS\Query\Identifier\Column;
use iikiti\CMS\Query\QueryType;
use iikiti\CMS\Query\UnionQueryPart;
use PHPUnit\Framework\TestCase;

final class QueryBuilderTest extends TestCase
{
	use CreatesQueryBuilders;

	public function testSelectFromWhere(): void
	{
		$qb = $this->createQueryBuilder();
		$qb->select('s.id', 's.name')->
			from('sites', 's')->
			where($qb->expr()->eq('s.domain', 'example.com'));

		self::assertSame(
			'SELECT s.id, s.name FROM sites s WHERE s.domain = :qp1',
			$qb->getSQL()
		);
		self::assertSame(['qp1' => 'example.com'], $qb->getParameters());
		self::assertSame(QueryType::SELECT, $qb->getQueryType());
	}

	public function testSelectWithTypedIdentifiers(): void
	{
		$qb = $this->createQueryBuilder();
		$qb->selectColumn($qb->expr()->column('id', 's'), $qb->expr()->alias('site_id'))->
			from($qb->expr()->table('sites'), $qb->expr()->alias('s'));

		self::assertSame('SELECT s.id AS site_id FROM sites s', $qb->getSQL());
	}

	public function testUpdateWithParameter(): void
	{
		$qb = $this->createQueryBuilder();
		$qb->update('sites')->
			set('active', $qb->parameter(true))->
			where($qb->expr()->eq('id', 5));

		self::assertSame('UPDATE sites SET active = :qp1 WHERE id = :qp2', $qb->getSQL());
		self::assertSame(['qp1' => true, 'qp2' => 5], $qb->getParameters());
		self::assertSame(QueryType::UPDATE, $qb->getQueryType());
	}

	public function testDeleteWithCondition(): void
	{
		$qb = $this->createQueryBuilder();
		$qb->delete('sites')->where($qb->expr()->eq('id', 5));

		self::assertSame('DELETE FROM sites WHERE id = :qp1', $qb->getSQL());
		self::assertSame(QueryType::DELETE, $qb->getQueryType());
	}

	public function testJoin(): void
	{
		$qb = $this->createQueryBuilder();
		$qb->select('s.id')->
			from('sites', 's')->
			innerJoin('s', 'objects', 'o', $qb->expr()->eq('o.site_id', $qb->expr()->column('s.id')));

		self::assertSame('SELECT s.id FROM sites s INNER JOIN objects o ON o.site_id = s.id', $qb->getSQL());
	}

	public function testCommonTableExpression(): void
	{
		$inner = $this->createQueryBuilder();
		$inner->select('s.id')->from('sites', 's')->where($inner->expr()->eq('s.active', true));

		$qb = $this->createQueryBuilder();
		$qb->withCte(new Cte('active_sites', $inner, ['id']));
		$qb->select('a.id')->from('active_sites', 'a');

		self::assertSame(
			'WITH active_sites (id) AS (SELECT s.id FROM sites s WHERE s.active = :qp1) SELECT a.id FROM active_sites a',
			$qb->getSQL()
		);
		self::assertSame(['qp1' => true], $qb->getParameters());
	}

	public function testUnion(): void
	{
		$qb = $this->createQueryBuilder();
		$qb->unionPart(new UnionQueryPart('SELECT id FROM sites'));
		$qb->addUnionPart(new UnionQueryPart('SELECT id FROM pages'));

		self::assertSame('(SELECT id FROM sites) UNION (SELECT id FROM pages)', $qb->getSQL());
	}

	public function testCloneIsIndependent(): void
	{
		$original = $this->createQueryBuilder();
		$original->select('*')->from('sites');

		$clone = clone $original;
		$clone->where($clone->expr()->eq('id', 1));

		self::assertStringNotContainsString('WHERE', $original->getSQL());
		self::assertStringContainsString('WHERE', $clone->getSQL());
	}

	public function testSafetyToggle(): void
	{
		$qb = $this->createQueryBuilder();
		self::assertTrue($qb->isSafetyEnabled());

		$qb->disableSafety();
		self::assertFalse($qb->isSafetyEnabled());

		$qb->enableSafety();
		self::assertTrue($qb->isSafetyEnabled());
	}

	public function testFromRejectsUnsafeStringIdentifier(): void
	{
		$qb = $this->createQueryBuilder();

		$this->expectException(IdentifierValidationException::class);

		$qb->select('*')->from('users; DROP TABLE users; --');
	}

	public function testSetRejectsUnsafeColumnKey(): void
	{
		$qb = $this->createQueryBuilder();

		$this->expectException(IdentifierValidationException::class);

		$qb->update('sites')->set('id = 1, hacked', $qb->parameter('x'));
	}

	public function testJoinRejectsUnsafeAlias(): void
	{
		$qb = $this->createQueryBuilder();

		$this->expectException(IdentifierValidationException::class);

		$qb->select('*')->from('sites', 's')->innerJoin('s; DROP TABLE x', 'objects', 'o');
	}

	public function testAddUnionPartWithoutInitialPartThrows(): void
	{
		$qb = $this->createQueryBuilder();

		$this->expectException(UnionException::class);

		$qb->addUnionPart(new UnionQueryPart('SELECT id FROM pages'));
	}

	public function testUnionPartThenAddUnionPart(): void
	{
		$qb = $this->createQueryBuilder();
		$qb->unionPart(new UnionQueryPart('SELECT id FROM sites'));
		$qb->addUnionPart(new UnionQueryPart('SELECT id FROM pages'));

		self::assertSame('(SELECT id FROM sites) UNION (SELECT id FROM pages)', $qb->getSQL());
	}

	public function testOrderByClauseAndApplyLimit(): void
	{
		$qb = $this->createQueryBuilder();
		$qb->select('*')->from('sites')->orderByClause(
			new OrderByClause(new Column('name'), 'DESC', 'LAST'),
			new OrderByClause(new Column('id')),
		);

		self::assertSame('SELECT * FROM sites ORDER BY name DESC NULLS LAST, id ASC', $qb->getSQL());

		$qb->applyLimit(new OffsetLimitClause(10, 5));
		self::assertSame(10, $qb->getMaxResults());
		self::assertSame(5, $qb->getFirstResult());
	}

	public function testCrossBuilderCteParametersAreReboundWithoutCollision(): void
	{
		$inner = $this->createQueryBuilder();
		$inner->select('id')->from('sites')->where($inner->expr()->eq('active', true));

		$outer = $this->createQueryBuilder();
		$outer->select('*')->from('objects')->where($outer->expr()->eq('kind', 'page'));
		$outer->withCte(new Cte('active_sites', $inner, ['id']));

		$sql = $outer->getSQL();

		self::assertStringContainsString('active_sites (id) AS (SELECT id FROM sites WHERE active = :qp2)', $sql);
		self::assertStringContainsString('kind = :qp1', $sql);

		$parameters = $outer->getParameters();
		self::assertCount(2, $parameters);
		self::assertSame('page', $parameters['qp1']);
		self::assertTrue($parameters['qp2']);
	}

	public function testCteSourceBuilderRemainsUsableAfterImport(): void
	{
		$inner = $this->createQueryBuilder();
		$inner->select('id')->from('sites')->where($inner->expr()->eq('active', true));

		$outer = $this->createQueryBuilder();
		$outer->select('*')->from('objects')->where($outer->expr()->eq('kind', 'page'));
		$outer->withCte(new Cte('active_sites', $inner, ['id']));

		// Importing the CTE's parameters into the outer builder must not break
		// the source builder, which keeps its own placeholder names.
		self::assertStringContainsString('active = :qp1', $inner->getSQL());
		self::assertSame(['qp1' => true], $inner->getParameters());
	}
}
