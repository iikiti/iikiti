<?php

declare(strict_types=1);

namespace iikiti\Extension\ContentHealth\Scheduler;

use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Repository\Object\SiteRepository;
use iikiti\Extension\ContentHealth\Entity\ContentHealthConsentDriftScan;
use iikiti\Extension\ContentHealth\Message\RunConsentDriftScanMessage;
use iikiti\Extension\ContentHealth\Service\ContentHealthSettings;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Scheduler\Attribute\AsPeriodicTask;

#[AsPeriodicTask('1 day', schedule: 'default')]
final readonly class ContentHealthConsentDriftTask
{
	public function __construct(
		private SiteRepository $sites,
		private PluginActivationChecker $activationChecker,
		private ContentHealthSettings $settings,
		private MessageBusInterface $messageBus,
	) {
	}

	public function __invoke(): void
	{
		foreach ($this->sites->findAll() as $site) {
			$siteId = (int) ($site->getId() ?? 0);
			if ($siteId <= 0) {
				continue;
			}
			if (!$this->activationChecker->isActiveForSite(ContentHealthSettings::PLUGIN_SLUG, $site)) {
				continue;
			}
			$cfg = $this->settings->forSite($site);
			if (!$cfg['drift_enabled']) {
				continue;
			}

			$this->messageBus->dispatch(new RunConsentDriftScanMessage(
				siteId: $siteId,
				triggerType: ContentHealthConsentDriftScan::TRIGGER_SCHEDULED,
				forceHeadless: false,
			));
		}
	}
}
