<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\MessageHandler;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\UploadedDigitalAsset;
use iikiti\CMS\Event\DigitalAssetEvent;
use iikiti\CMS\Event\DigitalAssetEvents;
use iikiti\CMS\MessageHandler\CheckExpiringDigitalAssetsHandler;
use iikiti\CMS\Repository\DigitalAssetRepository;
use iikiti\CMS\Web\BlockEditor\Render\RenderedFragmentCache;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\TagAwareAdapter;
use Symfony\Component\Notifier\AdminRecipientsProviderInterface;
use Symfony\Component\Notifier\Notification\Notification;
use Symfony\Component\Notifier\NotifierInterface;
use Symfony\Component\Notifier\Recipient\Recipient;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

final class CheckExpiringDigitalAssetsHandlerTest extends TestCase
{
	public function testCheckNotifiesExpiringSoonAndEnforcesMakePrivateOnExpired(): void
	{
		$now = new \DateTimeImmutable('2026-07-01T10:00:00Z');

		$expiringAsset = new UploadedDigitalAsset('Expiring Stock', 'image/jpeg', str_repeat('a', 64));
		$this->assignId($expiringAsset, 10);
		$expiringAsset->setVisibility('public');
		$expiringAsset->setExpiresAt(new \DateTimeImmutable('2026-07-10T00:00:00Z'));
		$expiringAsset->setExpiryAction('alert');

		$expiredMakePrivate = new UploadedDigitalAsset('Expired Campaign', 'image/png', str_repeat('b', 64));
		$this->assignId($expiredMakePrivate, 20);
		$expiredMakePrivate->setVisibility('public');
		$expiredMakePrivate->setExpiresAt(new \DateTimeImmutable('2026-06-30T00:00:00Z'));
		$expiredMakePrivate->setExpiryAction('make_private');

		$expiredAlertOnly = new UploadedDigitalAsset('Expired Editorial', 'image/png', str_repeat('c', 64));
		$this->assignId($expiredAlertOnly, 30);
		$expiredAlertOnly->setVisibility('public');
		$expiredAlertOnly->setExpiresAt(new \DateTimeImmutable('2026-06-29T00:00:00Z'));
		$expiredAlertOnly->setExpiryAction('alert');

		$repo = $this->createStub(DigitalAssetRepository::class);
		$repo->method('findExpiringSoon')->willReturn([$expiringAsset]);
		$repo->method('findExpiredUnhandled')->willReturn([$expiredMakePrivate, $expiredAlertOnly]);

		$em = $this->createMock(EntityManagerInterface::class);
		$em->expects(self::once())->method('flush');

		$dispatchedExpiredIds = [];
		$dispatcher = $this->createMock(EventDispatcherInterface::class);
		$dispatcher->expects(self::exactly(2))->
			method('dispatch')->
			willReturnCallback(static function (object $event, ?string $name) use (&$dispatchedExpiredIds): object {
				self::assertInstanceOf(DigitalAssetEvent::class, $event);
				self::assertSame(DigitalAssetEvents::EXPIRED, $name);
				$dispatchedExpiredIds[] = $event->getAsset()->getId();

				return $event;
			});

		$recipient = new Recipient('admin@example.com');
		$adminRecipients = $this->createStub(AdminRecipientsProviderInterface::class);
		$adminRecipients->method('getAdminRecipients')->willReturn([$recipient]);

		$sentNotifications = [];
		$notifier = $this->createMock(NotifierInterface::class);
		$notifier->expects(self::exactly(3))
			->method('send')
			->with(self::isInstanceOf(Notification::class), self::identicalTo($recipient))
			->willReturnCallback(static function (Notification $notification) use (&$sentNotifications): void {
				$sentNotifications[] = [
					'subject' => $notification->getSubject(),
					'content' => $notification->getContent(),
					'channels' => $notification->getChannels($recipient = new Recipient('admin@example.com')),
					'importance' => $notification->getImportance(),
				];
			});

		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects(self::exactly(3))->method('warning');

		$cache = new RenderedFragmentCache(
			new TagAwareAdapter(new ArrayAdapter()),
			$em,
			$this->createStub(Security::class),
		);

		$audit = $this->createMock(AuditRecorder::class);
		$audit->expects(self::exactly(3))->method('record');

		$handler = new CheckExpiringDigitalAssetsHandler(
			entityManager: $em,
			assets: $repo,
			warningDays: 14,
			eventDispatcher: $dispatcher,
			renderedFragmentCache: $cache,
			auditRecorder: $audit,
			notifier: $notifier,
			logger: $logger,
			adminRecipients: $adminRecipients,
		);

		$summary = $handler->check($now);

		self::assertCount(3, $sentNotifications);
		self::assertSame('Digital asset license expiring soon: Expiring Stock', $sentNotifications[0]['subject']);
		self::assertStringContainsString('Asset #10 ("Expiring Stock")', $sentNotifications[0]['content']);
		self::assertSame(['email'], $sentNotifications[0]['channels']);
		self::assertSame(Notification::IMPORTANCE_MEDIUM, $sentNotifications[0]['importance']);

		self::assertSame('Digital asset license expired: Expired Campaign', $sentNotifications[1]['subject']);
		self::assertStringContainsString('Visibility has been switched to private.', $sentNotifications[1]['content']);
		self::assertSame(Notification::IMPORTANCE_HIGH, $sentNotifications[1]['importance']);

		self::assertSame('Digital asset license expired: Expired Editorial', $sentNotifications[2]['subject']);
		self::assertStringNotContainsString('Visibility has been switched to private.', $sentNotifications[2]['content']);
		self::assertSame(Notification::IMPORTANCE_HIGH, $sentNotifications[2]['importance']);

		self::assertSame(['notified' => 1, 'expired' => 2, 'madePrivate' => 1], $summary);
		self::assertSame($now, $expiringAsset->getExpiryNotifiedAt());
		self::assertNull($expiringAsset->getExpiredHandledAt());
		self::assertSame('public', $expiringAsset->getVisibility());

		self::assertSame($now, $expiredMakePrivate->getExpiredHandledAt());
		self::assertSame('private', $expiredMakePrivate->getVisibility());

		self::assertSame($now, $expiredAlertOnly->getExpiredHandledAt());
		self::assertSame('public', $expiredAlertOnly->getVisibility());

		self::assertSame([20, 30], $dispatchedExpiredIds);
	}

