<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Plugin\ContentOptimization;

use iikiti\Extension\ContentOptimization\StructuredData\Block\ContentOptimizationBlockSchemaContributor;
use iikiti\Extension\ContentOptimization\StructuredData\Vocabulary\SchemaOutputFormatter;
use iikiti\Extension\ContentOptimization\StructuredData\Vocabulary\SchemaPropertyValidator;
use iikiti\Extension\ContentOptimization\StructuredData\Vocabulary\SchemaVocabularyRegistry;
use PHPUnit\Framework\TestCase;

final class ContentOptimizationBlockSchemaContributorTest extends TestCase
{
	public function testExtractsJsonLdAndMicrodataForWidgets(): void
	{
		$registry = new SchemaVocabularyRegistry();
		$contributor = new ContentOptimizationBlockSchemaContributor(
			new SchemaPropertyValidator($registry),
			new SchemaOutputFormatter($registry),
		);

		$jsonLdBlock = [
			'id' => 'widget-ds-1',
			'type' => 'container',
			'content' => [
				'_schema' => [
					'enabled' => true,
					'type' => 'Dataset',
					'outputMode' => 'jsonld',
					'properties' => [
						'name' => '2026 Climate Dataset',
						'description' => 'Global temperature anomalies',
					],
				],
			],
		];

		$nodes = $contributor->extractJsonLdNodes($jsonLdBlock, null, null);
		self::assertCount(1, $nodes);
		self::assertSame('Dataset', $nodes[0]['@type']);
		self::assertSame('#block-widget-ds-1', $nodes[0]['@id']);
		self::assertSame([], $contributor->resolveMicrodataAttributes($jsonLdBlock, null, null));

		$microdataBlock = [
			'id' => 'widget-car-1',
			'type' => 'container',
			'content' => [
				'_schema' => [
					'enabled' => true,
					'type' => 'Carousel',
					'outputMode' => 'microdata',
					'properties' => ['name' => 'Featured Recipes'],
				],
			],
		];

		self::assertSame([], $contributor->extractJsonLdNodes($microdataBlock, null, null));
		$attrs = $contributor->resolveMicrodataAttributes($microdataBlock, null, null);
		self::assertSame(['itemscope' => '', 'itemtype' => 'https://schema.org/ItemList'], $attrs);
	}
}
