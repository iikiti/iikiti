<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Communications;

use iikiti\Extension\Communications\Service\EmailHasher;
use iikiti\Extension\Communications\Service\TokenSigner;
use PHPUnit\Framework\TestCase;

final class TokenSignerAndEmailHasherTest extends TestCase
{
	public function testEmailHasherIsDeterministicAndCaseInsensitive(): void
	{
		$hasher = new EmailHasher('test-secret-key');
		$h1 = $hasher->hash('Alice@Example.COM ');
		$h2 = $hasher->hash('alice@example.com');

		self::assertSame($h1, $h2);
		self::assertStringStartsWith('v1:', $h1);
		self::assertNotSame($h1, $hasher->hash('bob@example.com'));
	}

	public function testTokenSignerEnforcesPurposeExpiryAndIntegrity(): void
	{
		$signer = new TokenSigner('test-secret-key');
		$now = 1_700_000_000;
		$token = $signer->sign('confirm', ['sub' => 42, 'list' => 7], 300, $now);

		$valid = $signer->verify('confirm', $token, $now + 100);
		self::assertNotNull($valid);
		self::assertSame(42, $valid['sub']);
		self::assertSame(7, $valid['list']);

		// Wrong purpose rejected
		self::assertNull($signer->verify('unsubscribe', $token, $now + 100));

		// Expired token rejected
		self::assertNull($signer->verify('confirm', $token, $now + 301));

		// Tampered token rejected
		self::assertNull($signer->verify('confirm', $token.'x', $now + 100));
	}
}