	public function testCheckDoesNotFlushWhenNothingIsDue(): void
	{
		$repo = $this->createStub(DigitalAssetRepository::class);
		$repo->method('findExpiringSoon')->willReturn([]);
		$repo->method('findExpiredUnhandled')->willReturn([]);

		$em = $this->createMock(EntityManagerInterface::class);
		$em->expects(self::never())->method('flush');

		$handler = new CheckExpiringDigitalAssetsHandler($em, $repo);
		$summary = $handler->check(new \DateTimeImmutable('2026-07-01T10:00:00Z'));

		self::assertSame(['notified' => 0, 'expired' => 0, 'madePrivate' => 0], $summary);
	}

	public function testCheckSkipsNotifierDispatchWhenNoAdminRecipientsAreConfigured(): void
	{
		$now = new \DateTimeImmutable('2026-07-01T10:00:00Z');
		$expiringAsset = new UploadedDigitalAsset('Expiring Stock', 'image/jpeg', str_repeat('d', 64));
		$this->assignId($expiringAsset, 40);
		$expiringAsset->setExpiresAt(new \DateTimeImmutable('2026-07-05T00:00:00Z'));

		$repo = $this->createStub(DigitalAssetRepository::class);
		$repo->method('findExpiringSoon')->willReturn([$expiringAsset]);
		$repo->method('findExpiredUnhandled')->willReturn([]);

		$em = $this->createStub(EntityManagerInterface::class);
		$adminRecipients = $this->createStub(AdminRecipientsProviderInterface::class);
		$adminRecipients->method('getAdminRecipients')->willReturn([]);

		$notifier = $this->createMock(NotifierInterface::class);
		$notifier->expects(self::never())->method('send');

		$handler = new CheckExpiringDigitalAssetsHandler(
			entityManager: $em,
			assets: $repo,
			notifier: $notifier,
			adminRecipients: $adminRecipients,
		);

		self::assertSame(['notified' => 1, 'expired' => 0, 'madePrivate' => 0], $handler->check($now));
	}

	public function testCheckLogsNotifierFailureAndFallsBackToNotifierAdminRecipientsProvider(): void
	{
		$now = new \DateTimeImmutable('2026-07-01T10:00:00Z');
		$expiredAlreadyPrivate = new UploadedDigitalAsset('Already Private', 'image/jpeg', str_repeat('e', 64));
		$this->assignId($expiredAlreadyPrivate, 50);
		$expiredAlreadyPrivate->setVisibility('private');
		$expiredAlreadyPrivate->setExpiresAt(new \DateTimeImmutable('2026-06-20T00:00:00Z'));
		$expiredAlreadyPrivate->setExpiryAction('make_private');

		$repo = $this->createStub(DigitalAssetRepository::class);
		$repo->method('findExpiringSoon')->willReturn([]);
		$repo->method('findExpiredUnhandled')->willReturn([$expiredAlreadyPrivate]);

		$em = $this->createMock(EntityManagerInterface::class);
		$em->expects(self::once())->method('flush');

		$recipient = new Recipient('fallback@example.com');
		$notifier = new class($recipient) implements NotifierInterface, AdminRecipientsProviderInterface {
			public int $calls = 0;

			public function __construct(private readonly Recipient $recipient)
			{
			}

			public function send(Notification $notification, \Symfony\Component\Notifier\Recipient\RecipientInterface ...$recipients): void
			{
				++$this->calls;
				throw new \RuntimeException('SMTP down');
			}

			public function getAdminRecipients(): array
			{
				return [$this->recipient];
			}
		};

		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects(self::exactly(2))->method('warning');

		$handler = new CheckExpiringDigitalAssetsHandler(
			entityManager: $em,
			assets: $repo,
			notifier: $notifier,
			logger: $logger,
			adminRecipients: null,
		);

		$summary = $handler->check($now);
		self::assertSame(1, $notifier->calls);
		self::assertSame(['notified' => 0, 'expired' => 1, 'madePrivate' => 0], $summary);
	}

	private function assignId(DbObject $object, int $id): void
	{
		$ref = new \ReflectionProperty(DbObject::class, 'id');
		$ref->setValue($object, $id);
	}
}
