<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Content\SchemaEvolution;

use iikiti\CMS\Content\SchemaEvolution\FieldMigrationOperation;
use iikiti\CMS\Content\SchemaEvolution\ImpactTokenSigner;
use PHPUnit\Framework\TestCase;

final class ImpactTokenSignerTest extends TestCase
{
	public function testSignAndVerifyValidToken(): void
	{
		$signer = new ImpactTokenSigner('test-secret-key-1234567890');
		$schema = [['name' => 'title_sub', 'type' => 'text']];
		$ops = FieldMigrationOperation::parseList([['type' => 'deprecate', 'field' => 'title_sub']]);
		$now = 1_700_000_000;

		$token = $signer->sign(42, 1, 3, $schema, $ops, 7, $now);

		self::assertTrue($signer->verify($token, 42, 1, 3, $schema, $ops, 7, $now + 60));
		self::assertFalse($signer->verify($token, 42, 1, 3, $schema, $ops, 7, $now + 1801), 'Expired token must fail');
		self::assertFalse($signer->verify($token, 42, 1, 4, $schema, $ops, 7, $now + 60), 'Version mismatch must fail');
		self::assertFalse($signer->verify($token, 42, 1, 3, $schema, $ops, 8, $now + 60), 'User mismatch must fail');
		self::assertFalse($signer->verify($token, 99, 1, 3, $schema, $ops, 7, $now + 60), 'CT ID mismatch must fail');
		self::assertFalse($signer->verify($token.'x', 42, 1, 3, $schema, $ops, 7, $now + 60), 'Tampered MAC must fail');
	}
}
