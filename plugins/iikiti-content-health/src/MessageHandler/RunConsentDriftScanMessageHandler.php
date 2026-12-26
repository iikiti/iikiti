<?php

declare(strict_types=1);

namespace iikiti\Extension\ContentHealth\MessageHandler;

use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Repository\Object\SiteRepository;
use iikiti\Extension\ContentHealth\Message\RunConsentDriftScanMessage;
use iikiti\Extension\ContentHealth\Service\ConsentDrift\ConsentDriftScannerService;
use iikiti\Extension\ContentHealth\Service\ContentHealthSettings;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class RunConsentDriftScanMessageHandler
{
	public function __construct(
		private SiteRepository $sites,
		private PluginActivationChecker $activationChecker,
		private ConsentDriftScannerService $scanner,
	) {
	}

	public function __invoke(RunConsentDriftScanMessage $message): void
	{
		$site = $this->sites->find($message->siteId, null, null, ['filterBySite' => false, 'filterByPublished' => false]);
		if (!$site instanceof Site) {
			return;
		}
		if (!$this->activationChecker->isActiveForSite(ContentHealthSettings::PLUGIN_SLUG, $site)) {
			return;
		}

		$this->scanner->runForSite($site, $message->triggerType, $message->forceHeadless);
	}
}
