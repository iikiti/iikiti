<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Integration;

use iikiti\CMS\Message\ProcessBatchItem;
use iikiti\CMS\Tests\Support\ContainerServiceTrait;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Bundle\FrameworkBundle\Test\MessengerAssertionsTrait;
use Symfony\Component\Messenger\BatchDispatcher;
use Symfony\Component\Messenger\MessageBusInterface;

final class MessengerBatchDispatchTest extends KernelTestCase
{
	use ContainerServiceTrait;

	use MessengerAssertionsTrait;

	public function testBatchDispatcherQueuesMessagesOnInMemoryBatchTransport(): void
	{
		self::bootKernel();

		/** @var MessageBusInterface $bus */
		$bus = self::getService(MessageBusInterface::class);
		$dispatcher = new BatchDispatcher($bus);
		$dispatcher->dispatch([
			new ProcessBatchItem('batch-item-1'),
			new ProcessBatchItem('batch-item-2'),
		]);

		self::assertQueuedMessageCount(2, 'batch_processing', ProcessBatchItem::class);
	}
}
