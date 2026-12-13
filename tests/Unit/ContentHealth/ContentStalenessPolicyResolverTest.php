<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\ContentHealth;

use iikiti\Extension\ContentHealth\Entity\ContentHealthReviewPolicy;
use iikiti\Extension\ContentHealth\Entity\ContentHealthReviewState;
use iikiti\Extension\ContentHealth\Service\ContentStalenessPolicyResolver;
use PHPUnit\Framework\TestCase;

final class ContentStalenessPolicyResolverTest extends TestCase
{
	public function testResolvesOverridePolicySpecificityAndSiteDefault(): void
	{
		$resolver = new ContentStalenessPolicyResolver();

		$wildcard = new ContentHealthReviewPolicy(1, 'All', 180)->setContentType('*');
		$hrPolicy = new ContentHealthReviewPolicy(1, 'HR', 90)->setContentType('page')->setPathPrefix('/hr/');
		$hrBenefits = new ContentHealthReviewPolicy(1, 'HR Benefits', 30)->setContentType('page')->setPathPrefix('/hr/benefits/');
		$policies = [$wildcard, $hrPolicy, $hrBenefits];

		// Longest path prefix wins
		$res = $resolver->resolve('page', '/hr/benefits/dental', null, $policies, 365);
		self::assertSame(30, $res['cadenceDays']);

		// Per-object exempt override (0) wins over policy
		$exemptState = new ContentHealthReviewState(1, 'page', 10)->setCadenceOverrideDays(0);
		$exempt = $resolver->resolve('page', '/hr/benefits/dental', $exemptState, $policies, 365);
		self::assertSame(0, $exempt['cadenceDays']);

		// Segment boundary: /hr/ must NOT match /hr-archive
		$nonMatching = $resolver->resolve('page', '/hr-archive', null, $policies, 365);
		self::assertSame(180, $nonMatching['cadenceDays']);

		// Site default when no policies match
		$fallback = $resolver->resolve('page', '/about', null, [], 365);
		self::assertSame(365, $fallback['cadenceDays']);
	}
}
