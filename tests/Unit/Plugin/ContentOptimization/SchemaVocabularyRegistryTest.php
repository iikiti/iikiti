<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Plugin\ContentOptimization;

use iikiti\Extension\ContentOptimization\StructuredData\Vocabulary\SchemaVocabularyRegistry;
use PHPUnit\Framework\TestCase;

final class SchemaVocabularyRegistryTest extends TestCase
{
	public function testLoadsFullSchemaOrgVocabularyAndGoogleExtensions(): void
	{
		$registry = new SchemaVocabularyRegistry();
		$meta = $registry->metadata();

		self::assertGreaterThan(800, $meta['typeCount'] ?? 0);
		self::assertGreaterThan(1400, $meta['propertyCount'] ?? 0);

		// Core Schema.org types & sub-types
		self::assertTrue($registry->hasType('Dataset'));
		self::assertTrue($registry->hasType('LocalBusiness'));
		self::assertTrue($registry->hasType('Dentist'));
		self::assertTrue($registry->hasType('HowTo'));
		self::assertTrue($registry->hasType('VideoObject'));

		// Google extensions beyond Schema.org
		self::assertTrue($registry->hasType('Carousel'));
		self::assertSame('ItemList', $registry->resolveBaseType('Carousel'));
		self::assertTrue($registry->hasType('PaywalledContent'));
		self::assertSame('WebPageElement', $registry->resolveBaseType('PaywalledContent'));

		// Multiple inheritance / ancestor resolution
		$ancestors = $registry->getAncestors('Dentist');
		self::assertContains('LocalBusiness', $ancestors);
		self::assertContains('Organization', $ancestors);
		self::assertContains('Thing', $ancestors);

		// Inherited properties + Google required flags
		$datasetProps = $registry->getPropertiesForType('Dataset');
		self::assertArrayHasKey('name', $datasetProps);
		self::assertTrue($datasetProps['name']['googleRequired']);
		self::assertArrayHasKey('distribution', $datasetProps);

		// Enumerations
		$availability = $registry->getEnumerationValues('ItemAvailability');
		self::assertContains('InStock', $availability);
	}
}
