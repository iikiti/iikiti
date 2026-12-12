<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\SchemaEvolution;

use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Event\PostFlushEventArgs;
use Doctrine\ORM\Events;
use iikiti\CMS\Entity\Object\CustomContentEntry;
use iikiti\CMS\Entity\ObjectProperty;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Central Doctrine write guard that blocks mutations to CustomContentEntry rows
 * (and their ObjectProperty rows) while a schema migration lock is active for
 * that (siteId, contentTypeSlug).
 *
 * Handles both active-transaction (`pg_advisory_xact_lock_shared`) and
 * non-transaction (`pg_advisory_lock_shared` + `postFlush`/exception/terminate release)
 * flushes.
 */
#[AsDoctrineListener(event: Events::onFlush)]
#[AsDoctrineListener(event: Events::postFlush)]
final readonly class SchemaMigrationWriteGuard implements ResetInterface
{
	public function __construct(
		private SchemaWriteLock $writeLock,
	) {
	}

	public function onFlush(OnFlushEventArgs $args): void
	{
		if ($this->writeLock->isExecutorBypassActive()) {
			return;
		}

		$uow = $args->getObjectManager()->getUnitOfWork();
		/** @var array<string, array{siteId: int, slug: string}> $targets */
		$targets = [];

		$entities = array_merge(
			$uow->getScheduledEntityInsertions(),
			$uow->getScheduledEntityUpdates(),
			$uow->getScheduledEntityDeletions(),
		);

		foreach ($entities as $entity) {
			if ($entity instanceof CustomContentEntry) {
				$slug = $entity->getContentTypeSlug();
				if ('' !== $slug) {
					$siteId = (int) $entity->getSiteId();
					$targets[$siteId.':'.$slug] = ['siteId' => $siteId, 'slug' => $slug];
				}
			} elseif ($entity instanceof ObjectProperty) {
				$owner = $entity->getObject();
				if ($owner instanceof CustomContentEntry) {
					$slug = $owner->getContentTypeSlug();
					if ('' !== $slug) {
						$siteId = (int) $owner->getSiteId();
						$targets[$siteId.':'.$slug] = ['siteId' => $siteId, 'slug' => $slug];
					}
				}
			}
		}

		if ([] === $targets) {
			return;
		}

		ksort($targets);
		foreach ($targets as $target) {
			$this->writeLock->assertWritable($target['siteId'], $target['slug']);
		}
	}

	public function postFlush(PostFlushEventArgs $args): void
	{
		$this->writeLock->releaseSessionLocks();
	}

	#[AsEventListener(event: KernelEvents::EXCEPTION)]
	public function onKernelException(): void
	{
		$this->writeLock->releaseSessionLocks();
	}

	#[AsEventListener(event: KernelEvents::TERMINATE)]
	public function onKernelTerminate(): void
	{
		$this->writeLock->releaseSessionLocks();
	}

	#[AsEventListener(event: ConsoleEvents::ERROR)]
	public function onConsoleError(): void
	{
		$this->writeLock->releaseSessionLocks();
	}

	#[\Override]
	public function reset(): void
	{
		$this->writeLock->releaseSessionLocks();
	}
}
