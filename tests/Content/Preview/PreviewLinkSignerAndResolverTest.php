<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Content\Preview;

use iikiti\CMS\Content\Preview\PreviewLinkSigner;
use iikiti\CMS\Entity\Content\ContentPreviewLink;
use PHPUnit\Framework\TestCase;

final class PreviewLinkSignerAndResolverTest extends TestCase
{
	public function testSignAndVerifyRoundTripAndTamperRejection(): void
	{
		$signer = new PreviewLinkSigner('primary-secret-key-at-least-32-chars!!');

		$now = new \DateTimeImmutable('2026-11-29T12:00:00Z');
		$expires = $now->modify('+1 hour');
		$link = new ContentPreviewLink(
			tokenId: str_repeat('a', 32),
			siteId: 1,
			objectType: 'page',
			objectId: 42,
			mode: 'draft',
			expiresAt: $expires,
			stateSalt: str_repeat('s', 32),
			label: 'Stakeholder check',
			createdByUserId: 1,
		);

		$url = $signer->sign($link);
		parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

		self::assertArrayHasKey('_expiration', $query);
		self::assertArrayHasKey('_hash', $query);
		self::assertIsString($query['_hash']);
		$exp = is_scalar($query['_expiration']) ? (int) $query['_expiration'] : 0;

		self::assertTrue($signer->verify($link, $exp, $query['_hash'], $now->getTimestamp()));
		self::assertFalse($signer->verify($link, $exp + 1, $query['_hash'], $now->getTimestamp()));
		self::assertFalse($signer->verify($link, $exp, 'tampered-hash', $now->getTimestamp()));
		self::assertFalse($signer->verify($link, $exp, $query['_hash'], $expires->getTimestamp() + 10));
	}

	public function testStateSaltChangeInvalidatesExistingSignature(): void
	{
		$signer = new PreviewLinkSigner('primary-secret-key-at-least-32-chars!!');
		$now = new \DateTimeImmutable('2026-11-29T12:00:00Z');
		$expires = $now->modify('+3 hours');

		$link = new ContentPreviewLink(
			tokenId: str_repeat('b', 32),
			siteId: 1,
			objectType: 'page',
			objectId: 7,
			mode: 'scheduled',
			expiresAt: $expires,
			stateSalt: str_repeat('1', 32),
			previewAt: $now->modify('+2 days'),
			createdByUserId: 1,
		);

		$url = $signer->sign($link);
		parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

		$rotatedSaltLink = new ContentPreviewLink(
			tokenId: str_repeat('b', 32),
			siteId: 1,
			objectType: 'page',
			objectId: 7,
			mode: 'scheduled',
			expiresAt: $expires,
			stateSalt: str_repeat('2', 32),
			previewAt: $now->modify('+2 days'),
			createdByUserId: 1,
		);

		self::assertIsString($query['_hash'] ?? null);
		$exp = is_scalar($query['_expiration'] ?? null) ? (int) $query['_expiration'] : 0;
		self::assertFalse($signer->verify($rotatedSaltLink, $exp, $query['_hash'], $now->getTimestamp()));
	}
}
