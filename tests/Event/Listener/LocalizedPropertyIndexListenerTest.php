<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Event\Listener;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\PostFlushEventArgs;
use Doctrine\ORM\Event\PostPersistEventArgs;
use Doctrine\ORM\Event\PostUpdateEventArgs;
use Doctrine\ORM\UnitOfWork;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\Application;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\ObjectProperty;
use iikiti\CMS\Event\Listener\LocalizedPropertyIndexListener;
use iikiti\CMS\Service\LocalizedPropertyIndexUpdater;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;

final class LocalizedPropertyIndexListenerTest extends TestCase
{
	public function testNewApplicationIsNoOp(): void
	{
		$updater = $this->createMock(LocalizedPropertyIndexUpdater::class);
		$updater->expects(self::never())->method('rebuildAll');
		$updater->expects(self::never())->method('rebuildApplicationSites');
		$updater->expects(self::never())->method('rebuildSiteContext');
		$updater->expects(self::never())->method('refresh');

		$em = $this->createMockEm();
		$listener = new LocalizedPropertyIndexListener($updater);

		$app = new Application();
		$this->setId($app, 10);
		$listener->postPersist(new PostPersistEventArgs($app, $em));
		$listener->postFlush(new PostFlushEventArgs($em));
	}

	public function testNewSiteWithConfigurationTriggersSingleDeferredSiteRebuild(): void
	{
		$updater = $this->createMock(LocalizedPropertyIndexUpdater::class);
		$updater->expects(self::never())->method('rebuildAll');
		$updater->expects(self::once())->method('rebuildSiteContext')->with(42);
		$updater->expects(self::never())->method('refresh');

		$em = $this->createMockEm();
		$listener = new LocalizedPropertyIndexListener($updater);

		$site = new Site();
		$this->setId($site, 42);
		$prop = new ObjectProperty();
		$this->setPropertyId($prop, 100);
		$prop->setObject($site);
		$prop->setName('configuration');
		$prop->setValue(['locales' => ['default' => 'en-CA']]);

		$listener->postPersist(new PostPersistEventArgs($site, $em));
		$listener->postPersist(new PostPersistEventArgs($prop, $em));
		$listener->postFlush(new PostFlushEventArgs($em));
	}

	public function testApplicationConfigurationChangeWithoutLocaleDeltaIsNoOp(): void
	{
		$updater = $this->createMock(LocalizedPropertyIndexUpdater::class);
		$updater->expects(self::never())->method('rebuildAll');
		$updater->expects(self::never())->method('rebuildApplicationSites');

		$app = new Application();
		$this->setId($app, 7);
		$prop = new ObjectProperty();
		$this->setPropertyId($prop, 200);
		$prop->setObject($app);
		$prop->setName('configuration');
		$prop->setValue(['locales' => ['default' => 'en-US'], 'plugins' => ['a' => true]]);

		$em = $this->createMockEm([
			spl_object_id($prop) => [
				'value' => [
					['locales' => ['default' => 'en-US'], 'plugins' => []],
					['locales' => ['default' => 'en-US'], 'plugins' => ['a' => true]],
				],
			],
		]);

		$listener = new LocalizedPropertyIndexListener($updater);
		$listener->postUpdate(new PostUpdateEventArgs($prop, $em));
		$listener->postFlush(new PostFlushEventArgs($em));
	}

	public function testApplicationConfigurationLocaleChangeRebuildsOnlyThatApplicationSites(): void
	{
		$updater = $this->createMock(LocalizedPropertyIndexUpdater::class);
		$updater->expects(self::never())->method('rebuildAll');
		$updater->expects(self::once())->method('rebuildApplicationSites')->with(7);

		$app = new Application();
		$this->setId($app, 7);
		$prop = new ObjectProperty();
		$this->setPropertyId($prop, 201);
		$prop->setObject($app);
		$prop->setName('configuration');
		$prop->setValue(['locales' => ['default' => 'fr-CA']]);

		$em = $this->createMockEm([
			spl_object_id($prop) => [
				'value' => [
					['locales' => ['default' => 'en-US']],
					['locales' => ['default' => 'fr-CA']],
				],
			],
		]);

		$listener = new LocalizedPropertyIndexListener($updater);
		$listener->postUpdate(new PostUpdateEventArgs($prop, $em));
		$listener->postFlush(new PostFlushEventArgs($em));
	}

