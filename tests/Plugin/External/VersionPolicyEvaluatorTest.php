<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Plugin\External;

use iikiti\CMS\Plugin\External\Model\ExternalVersionPolicy;
use iikiti\CMS\Plugin\External\VersionPolicyEvaluator;
use PHPUnit\Framework\TestCase;

final class VersionPolicyEvaluatorTest extends TestCase
{
	private VersionPolicyEvaluator $evaluator;

	protected function setUp(): void
	{
		$this->evaluator = new VersionPolicyEvaluator();
	}

	public function testAllPolicyAllowsMajorMinorAndPatch(): void
	{
		$result = $this->evaluator->selectCandidate(
			[
				['ref' => 'v1.2.4'],
				['ref' => 'v1.5.0'],
				['ref' => 'v2.1.0'],
			],
			'1.2.3',
			ExternalVersionPolicy::All,
		);

		self::assertNotNull($result['selected']);
		self::assertSame('v2.1.0', $result['selected']['ref']);
		self::assertSame('2.1.0', $result['selected']['version']);
		self::assertNull($result['blockedMajorVersion']);
	}

	public function testExcludeMajorBlocksMajorAndReportsIt(): void
	{
		$result = $this->evaluator->selectCandidate(
			[
				['ref' => 'v1.2.4'],
				['ref' => 'v1.9.0'],
				['ref' => 'v2.0.0'],
				['ref' => 'v3.0.0'],
			],
			'1.2.3',
			ExternalVersionPolicy::ExcludeMajor,
		);

		self::assertNotNull($result['selected']);
		self::assertSame('v1.9.0', $result['selected']['ref']);
		self::assertSame('3.0.0', $result['blockedMajorVersion']);
	}

	public function testPatchOnlyAllowsOnlySameMinor(): void
	{
		$result = $this->evaluator->selectCandidate(
			[
				['ref' => 'v1.2.4'],
				['ref' => 'v1.2.9'],
				['ref' => 'v1.3.0'],
				['ref' => 'v2.0.0'],
			],
			'1.2.3',
			ExternalVersionPolicy::PatchOnly,
		);

		self::assertNotNull($result['selected']);
		self::assertSame('v1.2.9', $result['selected']['ref']);
		self::assertSame('2.0.0', $result['blockedMajorVersion']);
	}

	public function testPinnedReturnsNoAutomaticCandidate(): void
	{
		$result = $this->evaluator->selectCandidate(
			[['ref' => 'v1.2.4'], ['ref' => 'v2.0.0']],
			'1.2.3',
			ExternalVersionPolicy::Pinned,
		);

		self::assertNull($result['selected']);
		self::assertSame('2.0.0', $result['blockedMajorVersion']);
	}

	public function testPreReleaseFiltering(): void
	{
		$candidates = [
			['ref' => 'v1.3.0-beta.1'],
			['ref' => 'v1.2.4'],
		];

		$stableOnly = $this->evaluator->selectCandidate($candidates, '1.2.3', ExternalVersionPolicy::ExcludeMajor, allowPrerelease: false);
		self::assertSame('v1.2.4', $stableOnly['selected']['ref'] ?? null);

		$withPre = $this->evaluator->selectCandidate($candidates, '1.2.3', ExternalVersionPolicy::ExcludeMajor, allowPrerelease: true);
		self::assertSame('v1.3.0-beta.1', $withPre['selected']['ref'] ?? null);
	}

	public function testPreOneZeroVersionsFollowCaretSemantics(): void
	{
		$result = $this->evaluator->selectCandidate(
			[
				['ref' => 'v0.2.5'],
				['ref' => 'v0.3.0'],
				['ref' => 'v1.0.0'],
			],
			'0.2.1',
			ExternalVersionPolicy::ExcludeMajor,
		);

		self::assertSame('v0.2.5', $result['selected']['ref'] ?? null);
		self::assertSame('1.0.0', $result['blockedMajorVersion']);
	}

	public function testCustomTagPrefixFiltering(): void
	{
		$result = $this->evaluator->selectCandidate(
			[
				['ref' => 'other-plugin/v9.9.9'],
				['ref' => 'my-plugin/v1.4.0'],
				['ref' => 'my-plugin/v1.3.0'],
			],
			'1.2.0',
			ExternalVersionPolicy::ExcludeMajor,
			tagPrefix: 'my-plugin/v',
		);

		self::assertSame('my-plugin/v1.4.0', $result['selected']['ref'] ?? null);
		self::assertSame('1.4.0', $result['selected']['version'] ?? null);
	}
}
