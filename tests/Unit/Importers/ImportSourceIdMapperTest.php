<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Importers;

use iikiti\Extension\Importers\Service\ImportSourceIdMapper;
use PHPUnit\Framework\TestCase;

final class ImportSourceIdMapperTest extends TestCase
{
	public function testNumericIdsAreDeterministicPositiveAndKindDisjoint(): void
	{
		$mapper = new ImportSourceIdMapper();

		$pageId = $mapper->numericId('content', '42');
		$termId = $mapper->numericId('taxonomy_term', '42');
		$mediaId = $mapper->numericId('media', '42');
		$taxId = $mapper->numericId('taxonomy', '42');

		self::assertSame($pageId, $mapper->numericId('content', '42'));
		self::assertTrue(ctype_digit($pageId));
		self::assertTrue(ctype_digit($termId));
		self::assertTrue(ctype_digit($mediaId));
		self::assertTrue(ctype_digit($taxId));
		self::assertGreaterThan(0, (int) $pageId);

		$all = [$pageId, $termId, $mediaId, $taxId];
		self::assertCount(4, array_unique($all), 'Same raw source ID across different kinds must map to disjoint numeric IDs.');
	}

	public function testSourceInstanceIdAndMessageKeysAreSafe(): void
	{
		$mapper = new ImportSourceIdMapper();

		self::assertSame('importer:wordpress_wxr:abcdef123456', $mapper->sourceInstanceId('WordPress_WXR', 'ABCDEF123456'));
		$key = $mapper->messageKey('content', 'blog/2026/hello-world.md');
		self::assertMatchesRegularExpression('/^[A-Za-z0-9][A-Za-z0-9_.:-]{0,127}$/', $key);
		$idem = $mapper->idempotencyKey(7, 'content', 'blog/2026/hello-world.md');
		self::assertLessThanOrEqual(128, strlen($idem));
	}
}
