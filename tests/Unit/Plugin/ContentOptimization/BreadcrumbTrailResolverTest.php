<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Plugin\ContentOptimization;

use iikiti\Extension\ContentOptimization\Service\BreadcrumbTrailResolver;
use PHPUnit\Framework\TestCase;

final class BreadcrumbTrailResolverTest extends TestCase
{
	public function testResolvesBreadcrumbTrailWithOverrideTitle(): void
	{
		$resolver = new BreadcrumbTrailResolver();
		$trail = $resolver->resolve(
			null,
			null,
			'https://acme.example/',
			'Acme',
			'Original Page Title',
			'https://acme.example/about',
			['homeLabel' => 'Start'],
			'About Us',
		);

		self::assertCount(2, $trail);
		self::assertSame('Start', $trail[0]['label']);
		self::assertFalse($trail[0]['isCurrent']);
		self::assertSame('About Us', $trail[1]['label']);
		self::assertTrue($trail[1]['isCurrent']);
	}
}
