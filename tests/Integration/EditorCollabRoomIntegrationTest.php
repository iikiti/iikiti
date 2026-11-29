<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Integration;

use iikiti\CMS\Web\BlockEditor\Collaboration\CollabCspDirectiveContributor;
use iikiti\CMS\Web\BlockEditor\Collaboration\CollabTicketSigner;
use iikiti\CMS\Web\BlockEditor\Collaboration\RoomChannel;
use PHPUnit\Framework\TestCase;

final class EditorCollabRoomIntegrationTest extends TestCase
{
	public function testCollabTicketSignerRoundtripAndTamperRejection(): void
	{
		$signer = new CollabTicketSigner('super-secret-ikm-0123456789abcdef');
		$room = RoomChannel::for('template', 12, 3, 1, 'fr-FR');
		self::assertSame('room/1:template:12:3:fr-FR', $room);

		$issued = $signer->issue($room, 1, 42, 'Alice', '#2563eb', 3, 60);
		$claims = $signer->verify($issued['ticket']);
		self::assertIsArray($claims);
		self::assertSame($room, $claims['room']);
		self::assertSame('42', $claims['userId']);
		self::assertSame('Alice', $claims['displayName']);

		// Tampered signature must fail
		self::assertNull($signer->verify($issued['ticket'].'x'));

		// Expired ticket must fail
		$expired = $signer->issue($room, 1, 42, 'Alice', '#2563eb', 3, -10);
		self::assertNull($signer->verify($expired['ticket']));
	}

	public function testCollabCspDirectiveContributorEmitsConnectSrcForValidWsUrl(): void
	{
		$empty = new CollabCspDirectiveContributor(null);
		self::assertSame([], $empty->getDirectives('prod'));

		$valid = new CollabCspDirectiveContributor('wss://collab.example.com:8443/ws');
		self::assertSame(['connect-src' => ['wss://collab.example.com:8443']], $valid->getDirectives('prod'));

		$invalid = new CollabCspDirectiveContributor('https://not-ws.example.com');
		self::assertSame([], $invalid->getDirectives('prod'));
	}
}
