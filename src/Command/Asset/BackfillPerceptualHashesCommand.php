<?php

declare(strict_types=1);

namespace iikiti\CMS\Command\Asset;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\DigitalAsset\PerceptualHash\PerceptualHashEncoder;
use iikiti\CMS\Entity\Object\UploadedDigitalAsset;
use iikiti\CMS\Storage\AssetStorageInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
	name: 'iikiti:asset:perceptual-hash:backfill',
	description: 'Compute and backfill dHash and pHash perceptual digests for uploaded image assets.',
)]
final class BackfillPerceptualHashesCommand extends Command
{
	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly AssetStorageInterface $storage,
		private readonly PerceptualHashEncoder $encoder,
		private readonly ?AuditRecorder $auditRecorder = null,
	) {
		parent::__construct();
	}

	protected function configure(): void
	{
		$this->
			addOption('batch-size', null, InputOption::VALUE_REQUIRED, 'Number of assets to flush per batch', '50')->
			addOption('force', null, InputOption::VALUE_NONE, 'Recompute hashes even for images that already have both digests')->
			addOption('dry-run', null, InputOption::VALUE_NONE, 'Report how many assets would be processed without persisting changes');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$io = new SymfonyStyle($input, $output);
		$rawBatch = (string) $input->getOption('batch-size');
		$batchSize = max(1, min(500, ctype_digit($rawBatch) ? (int) $rawBatch : 50));
		$force = true === $input->getOption('force');
		$dryRun = true === $input->getOption('dry-run');

		$lastId = 0;
		$processed = 0;
		$updated = 0;
		$failed = 0;

		do {
			$qb = $this->entityManager->createQueryBuilder()->
				select('asset')->
				from(UploadedDigitalAsset::class, 'asset')->
				where('asset.id > :lastId')->
				andWhere("asset.mimeType LIKE 'image/%'")->
				andWhere('asset.storageKey IS NOT NULL')->
				setParameter('lastId', $lastId)->
				orderBy('asset.id', 'ASC')->
				setMaxResults($batchSize);

			if (!$force) {
				$qb->andWhere('(asset.dhash IS NULL OR asset.phash IS NULL)');
			}

			/** @var list<UploadedDigitalAsset> $batch */
			$batch = $qb->getQuery()->getResult();
			if ([] === $batch) {
				break;
			}

			foreach ($batch as $asset) {
				$id = (int) $asset->getId();
				if ($id > $lastId) {
					$lastId = $id;
				}
				++$processed;

				if ($dryRun) {
					continue;
				}

				$storageKey = $asset->getStorageKey();
				if (null === $storageKey) {
					++$failed;
					continue;
				}

				$ext = pathinfo($storageKey, PATHINFO_EXTENSION);
				try {
					$local = $this->storage->materializeToLocalTemp($storageKey, '' !== $ext ? $ext : null);
					try {
						$result = $this->encoder->encodeFromFile($local->path);
						if (null === $result) {
							++$failed;
							continue;
						}
						$asset->setDhash($result->dhash);
						$asset->setPhash($result->phash);
						++$updated;
					} finally {
						$local->cleanup();
					}
				} catch (\Throwable) {
					++$failed;
				}
			}

			if (!$dryRun) {
				$this->entityManager->flush();
			}
			$this->entityManager->clear();
		} while (count($batch) === $batchSize);

		if (!$dryRun) {
			$this->auditRecorder?->record(
				sprintf('Backfilled perceptual hashes for %d image asset(s) (%d failed, %d scanned).', $updated, $failed, $processed),
				'digital_asset_phash_backfill',
				'digital_asset',
				null,
				[],
				['processed' => $processed, 'updated' => $updated, 'failed' => $failed, 'force' => $force],
				actorType: 'system',
			);
		}

		$io->success(sprintf(
			'%s %d image asset(s); %d updated, %d failed.',
			$dryRun ? 'Dry-run scanned' : 'Processed',
			$processed,
			$updated,
			$failed,
		));

		return Command::SUCCESS;
	}
}
