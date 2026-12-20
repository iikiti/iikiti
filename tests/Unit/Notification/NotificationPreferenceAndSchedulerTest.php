<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Notification;

use iikiti\CMS\Entity\Notification\UserNotificationPreference;
use iikiti\CMS\Notification\CoreNotificationCategoryProvider;
use iikiti\CMS\Notification\Digest\NotificationDigestScheduler;
use iikiti\CMS\Notification\NotificationCadence;
use iikiti\CMS\Notification\NotificationCategoryRegistry;
use iikiti\CMS\Notification\NotificationPreferenceResolver;
use iikiti\CMS\Notification\NotificationUnreadCache;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

final class NotificationPreferenceAndSchedulerTest extends TestCase
{
	public function testPreferenceFallbackChain(): void
	{
		$registry = new NotificationCategoryRegistry([new CoreNotificationCategoryProvider()]);
		$resolver = new NotificationPreferenceResolver($registry);

		$prefs = $resolver->indexPreferences([
			new UserNotificationPreference(userId: 10, siteId: 0, category: '*', channel: 'email', cadence: NotificationCadence::Weekly, digestHourLocal: 8, digestDayOfWeek: 5),
			new UserNotificationPreference(userId: 10, siteId: 2, category: 'workflow.task_assigned', channel: 'email', cadence: NotificationCadence::Daily, digestHourLocal: 7, digestDayOfWeek: 1),
		]);

		$specific = $resolver->resolve(10, 2, 'workflow.task_assigned', 'email', $prefs);
		self::assertSame(NotificationCadence::Daily, $specific['cadence']);
		self::assertSame(7, $specific['digestHourLocal']);

		$wildcard = $resolver->resolve(10, 1, 'workflow.completed', 'email', $prefs);
		self::assertSame(NotificationCadence::Weekly, $wildcard['cadence']);
		self::assertSame(8, $wildcard['digestHourLocal']);
		self::assertSame(5, $wildcard['digestDayOfWeek']);

		$defaultInApp = $resolver->resolve(99, 1, 'workflow.task_assigned', 'in_app', $prefs);
		self::assertSame(NotificationCadence::Instant, $defaultInApp['cadence']);
	}

	public function testDigestSchedulerRespectsUserTimezone(): void
	{
		$scheduler = new NotificationDigestScheduler();
		$ny = new \DateTimeZone('America/New_York');
		$nowUtc = new \DateTimeImmutable('2026-12-20 13:00:00', new \DateTimeZone('UTC')); // 08:00 EST

		$sameDay = $scheduler->nextScheduledFor('daily', 9, 1, $ny, $nowUtc);
		self::assertSame('2026-12-20 14:00:00', $sameDay->format('Y-m-d H:i:s'));

		$nextDay = $scheduler->nextScheduledFor('daily', 7, 1, $ny, $nowUtc);
		self::assertSame('2026-12-21 12:00:00', $nextDay->format('Y-m-d H:i:s'));

		$weekly = $scheduler->nextScheduledFor('weekly', 9, 1, $ny, $nowUtc); // Sunday -> Monday
		self::assertSame('2026-12-21 14:00:00', $weekly->format('Y-m-d H:i:s'));
	}

	public function testUnreadCacheFirstBumpAdvancesFromZeroToOne(): void
	{
		$cache = new NotificationUnreadCache(new ArrayAdapter());
		self::assertSame(0, $cache->getRevision(42));
		self::assertSame(1, $cache->bump(42));
		self::assertSame(1, $cache->getRevision(42));
		self::assertSame(2, $cache->bump(42));
	}
}
