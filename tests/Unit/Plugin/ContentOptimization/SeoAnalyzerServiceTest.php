<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Plugin\ContentOptimization;

use iikiti\Extension\ContentOptimization\Service\SeoAnalyzerService;
use iikiti\Extension\ContentOptimization\StructuredData\Vocabulary\SchemaPropertyValidator;
use iikiti\Extension\ContentOptimization\StructuredData\Vocabulary\SchemaVocabularyRegistry;
use PHPUnit\Framework\TestCase;

final class SeoAnalyzerServiceTest extends TestCase
{
	public function testAnalyzesKeywordsSchemaAndContentStructure(): void
	{
		$analyzer = new SeoAnalyzerService(new SchemaPropertyValidator(new SchemaVocabularyRegistry()));

		$result = $analyzer->analyze([
			'seoTitle' => 'Complete Dental Care Guide for Families',
			'description' => 'Discover modern dental care tips, preventive checkups, and family dentistry options in Austin.',
			'path' => '/dental-care-guide',
			'ogImage' => 'https://acme.example/dental.jpg',
			'focusKeyword' => 'dental care',
			'secondaryKeywords' => ['family dentistry', 'missing keyword'],
			'schemaType' => 'LocalBusiness',
			'schemaProperties' => [
				'name' => 'Acme Dental',
				'telephone' => 'not-a-phone',
			],
			'htmlContent' => '<h1>Complete Dental Care Guide</h1><h2>Family Dentistry</h2><h4>Skipped H3</h4><p>Quality dental care and family dentistry keep smiles healthy.</p>',
			'internalLinkCount' => 0,
			'cannibalizingObjectIds' => [42],
		]);

		self::assertGreaterThan(0, $result['summary']['errors']);
		self::assertGreaterThan(0, $result['summary']['warnings']);
		$ids = array_column($result['checks'], 'id');
		self::assertContains('kw_in_title_ok', $ids);
		self::assertContains('kw_cannibalization', $ids);
		self::assertContains('heading_hierarchy', $ids);
		self::assertContains('internal_links_missing', $ids);
		self::assertContains('secondary_kw_ok_0', $ids);
		self::assertContains('secondary_kw_1', $ids);
	}
}
