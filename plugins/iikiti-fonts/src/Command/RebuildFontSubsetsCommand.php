<?php

declare(strict_types=1);

namespace iikiti\Extension\Fonts\Command;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Storage\AssetStorageInterface;
use iikiti\Extension\Fonts\Entity\FontFamily;
use iikiti\Extension\Fonts\Repository\FontFamilyRepository;
use iikiti\Extension\Fonts\Service\Woff2Subsetter;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Rebuilds pre-split `unicode-range` WOFF2 subsets and clears cached per-page
 * exact subsets for self-hosted font families.
 */
#[AsCommand(
	name: 'iikiti:fonts:rebuild-subsets',
	description: 'Rebuilds unicode-range WOFF2 subsets and purges cached page-exact subsets for self-hosted fonts.',
)]
final class RebuildFontSubsetsCommand extends Command
{
	public function __construct(
		private readonly FontFamilyRepository $repository,
		private readonly EntityManagerInterface $em,
		private readonly AssetStorageInterface $storage,
		private readonly Woff2Subsetter $subsetter,
		private readonly AuditRecorder $audit,
	) {
		parent::__construct();
	}

	#[\Override]
	protected function configure(): void
	{
		$this->
			addOption('site', null, InputOption::VALUE_OPTIONAL, 'Restrict to a specific site ID')->
			addOption('family', null, InputOption::VALUE_OPTIONAL, 'Restrict to a specific font family ID or slug')->
			addOption('dry-run', null, InputOption::VALUE_NONE, 'List matching families without modifying subsets');
	}

	#[\Override]
	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$io = new SymfonyStyle($input, $output);
		$siteFilter = $input->getOption('site');
		$familyFilter = $input->getOption('family');
		$dryRun = (bool) $input->getOption('dry-run');

		if (!$dryRun && !$this->subsetter->isAvailable()) {
			$io->error('pyftsubset (fonttools) is not available on this host.');

			return Command::FAILURE;
		}

		$families = $this->repository->findAllFamilies();
		$processed = 0;

		foreach ($families as $family) {
			if (null !== $siteFilter && '' !== (string) $siteFilter) {
				$sid = (int) $siteFilter;
				if (FontFamily::SCOPE_SITE === $family->getScopeType() && $family->getScopeId() !== $sid) {
					continue;
				}
			}
			if (null !== $familyFilter && '' !== (string) $familyFilter) {
				$ff = (string) $familyFilter;
				if ($family->getSlug() !== $ff && (string) ($family->getId() ?? 0) !== $ff) {
					continue;
				}
			}

			if ($dryRun) {
				$io->writeln(sprintf('[dry-run] Would rebuild subsets for "%s" (#%d, %d variants)', $family->getFamilyName(), (int) ($family->getId() ?? 0), count($family->getVariants())));
				++$processed;
				continue;
			}

			$variants = $family->getVariants();
			foreach ($variants as $idx => $variant) {
				$fullKey = (string) ($variant['fullStorageKey'] ?? '');
				$sha256 = (string) ($variant['sha256'] ?? '');
				if ('' === $fullKey || '' === $sha256 || !$this->storage->exists($fullKey)) {
					continue;
				}

				$stream = $this->storage->readStream($fullKey);
				$bytes = stream_get_contents($stream);
				fclose($stream);
				if (false === $bytes || '' === $bytes) {
					continue;
				}

				$oldPageSubsets = is_array($variant['pageSubsets'] ?? null) ? $variant['pageSubsets'] : [];
				foreach ($oldPageSubsets as $ps) {
					if (is_array($ps) && is_string($ps['storageKey'] ?? null)) {
						try {
							$this->storage->delete($ps['storageKey']);
						} catch (\Throwable) {
							// Best-effort cleanup.
						}
					}
				}

				$newSubsets = $this->subsetter->generateUnicodeRangeSubsets($bytes, $sha256);
				$variants[$idx]['subsets'] = $newSubsets;
				$variants[$idx]['pageSubsets'] = [];
			}

			$family->setVariants($variants);
			$family->touchUpdatedAt();
			$familyId = (int) ($family->getId() ?? 0);
			$this->audit->record(
				summary: sprintf('Rebuilt WOFF2 subsets for font family "%s" via CLI', $family->getFamilyName()),
				action: 'font_reprocessed',
				objectType: 'font_family',
				objectId: $familyId > 0 ? $familyId : null,
				details: [
					'slug' => $family->getSlug(),
					'variantCount' => count($variants),
				],
				siteId: FontFamily::SCOPE_SITE === $family->getScopeType() ? $family->getScopeId() : 0,
				actorType: 'system',
			);
			++$processed;
		}

		if (!$dryRun && $processed > 0) {
			$this->em->flush();
			$this->repository->invalidateCaches();
		}

		$io->success(sprintf('%s %d font family record(s).', $dryRun ? 'Matched' : 'Rebuilt subsets for', $processed));

		return Command::SUCCESS;
	}
}
