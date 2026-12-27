<?php

declare(strict_types=1);

namespace iikiti\CMS\Transfer\ChangeSet;

use Doctrine\DBAL\Connection;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Profiler\ProfilerTimer;
use iikiti\CMS\Service\DatabaseCacheManager;
use iikiti\CMS\Transfer\Config\ApplyContext;
use iikiti\CMS\Transfer\Config\ConfigCodecRegistry;
use Symfony\Component\Lock\LockFactory;

/**
 * Applies a planned `ChangeSet` under a cross-host lock (`iikiti.config.apply`)
 * inside a single outer DB transaction for transaction-safe codecs, recording
 * dual-hash baselines and audit events.
 */
final class ChangeSetApplier
{
	public function __construct(
		private readonly Connection $connection,
		private readonly ConfigCodecRegistry $codecs,
		private readonly ConfigSyncStateStore $stateStore,
		private readonly LockFactory $lockFactory,
		private readonly ?DatabaseCacheManager $cacheManager = null,
		private readonly ?AuditRecorder $auditRecorder = null,
		private readonly ?ProfilerTimer $profiler = null,
	) {
	}

	/**
	 * @return array{applied: int, deleted: int, skipped: int, conflicts: int}
	 */
	public function apply(
		ChangeSet $changeSet,
		ApplyContext $context,
		string $onConflict = 'abort',
	): array {
		if ($changeSet->hasConflicts() && 'abort' === $onConflict) {
			throw new \RuntimeException(sprintf('Refusing to apply ChangeSet: %d conflict(s) detected.', count($changeSet->conflicts())));
		}
		if ($changeSet->hasDestructive() && !$context->allowDelete) {
			throw new \RuntimeException('Refusing to apply destructive deletions without --allow-delete.');
		}
		if ($changeSet->hasBreaking() && !$context->allowBreaking) {
			throw new \RuntimeException('Refusing to apply breaking schema changes without --allow-breaking.');
		}

		if ($context->dryRun) {
			return [
				'applied' => 0,
				'deleted' => 0,
				'skipped' => count($changeSet->items),
				'conflicts' => count($changeSet->conflicts()),
			];
		}

		$lock = $this->lockFactory->createLock('iikiti.config.apply', 300.0);
		if (!$lock->acquire()) {
			throw new \RuntimeException('Another config apply operation is currently in progress.');
		}

		$applied = 0;
		$deleted = 0;
		$skipped = 0;

		try {
			$run = function () use ($changeSet, $context, $onConflict, &$applied, &$deleted, &$skipped): void {
				$this->connection->beginTransaction();
				try {
					foreach ($changeSet->items as $item) {
						$shouldApply = match ($item->action) {
							ChangeAction::CREATE, ChangeAction::UPDATE => true,
							ChangeAction::CONFLICT => 'source' === $onConflict,
							default => false,
						};

						$isSourceWinsDeleteConflict = ChangeAction::CONFLICT === $item->action &&
							$item->destructive &&
							'source' === $onConflict &&
							null === $item->sourceItem;

						if ((ChangeAction::DELETE === $item->action || $isSourceWinsDeleteConflict) && $context->allowDelete) {
							$codec = $this->codecs->require($item->ref->type);
							$codec->delete($item->ref, $context);
							$this->stateStore->delete($changeSet->sourceLabel, $item->ref->type, $item->ref->key);
							++$deleted;
							continue;
						}

						if (!$shouldApply || null === $item->sourceItem) {
							++$skipped;
							continue;
						}

						$codec = $this->codecs->require($item->ref->type);
						$codec->apply($item->sourceItem, $context);
						$postApply = $codec->findAndNormalize($item->ref);
						$targetHash = null !== $postApply ? $postApply->hash : $item->sourceItem->hash;
						$this->stateStore->record(
							$changeSet->sourceLabel,
							$item->ref->type,
							$item->ref->key,
							$item->sourceItem->hash,
							$targetHash,
							$context->actorId,
						);
						++$applied;
					}

					$this->connection->commit();
				} catch (\Throwable $e) {
					if ($this->connection->isTransactionActive()) {
						$this->connection->rollBack();
					}
					throw $e;
				}
			};

			if (null !== $this->profiler) {
				$this->profiler->measure('iikiti.config.apply', $run, 'transfer');
			} else {
				$run();
			}

			if ($applied > 0 || $deleted > 0) {
				$this->cacheManager?->bumpGeneration('iikiti\\CMS\\Entity\\DbObject');
				$this->auditRecorder?->record(
					sprintf('Applied config ChangeSet from "%s" (%d applied, %d deleted, %d skipped).', $changeSet->sourceLabel, $applied, $deleted, $skipped),
					$deleted > 0 && 0 === $applied ? 'config_delete' : 'config_apply',
					'config_sync_state',
					null,
					null,
					['applied' => $applied, 'deleted' => $deleted, 'skipped' => $skipped],
					['source_label' => $changeSet->sourceLabel],
					null,
					'system' === $context->actorId ? 'system' : 'user',
				);
			}
		} finally {
			$lock->release();
		}

		return [
			'applied' => $applied,
			'deleted' => $deleted,
			'skipped' => $skipped,
			'conflicts' => count($changeSet->conflicts()),
		];
	}
}
