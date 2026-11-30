<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Query;

use Doctrine\DBAL\Query\UnionType;
use iikiti\CMS\Query\UnionQueryPart;
use PHPUnit\Framework\TestCase;

final class UnionQueryPartTest extends TestCase
{
	use CreatesQueryBuilders;

	public function testDefaultsToDistinct(): void
	{
		$part = new UnionQueryPart('SELECT 1');

		self::assertSame('SELECT 1', $part->getQuerySql());
		self::assertSame(UnionType::DISTINCT, $part->type);
		self::assertTrue($part->getParameters()->isEmpty());
	}

	public function testAllType(): void
	{
		$part = new UnionQueryPart('SELECT 1', UnionType::ALL);

		self::assertSame(UnionType::ALL, $part->type);
	}

	public function testBuilderBackedPartCarriesParameters(): void
	{
		$builder = $this->createQueryBuilder();
		$builder->select('id')->from('sites')->where($builder->expr()->eq('id', 3));

		$part = new UnionQueryPart($builder);

		self::assertStringContainsString('SELECT id FROM sites', $part->getQuerySql());
		self::assertCount(1, $part->getParameters()->all());
	}
}
