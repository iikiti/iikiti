<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Search\Merchandising;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Exception\TableNotFoundException;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Search\Entity\SearchIndex;
use iikiti\CMS\Search\Enum\SearchIndexType;
use iikiti\CMS\Search\Merchandising\SearchPinnedHitLoader;
use iikiti\CMS\Search\Service\SearchParams;
use PHPUnit\Framework\TestCase;

final class SearchPinnedHitLoaderTest extends TestCase
{
	public function testShortCircuitsOnEmptyPins(): void
	{
		$em = $this->createMock(EntityManagerInterface::class);
		$em->expects(self::never())->method('getConnection');

		$loader = new SearchPinnedHitLoader($em);
		$index = new SearchIndex('frontend', 'Frontend', SearchIndexType::Frontend);

		$result = $loader->load($index, new SearchParams(assetSiteId: 1), []);
		self::assertSame([], $result['eligible']);
		self::assertSame([], $result['skipped']);
	}

	public function testHandlesTableNotFoundExceptionInsideSavepoint(): void
	{
		$conn = $this->createStub(Connection::class);
		$conn->method('isTransactionActive')->willReturn(true);
		$executed = [];
		$conn->method('executeStatement')->willReturnCallback(static function (string $sql) use (&$executed): int {
			$executed[] = $sql;

			return 0;
		});
		$driverEx = $this->createStub(DriverException::class);
		$conn->method('executeQuery')->willThrowException(
			new TableNotFoundException($driverEx, null),
		);

		$em = $this->createStub(EntityManagerInterface::class);
		$em->method('getConnection')->willReturn($conn);

		$loader = new SearchPinnedHitLoader($em);
		$index = new SearchIndex('frontend', 'Frontend', SearchIndexType::Frontend);

		$result = $loader->load($index, new SearchParams(assetSiteId: 1), [
			['position' => 1, 'objectType' => 'page', 'objectId' => 42, 'ruleId' => 7, 'rulePriority' => 10],
		]);

		self::assertSame([], $result['eligible']);
		self::assertCount(1, $result['skipped']);
		self::assertSame('index_table_missing', $result['skipped'][0]['reason']);
		self::assertContains('SAVEPOINT iikiti_merch_pins_sp', $executed);
		self::assertContains('ROLLBACK TO SAVEPOINT iikiti_merch_pins_sp', $executed);
		self::assertContains('RELEASE SAVEPOINT iikiti_merch_pins_sp', $executed);
	}
}
