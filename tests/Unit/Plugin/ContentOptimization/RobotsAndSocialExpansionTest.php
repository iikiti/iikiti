<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Plugin\ContentOptimization;

use iikiti\CMS\Entity\Object\Page;
use iikiti\Extension\ContentOptimization\Service\ContentOptimizationSettings;
use iikiti\Extension\ContentOptimization\Service\PageSeoSettingsNormalizer;
use iikiti\Extension\ContentOptimization\Service\SeoMetadataResolver;
use PHPUnit\Framework\TestCase;

final class RobotsAndSocialExpansionTest extends TestCase
{
	public function testResolvesExpandedRobotsDirectivesAndTemplateDefaults(): void
	{
		$settings = new ContentOptimizationSettings();
		$resolver = new SeoMetadataResolver($settings, new PageSeoSettingsNormalizer());

		$defaults = $settings->defaults();
		$defaults['seo']['templateTypeDefaults'] = [
			'archive' => ['robots' => ['index' => 'noindex', 'noarchive' => true]],
		];
		$defaults['seo']['social'] = [
			'twitterSite' => '@acme',
			'defaultTwitterCreator' => '@acme_team',
		];

		$page = new Page();
		$meta = $resolver->resolve(
			$defaults,
			[],
			[
				'iikiti_content_optimization_robots_nosnippet' => 'nosnippet',
				'iikiti_content_optimization_robots_noimageindex' => 'noimageindex',
				'iikiti_content_optimization_og_type' => 'product',
				'iikiti_content_optimization_twitter_card' => 'player',
			],
			'Archive Page',
			'https://acme.example/archive',
			'Acme',
			null,
			$page,
			null,
			'en',
			'archive',
		);

		self::assertSame('noindex', $meta['robots']['index']);
		self::assertTrue($meta['robots']['noarchive'] ?? false);
		self::assertTrue($meta['robots']['noimageindex'] ?? false);
		self::assertTrue($meta['robots']['nosnippet'] ?? false);
		self::assertSame('noindex,follow,noarchive,noimageindex,nosnippet', $meta['robots']['content'] ?? '');
		self::assertSame('product', $meta['openGraph']['type']);
		self::assertSame('player', $meta['twitter']['card']);
		self::assertSame('@acme', $meta['twitter']['site'] ?? '');
		self::assertSame('@acme_team', $meta['twitter']['creator'] ?? '');
	}
}
