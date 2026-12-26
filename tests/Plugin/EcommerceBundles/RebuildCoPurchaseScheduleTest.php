<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Plugin\EcommerceBundles;

use iikiti\CMS\Batch\BatchMessage;
use iikiti\CMS\Batch\BatchMessageContext;
use iikiti\Extension\EcommerceBundles\Schedule\RebuildCoPurchaseTaskProvider;
use PHPUnit\Framework\TestCase;

final class RebuildCoPurchaseScheduleTest extends TestCase
{
	public function testCreateMessagesFailsClosedWithoutPositiveSiteId(): void
	{
		$provider = new RebuildCoPurchaseTaskProvider();
		self::assertSame([], iterator_to_array($provider->createMessages([], null)));
		self::assertSame([], iterator_to_array($provider->createMessages([], 0)));
	}

	public function testCreateMessagesClampsLookbackAndEnforcesMinimumCustomers(): void
	{
		$provider = new RebuildCoPurchaseTaskProvider();
		$messages = iterator_to_array($provider->createMessages(['lookbackDays' => 5, 'minCustomers' => 1], 7));

		self::assertCount(1, $messages);
		self::assertInstanceOf(BatchMessage::class, $messages[0]);
		self::assertSame(RebuildCoPurchaseTaskProvider::MESSAGE_TYPE, $messages[0]->type);
		self::assertSame(7, $messages[0]->payload['siteId']);
		self::assertSame(30, $messages[0]->payload['lookbackDays']);
		self::assertSame(3, $messages[0]->payload['minCustomers']);
	}

	public function testValidateOptionsRejectsBelowPrivacyFloor(): void
	{
		$provider = new RebuildCoPurchaseTaskProvider();
		$this->expectException(\InvalidArgumentException::class);
		$provider->validateOptions(['minCustomers' => 2]);
	}
}
