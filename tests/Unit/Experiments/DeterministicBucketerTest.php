<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Experiments;

use iikiti\Extension\Experiments\Service\DeterministicBucketer;
use PHPUnit\Framework\TestCase;

final class DeterministicBucketerTest extends TestCase
{
	public function testBucketBpsIsDeterministicAndInRange(): void
	{
		$bucketer = new DeterministicBucketer();
		$b1 = $bucketer->bucketBps('salt1:var:v:visitor-123');
		$b2 = $bucketer->bucketBps('salt1:var:v:visitor-123');

		self::assertSame($b1, $b2);
		self::assertGreaterThanOrEqual(0, $b1);
		self::assertLessThan(10000, $b1);
		// Cross-language parity vector verified in assets/frontend/bucketer.test.ts
		self::assertSame((int) hexdec(substr(hash('sha256', 'parity-vector-1'), 0, 8)) % 10000, $bucketer->bucketBps('parity-vector-1'));
	}

	public function testTrafficAllocationGatesCorrectly(): void
	{
		$bucketer = new DeterministicBucketer();
		self::assertFalse($bucketer->isInTrafficAllocation('s', 'u:1', 0));
		self::assertTrue($bucketer->isInTrafficAllocation('s', 'u:1', 10000));
	}

	public function testMutualExclusionGroupAssignsSingleExperiment(): void
	{
		$bucketer = new DeterministicBucketer();
		$slugs = ['exp-b', 'exp-a', 'exp-c'];
		$selected1 = $bucketer->selectExclusionGroupExperiment(1, 'hero', 'v:abc', $slugs);
		$selected2 = $bucketer->selectExclusionGroupExperiment(1, 'hero', 'v:abc', array_reverse($slugs));

		self::assertNotNull($selected1);
		self::assertSame($selected1, $selected2);
		self::assertContains($selected1, $slugs);
	}

	public function testSelectVariantRespectsWeights(): void
	{
		$bucketer = new DeterministicBucketer();
		$variants = [
			['key' => 'control', 'weightBps' => 5000],
			['key' => 'variant_a', 'weightBps' => 5000],
		];
		$counts = ['control' => 0, 'variant_a' => 0];
		for ($i = 0; $i < 1000; ++$i) {
			$chosen = $bucketer->selectVariant('salt-uniform', 'v:user-'.$i, $variants);
			self::assertNotNull($chosen);
			++$counts[$chosen];
		}
		self::assertGreaterThan(400, $counts['control']);
		self::assertGreaterThan(400, $counts['variant_a']);
	}
}
