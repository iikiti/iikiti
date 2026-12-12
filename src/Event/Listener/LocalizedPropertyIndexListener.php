<?php

declare(strict_types=1);

namespace iikiti\CMS\Event\Listener;

use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\PostFlushEventArgs;
use Doctrine\ORM\Event\PostPersistEventArgs;
use Doctrine\ORM\Event\PostUpdateEventArgs;
use Doctrine\ORM\Events;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\Application;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\ObjectProperty;
use iikiti\CMS\Service\LocalizedPropertyIndexUpdater;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Defers and deduplicates localized property index updates into `postFlush`.
 *
 * Only locale-relevant changes trigger site/application-scoped rebuilds, and
 * each postFlush batch executes inside a DBAL transaction so concurrent readers
 * never observe a half-rebuilt site context.
 */
#[AsDoctrineListener(event: Events::postPersist)]
#[AsDoctrineListener(event: Events::postUpdate)]
#[AsDoctrineListener(event: Events::postFlush)]
#[AsDoctrineListener(event: Events::onClear)]
final class LocalizedPropertyIndexListener implements ResetInterface
{
	/** @var array<int,true> */
	private array $pendingPropertyIds = [];

	/** @var array<int,true> */
	private array $pendingObjectIds = [];

	/** @var array<int,true> */
	private array $pendingSiteIds = [];

	/** @var array<int,true> */
	private array $pendingApplicationIds = [];

	/** @var array<int,true> */
	private array $newOwnerIds = [];

	public function __construct(
		private readonly LocalizedPropertyIndexUpdater $updater,
		private readonly LoggerInterface $logger = new NullLogger(),
	) {
	}

	public function postPersist(PostPersistEventArgs $event): void
	{
		$object = $event->getObject();
		if ($object instanceof ObjectProperty) {
			$this->recordPropertyChange($object, null, isInsert: true);
		} elseif ($object instanceof Site && null !== $object->getId()) {
			$siteId = (int) $object->getId();
			$this->newOwnerIds[$siteId] = true;
			$this->pendingSiteIds[$siteId] = true;
		} elseif ($object instanceof Application && null !== $object->getId()) {
			// A newly persisted Application has no linked sites yet.
			$this->newOwnerIds[(int) $object->getId()] = true;
		}
	}

	public function postUpdate(PostUpdateEventArgs $event): void
	{
		$object = $event->getObject();
		if ($object instanceof ObjectProperty) {
			$changeSet = $event->getObjectManager()->getUnitOfWork()->getEntityChangeSet($object);
			$oldValue = $changeSet['value'][0] ?? null;
			$this->recordPropertyChange($object, $oldValue, isInsert: false);

			return;
		}

		if (!$object instanceof DbObject || null === $object->getId()) {
			return;
		}

		$changes = $event->getObjectManager()->getUnitOfWork()->getEntityChangeSet($object);
		if (isset($changes['site']) || isset($changes['created_date'])) {
			$this->pendingObjectIds[(int) $object->getId()] = true;
		}
	}

	public function postFlush(PostFlushEventArgs $event): void
	{
		if (
			[] === $this->pendingPropertyIds &&
			[] === $this->pendingObjectIds &&
			[] === $this->pendingSiteIds &&
			[] === $this->pendingApplicationIds
		) {
			$this->newOwnerIds = [];

			return;
		}

		// Take-and-clear before processing so nested flushes cannot re-enter or double-process.
		$propertyIds = array_keys($this->pendingPropertyIds);
		$objectIds = array_keys($this->pendingObjectIds);
		$siteIds = array_keys($this->pendingSiteIds);
		$applicationIds = array_keys($this->pendingApplicationIds);
		$this->reset();

		$em = $event->getObjectManager();

		try {
			$em->getConnection()->transactional(function () use ($em, $propertyIds, $objectIds, $siteIds, $applicationIds): void {
				foreach ($propertyIds as $propertyId) {
					$property = $em->find(ObjectProperty::class, $propertyId);
					if ($property instanceof ObjectProperty) {
						$this->updater->refresh($property);
					}
				}

				foreach ($objectIds as $objectId) {
					$object = $em->find(DbObject::class, $objectId);
					if ($object instanceof DbObject) {
						$this->updater->refreshObject($object);
					}
				}

				foreach ($siteIds as $siteId) {
					$this->updater->rebuildSiteContext($siteId);
				}

				foreach ($applicationIds as $applicationId) {
					$this->updater->rebuildApplicationSites($applicationId);
				}
			});
		} catch (\Throwable $e) {
			$this->logger->error('Localized property index update failed: '.$e->getMessage(), [
				'exception' => $e,
			]);
		}
	}

	public function onClear(): void
	{
		$this->reset();
	}

	#[\Override]
	public function reset(): void
	{
		$this->pendingPropertyIds = [];
		$this->pendingObjectIds = [];
		$this->pendingSiteIds = [];
		$this->pendingApplicationIds = [];
		$this->newOwnerIds = [];
	}

	private function recordPropertyChange(ObjectProperty $property, mixed $oldValue, bool $isInsert): void
	{
		$owner = $property->getObject();
		$name = $property->getName();

		if ('configuration' === $name && $owner instanceof Site && null !== $owner->getId()) {
			$siteId = (int) $owner->getId();
			if (isset($this->newOwnerIds[$siteId])) {
				// Already queued for single site-context rebuild by postPersist(Site).
				return;
			}
			if ($this->localesConfigChanged($isInsert ? [] : $oldValue, $property->getValue())) {
				$this->pendingSiteIds[$siteId] = true;
			}

			return;
		}

		if ('configuration' === $name && $owner instanceof Application && null !== $owner->getId()) {
			$appId = (int) $owner->getId();
			if (isset($this->newOwnerIds[$appId])) {
				// New Application has no linked sites yet.
				return;
			}
			if ($this->localesConfigChanged($isInsert ? [] : $oldValue, $property->getValue())) {
				$this->pendingApplicationIds[$appId] = true;
			}

			return;
		}

		if ('application' === $name && $owner instanceof Site && null !== $owner->getId()) {
			$this->pendingSiteIds[(int) $owner->getId()] = true;

			return;
		}

		if ('locale_settings' === $name && $owner instanceof DbObject && null !== $owner->getId()) {
			$this->pendingObjectIds[(int) $owner->getId()] = true;

			return;
		}

		if (null !== $property->getId()) {
			$this->pendingPropertyIds[(int) $property->getId()] = true;
		}
	}

	private function localesConfigChanged(mixed $oldConfig, mixed $newConfig): bool
	{
		$oldLocales = is_array($oldConfig) ? ($oldConfig['locales'] ?? null) : null;
		$newLocales = is_array($newConfig) ? ($newConfig['locales'] ?? null) : null;

		return $oldLocales !== $newLocales;
	}
}
