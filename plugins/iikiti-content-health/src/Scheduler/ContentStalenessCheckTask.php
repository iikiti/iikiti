<?php

declare(strict_types=1);

namespace iikiti\Extension\ContentHealth\Scheduler;

use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Repository\Object\SiteRepository;
use iikiti\Extension\ContentHealth\Message\EvaluateStalenessMessage;
use iikiti\Extension\ContentHealth\Service\ContentHealthSettings;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Scheduler\Attribute\AsPeriodicTask;

#[AsPeriodicTask('1 hour', schedule: 'default')]
final readonly class ContentStalenessCheckTask
{
	public function __construct(
		private SiteRepository $sites,
		private PluginActivationChecker $activationChecker,
		private MessageBusInterface $messageBus,
	) {
	}

	public function __invoke(): void
	{
		foreach ($this->sites->findAll() as $site) {
			if (null === $site->getId()) {
				continue;
			}
			if (!$this->activationChecker->isActiveForSite(ContentHealthSettings::PLUGIN_SLUG, $site)) {
				continue;
			}
			$this->messageBus->dispatch(new EvaluateStalenessMessage((int) $site->getId()));
		}
	}
}
