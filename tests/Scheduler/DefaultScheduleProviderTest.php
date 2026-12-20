<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Scheduler;

use iikiti\CMS\Batch\BatchScheduleRunner;
use iikiti\CMS\Message\CheckExpiringDigitalAssets;
use iikiti\CMS\Message\EnsureObjectPartitions;
use iikiti\CMS\Message\ProcessScheduledContent;
use iikiti\CMS\Message\ProcessScheduledReleases;
use iikiti\CMS\Message\RunDueBatchSchedules;
use iikiti\CMS\Notification\Message\ProcessNotificationDigestsMessage;
use iikiti\CMS\Notification\Message\PruneNotificationsMessage;
use iikiti\CMS\Scheduler\DefaultScheduleProvider;
use iikiti\CMS\Scheduler\SchedulerAdapterInterface;
use iikiti\CMS\Scheduler\SchedulerAdapterRegistry;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Scheduler\Generator\MessageContext;
use Symfony\Component\Scheduler\RecurringMessage;

final class DefaultScheduleProviderTest extends TestCase
{
	public function testRegistersRecurringMessagesWhenSymfonyAdapterIsSelected(): void
	{
		$registry = new SchedulerAdapterRegistry([$this->adapter('symfony')], 'symfony');
		$provider = new DefaultScheduleProvider($registry);

		$recurring = $provider->getSchedule()->getRecurringMessages();
		self::assertCount(7, $recurring);

		$now = new \DateTimeImmutable();
		$messageClasses = array_map(
			static function (RecurringMessage $item) use ($now): string {
				$messages = iterator_to_array($item->getMessages(new MessageContext('default', $item->getId(), $item->getTrigger(), $now)));

				return get_class($messages[0]);
			},
			$recurring,
		);
		self::assertSame([
			RunDueBatchSchedules::class,
			ProcessScheduledContent::class,
			ProcessScheduledReleases::class,
			CheckExpiringDigitalAssets::class,
			ProcessNotificationDigestsMessage::class,
			EnsureObjectPartitions::class,
			PruneNotificationsMessage::class,
		], $messageClasses);
	}

	public function testReturnsEmptyScheduleWhenNonSymfonyAdapterIsSelected(): void
	{
		$registry = new SchedulerAdapterRegistry([
			$this->adapter('symfony'),
			$this->adapter('external'),
		], 'external');
		$provider = new DefaultScheduleProvider($registry);

		self::assertSame([], $provider->getSchedule()->getRecurringMessages());
	}

	private function adapter(string $key): SchedulerAdapterInterface
	{
		return new class($key) implements SchedulerAdapterInterface {
			public function __construct(private readonly string $key)
			{
			}

			public function getKey(): string
			{
				return $this->key;
			}

			public function runDueSchedules(BatchScheduleRunner $runner): int
			{
				return 0;
			}
		};
	}
}
