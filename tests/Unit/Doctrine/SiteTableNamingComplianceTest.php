<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Doctrine;

use Doctrine\ORM\Mapping as ORM;
use iikiti\CMS\Doctrine\Attribute\SiteScopedTable;
use iikiti\CMS\Doctrine\SiteTableRegistry;
use iikiti\CMS\Entity\SiteDbObject;
use PHPUnit\Framework\TestCase;

/**
 * Enforces that every entity carrying `#[SiteScopedTable]` declares a valid
 * base table name and contains NO `site_id` ORM column mapping.
 */
final class SiteTableNamingComplianceTest extends TestCase
{
	public function testSiteDbObjectHasNoSiteIdColumn(): void
	{
		$ref = new \ReflectionClass(SiteDbObject::class);
		$attrs = $ref->getAttributes(SiteScopedTable::class);
		self::assertNotEmpty($attrs, 'SiteDbObject must carry #[SiteScopedTable].');

		$baseName = $attrs[0]->newInstance()->baseName;
		SiteTableRegistry::assertValidBaseTable($baseName);

		foreach ($ref->getProperties() as $property) {
			foreach ($property->getAttributes(ORM\Column::class) as $colAttr) {
				$col = $colAttr->newInstance();
				self::assertNotSame('site_id', $col->name, sprintf('Property %s::$%s must not map to a site_id column.', $ref->getName(), $property->getName()));
				self::assertNotSame('siteId', $property->getName(), sprintf('Class %s must not declare a siteId property.', $ref->getName()));
			}
		}
	}

	public function testAllSiteTableRegistryNamesAreValid(): void
	{
		foreach (SiteTableRegistry::CORE_TABLES as $baseTable) {
			SiteTableRegistry::assertValidBaseTable($baseTable);
			self::assertStringNotContainsString('site_id', $baseTable);
		}
		$this->addToAssertionCount(1);
	}
}
