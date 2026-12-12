<?php

declare(strict_types=1);

namespace iikiti\Extension\ContentHealth\Scheduler;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Repository\Object\SiteRepository;
use iikiti\Extension\ContentHealth\Entity\ContentHealthLinkScan;
use iikiti\Extension\ContentHealth\Message\RunLinkScanMessage;
use iikiti\Extension\ContentHealth\Service\ContentHealthSettings;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Scheduler\Attribute\AsPeriodicTask;

#[AsPeriodicTask('1 hour', schedule: 'default')]
final readonly class ContentHealthLinkScanTask
{
	public function __construct(
		private SiteRepository $sites,
		private PluginActivationChecker $activationChecker,
		private ContentHealthSettings $settings,
		private EntityManagerInterface $entityManager,
		private MessageBusInterface $messageBus,
	) {
	}

	public function __invoke(): void
	{
		$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
		foreach ($this->sites->findAll() as $site) {
			if (null === $site->getId()) {
				continue;
			}
			$siteId = (int) $site->getId();
			if (!$this->activationChecker->isActiveForSite(ContentHealthSettings::PLUGIN_SLUG, $site)) {
				continue;
			}
			$cfg = $this->settings->forSite($site);
			if (!$cfg['link_scanner_enabled']) {
				continue;
			}

			$lastScan = $this->entityManager->getRepository(ContentHealthLinkScan::class)->findOneBy(
				['siteId' => $siteId],
				['createdAt' => 'DESC'],
			);
			if ($lastScan instanceof ContentHealthLinkScan) {
				$nextAllowed = $lastScan->getCreatedAt()->modify(sprintf('+%d hours', $cfg['scan_interval_hours']));
				if ($nextAllowed > $now) {
					continue;
				}
			}

			$this->messageBus->dispatch(new RunLinkScanMessage($siteId, 'scheduled'));
		}
	}
}
