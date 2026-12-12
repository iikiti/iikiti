<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Plugin\SsoScim;

use iikiti\Extension\SsoScim\Exception\ScimException;
use iikiti\Extension\SsoScim\Protocol\ScimEtagCalculator;
use PHPUnit\Framework\TestCase;

final class ScimEtagCalculatorTest extends TestCase
{
	public function testEtagIsOrderIndependentAndIgnoresMetaVersionAndLastModified(): void
	{
		$calc = new ScimEtagCalculator();
		$a = [
			'id' => '123',
			'userName' => 'alice',
			'emails' => [['value' => 'b@x.test'], ['value' => 'a@x.test']],
			'meta' => ['resourceType' => 'User', 'version' => 'W/"old"', 'lastModified' => '2026-01-01T00:00:00Z'],
		];
		$b = [
			'userName' => 'alice',
			'id' => '123',
			'emails' => [['value' => 'a@x.test'], ['value' => 'b@x.test']],
			'meta' => ['resourceType' => 'User', 'version' => 'W/"new"', 'lastModified' => '2026-12-12T00:00:00Z'],
		];

		self::assertSame($calc->compute($a), $calc->compute($b));
	}

	public function testWeakComparisonAndWildcard(): void
	{
		$calc = new ScimEtagCalculator();
		$etag = 'W/"0123456789abcdef0123456789abcdef"';

		self::assertTrue($calc->matchesHeader('*', $etag));
		self::assertTrue($calc->matchesHeader('"0123456789abcdef0123456789abcdef"', $etag));
		self::assertTrue($calc->matchesHeader('W/"other", W/"0123456789abcdef0123456789abcdef"', $etag));
		self::assertFalse($calc->matchesHeader('W/"mismatch"', $etag));
	}

	public function testMalformedTagThrowsInvalidSyntax(): void
	{
		$calc = new ScimEtagCalculator();
		$this->expectException(ScimException::class);
		$calc->matchesHeader('not-an-etag', 'W/"abc"');
	}
}
