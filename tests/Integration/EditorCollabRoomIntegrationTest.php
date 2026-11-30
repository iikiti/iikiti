<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Integration;

use iikiti\CMS\Controller\Api\Editor\EditorRoomController;
use iikiti\CMS\Web\BlockEditor\Collaboration\CollabTicketSigner;
use iikiti\CMS\Web\BlockEditor\Collaboration\PresenceStore;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class EditorCollabRoomIntegrationTest extends KernelTestCase
{
	public function testCollabServicesAreWiredAndIssueVerifiableTickets(): void
	{
		self::bootKernel();
		$container = self::getContainer();

		$controller = $container->get(EditorRoomController::class);
		self::assertInstanceOf(EditorRoomController::class, $controller);

		$presence = $container->get(PresenceStore::class);
		self::assertInstanceOf(PresenceStore::class, $presence);

		$signer = $container->get(CollabTicketSigner::class);
		self::assertInstanceOf(CollabTicketSigner::class, $signer);

		$issued = $signer->issue('room/1:template:5:2', 1, 7, 'Tester', '#2563eb', 2);
		$claims = $signer->verify($issued['ticket']);
		self::assertNotNull($claims);
		self::assertSame('room/1:template:5:2', $claims['room']);
		self::assertSame('7', $claims['userId']);
	}
}