	public function testSiteApplicationLinkChangeTriggersSiteContextRebuild(): void
	{
		$updater = $this->createMock(LocalizedPropertyIndexUpdater::class);
		$updater->expects(self::once())->method('rebuildSiteContext')->with(55);

		$site = new Site();
		$this->setId($site, 55);
		$prop = new ObjectProperty();
		$this->setPropertyId($prop, 300);
		$prop->setObject($site);
		$prop->setName('application');
		$prop->setValue(9);

		$em = $this->createMockEm([
			spl_object_id($prop) => ['value' => [7, 9]],
		]);

		$listener = new LocalizedPropertyIndexListener($updater);
		$listener->postUpdate(new PostUpdateEventArgs($prop, $em));
		$listener->postFlush(new PostFlushEventArgs($em));
	}

	public function testFailureInPostFlushIsLoggedAndSwallowed(): void
	{
		$updater = $this->createMock(LocalizedPropertyIndexUpdater::class);
		$updater->expects(self::once())->method('rebuildSiteContext')->willThrowException(new \RuntimeException('db boom'));

		$logs = [];
		$logger = new class($logs) extends AbstractLogger {
			/** @param list<string> $logs */
			public function __construct(public array &$logs)
			{
			}

			public function log($level, string|\Stringable $message, array $context = []): void
			{
				$this->logs[] = (string) $message;
			}
		};

		$em = $this->createMockEm();
		$listener = new LocalizedPropertyIndexListener($updater, $logger);

		$site = new Site();
		$this->setId($site, 88);
		$listener->postPersist(new PostPersistEventArgs($site, $em));
		$listener->postFlush(new PostFlushEventArgs($em));

		self::assertCount(1, $logs);
		self::assertStringContainsString('db boom', $logs[0]);
	}

	public function testOnClearAndResetDiscardPendingWork(): void
	{
		$updater = $this->createMock(LocalizedPropertyIndexUpdater::class);
		$updater->expects(self::never())->method('rebuildSiteContext');

		$em = $this->createMockEm();
		$listener = new LocalizedPropertyIndexListener($updater);

		$site = new Site();
		$this->setId($site, 99);
		$listener->postPersist(new PostPersistEventArgs($site, $em));
		$listener->onClear();
		$listener->postFlush(new PostFlushEventArgs($em));

		$listener->postPersist(new PostPersistEventArgs($site, $em));
		$listener->reset();
		$listener->postFlush(new PostFlushEventArgs($em));
	}

	/**
	 * @param array<int, array<string, array{0:mixed,1:mixed}>> $changeSets
	 */
	private function createMockEm(array $changeSets = []): EntityManagerInterface
	{
		$uow = self::createStub(UnitOfWork::class);
		$uow->method('getEntityChangeSet')->willReturnCallback(static fn (object $entity): array => $changeSets[spl_object_id($entity)] ?? []);

		$conn = self::createStub(Connection::class);
		$conn->method('transactional')->willReturnCallback(static fn (callable $fn): mixed => $fn($conn));

		$em = self::createStub(EntityManagerInterface::class);
		$em->method('getUnitOfWork')->willReturn($uow);
		$em->method('getConnection')->willReturn($conn);

		return $em;
	}

	private function setId(DbObject $object, int $id): void
	{
		new \ReflectionProperty(DbObject::class, 'id')->setValue($object, $id);
	}

	private function setPropertyId(ObjectProperty $property, int $id): void
	{
		new \ReflectionProperty(ObjectProperty::class, 'id')->setValue($property, $id);
	}
}
