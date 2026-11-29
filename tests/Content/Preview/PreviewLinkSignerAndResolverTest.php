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

		self::assertTrue($signer->verify($link, (int) $query['_expiration'], (string) $query['_hash'], $now->getTimestamp()));
		self::assertFalse($signer->verify($link, (int) $query['_expiration'] + 1, (string) $query['_hash'], $now->getTimestamp()));
		self::assertFalse($signer->verify($link, (int) $query['_expiration'], 'tampered-hash', $now->getTimestamp()));
		self::assertFalse($signer->verify($link, (int) $query['_expiration'], (string) $query['_hash'], $expires->getTimestamp() + 10));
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

		self::assertFalse($signer->verify($rotatedSaltLink, (int) $query['_expiration'], (string) $query['_hash'], $now->getTimestamp()));
	}
}
