<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Plugin\ContentOptimization;

use iikiti\Extension\ContentOptimization\Service\InternalLinkBuilderService;
use iikiti\Extension\ContentOptimization\Service\OrphanPageDetector;
use PHPUnit\Framework\TestCase;

final class OrphanAndInternalLinkBuilderTest extends TestCase
{
	public function testDetectsOrphansAndSuggestsBidirectionalInternalLinks(): void
	{
		$detector = new OrphanPageDetector();
		$report = $detector->detect([
			['objectType' => 'page', 'objectId' => 1, 'title' => 'Home', 'path' => '/', 'htmlContent' => '<a href="/about">About</a>'],
			['objectType' => 'page', 'objectId' => 2, 'title' => 'About', 'path' => '/about', 'htmlContent' => '<p>Company info</p>'],
			['objectType' => 'page', 'objectId' => 3, 'title' => 'Solar Panels', 'path' => '/solar-panels', 'htmlContent' => '<p>Clean energy</p>'],
		]);

		self::assertCount(1, $report['orphans']);
		self::assertSame('/solar-panels', $report['orphans'][0]['path']);

		$builder = new InternalLinkBuilderService();
		$outgoing = $builder->suggestOutgoingLinks(
			['objectType' => 'page', 'objectId' => 2, 'text' => 'We install high-efficiency solar panels across Texas.'],
			[
				['objectType' => 'page', 'objectId' => 3, 'title' => 'Solar Panels', 'path' => '/solar-panels', 'focusKeyword' => 'solar panels'],
			],
		);
		self::assertCount(1, $outgoing);
		self::assertSame('/solar-panels', $outgoing[0]['path']);

		$incoming = $builder->suggestIncomingLinksForOrphan(
			['objectType' => 'page', 'objectId' => 3, 'title' => 'Solar Panels', 'path' => '/solar-panels', 'focusKeyword' => 'solar panels'],
			[
				['objectType' => 'page', 'objectId' => 2, 'title' => 'About', 'path' => '/about', 'text' => 'We install solar panels for homes.'],
			],
		);
		self::assertCount(1, $incoming);
		self::assertSame('/about', $incoming[0]['sourcePath']);
	}
}
