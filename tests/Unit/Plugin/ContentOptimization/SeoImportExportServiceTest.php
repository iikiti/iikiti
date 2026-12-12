<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Plugin\ContentOptimization;

use iikiti\Extension\ContentOptimization\Service\PageSeoSettingsNormalizer;
use iikiti\Extension\ContentOptimization\Service\SeoImportExportService;
use PHPUnit\Framework\TestCase;

final class SeoImportExportServiceTest extends TestCase
{
	public function testExportsFormulaSafeCsvAndRoundTripsImport(): void
	{
		$service = new SeoImportExportService(new PageSeoSettingsNormalizer());

		$csv = $service->exportCsv([
			[
				'object_type' => 'page',
				'object_id' => 12,
				'path' => '/pricing',
				'locale' => 'en',
				'title' => '=SUM(A1:A2) Pricing',
				'description' => 'Transparent pricing plans',
				'robots_index' => 'index',
				'robots_noarchive' => 'noarchive',
				'focus_keyword' => 'cms pricing',
			],
		]);

		self::assertStringContainsString("'=SUM(A1:A2) Pricing", $csv);

		$parsed = $service->parseCsv($csv);
		self::assertSame([], $parsed['errors']);
		self::assertCount(1, $parsed['rows']);
		self::assertSame(12, $parsed['rows'][0]['objectId']);
		self::assertSame('=SUM(A1:A2) Pricing', $parsed['rows'][0]['settings']['iikiti_content_optimization_title']);
		self::assertSame('noarchive', $parsed['rows'][0]['settings']['iikiti_content_optimization_robots_noarchive']);
		self::assertSame('cms pricing', $parsed['rows'][0]['settings']['iikiti_content_optimization_focus_keyword']);
	}
}
