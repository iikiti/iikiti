<?php

declare(strict_types=1);

namespace iikiti\CMS\Web\StaticExport;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\StaticExportTarget;
use iikiti\CMS\Entity\StaticExport\StaticExportBuild;
use iikiti\CMS\Repository\Object\SiteRepository;
use iikiti\CMS\Repository\Object\StaticExportTargetRepository;
use iikiti\CMS\Repository\StaticExport\StaticExportBuildRepository;
use iikiti\CMS\Value\IntranetSiteConfig;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class RunStaticExportHandler
{
	public function __construct(
		private StaticExportBuildRepository $builds,
		private StaticExportTargetRepository $targets,
		private SiteRepository $sites,
		private StaticSiteExporter $exporter,
		private JamstackDeployHookDispatcher $deployHooks,
		private EntityManagerInterface $entityManager,
		private ?AuditRecorder $auditRecorder = null,
	) {
	}

	public function __invoke(RunStaticExportMessage $message): void
	{
		$build = $this->builds->find($message->buildId);
		if (!$build instanceof StaticExportBuild || StaticExportBuild::STATUS_QUEUED !== $build->getStatus()) {
			return;
		}

		$site = $this->sites->find($message->siteId);
		$target = $this->targets->find($message->targetId, options: ['filterBySite' => false]);
		if (
			!$site instanceof Site ||
			!$target instanceof StaticExportTarget ||
			(string) $target->getSiteId() !== (string) $message->siteId ||
			!$target->isEnabled()
		) {
			$build->markSkipped('Site or export target is unavailable, mismatched, or disabled.');
			$this->entityManager->flush();

			return;
		}

		if (IntranetSiteConfig::fromSite($site)->isIntranetMode()) {
			$build->markSkipped('Static export is forbidden for intranet-mode sites.');
			$this->entityManager->flush();

			return;
		}

		$build->markRunning();
		$this->entityManager->flush();

		try {
			if (StaticExportTarget::MODE_JAMSTACK_WEBHOOK === $target->getMode()) {
				$this->deployHooks->dispatch($target, $message->siteId, $build->getAffectedPaths(), $target->getLocales());
				$build->markSucceeded(0, 0);
			} else {
				$result = $this->exporter->export(
					site: $site,
					buildId: $build->getId() ?? 0,
					outputDirOverride: $target->getOutputPath(),
					locales: $target->getLocales(),
					includeAssets: $target->includesAssets(),
					createArchive: $target->createsArchive(),
				);
				$build->markSucceeded(
					$result['pageCount'],
					$result['assetCount'],
					$result['archivePath'] ?? $result['outputDir'],
					$result['manifestSha256'],
				);
			}
			$this->entityManager->flush();

			$this->auditRecorder?->record(
				summary: sprintf('Completed static export build #%d for target "%s"', $build->getId() ?? 0, $target->getName()),
				action: 'static_export_triggered',
				objectType: 'StaticExportTarget',
				objectId: $target->getId(),
				details: [
					'build_id' => $build->getId(),
					'mode' => $target->getMode(),
					'provider' => $target->getProvider(),
					'page_count' => $build->getPageCount(),
				],
				actorType: 'system',
				siteId: $message->siteId,
			);
		} catch (\Throwable $exception) {
			$build->markFailed($exception->getMessage());
			$this->entityManager->flush();
		}
	}
}
