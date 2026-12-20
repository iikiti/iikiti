<?php

declare(strict_types=1);

namespace iikiti\CMS\Scheduler;

use iikiti\CMS\Message\CheckExpiringDigitalAssets;
use iikiti\CMS\Message\EnsureObjectPartitions;
use iikiti\CMS\Message\ProcessScheduledContent;
use iikiti\CMS\Message\ProcessScheduledReleases;
use iikiti\CMS\Message\RunDueBatchSchedules;
use iikiti\CMS\Notification\Message\ProcessNotificationDigestsMessage;
use iikiti\CMS\Notification\Message\PruneNotificationsMessage;
use Symfony\Component\Scheduler\Attribute\AsSchedule;
use Symfony\Component\Scheduler\RecurringMessage;
use Symfony\Component\Scheduler\Schedule;
use Symfony\Component\Scheduler\ScheduleProviderInterface;

#[AsSchedule('default')]
final class DefaultScheduleProvider implements ScheduleProviderInterface
{
	public function __construct(private readonly SchedulerAdapterRegistry $adapters)
	{
	}

	public function getSchedule(): Schedule
	{
		$schedule = new Schedule();
		if ('symfony' === $this->adapters->getSelectedKey()) {
			$schedule->add(RecurringMessage::every('1 minute', new RunDueBatchSchedules()));
			$schedule->add(RecurringMessage::every('1 minute', new ProcessScheduledContent()));
			$schedule->add(RecurringMessage::every('1 minute', new ProcessScheduledReleases()));
			$schedule->add(RecurringMessage::every('1 hour', new CheckExpiringDigitalAssets()));
			$schedule->add(RecurringMessage::every('1 hour', new ProcessNotificationDigestsMessage()));
			$schedule->add(RecurringMessage::every('1 day', new EnsureObjectPartitions()));
			$schedule->add(RecurringMessage::every('1 day', new PruneNotificationsMessage()));
		}

		return $schedule;
	}
}
