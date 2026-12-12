<?php

declare(strict_types=1);

namespace iikiti\Extension\Communications\OutboundRegistry;

use iikiti\CMS\OutboundRegistry\OutboundChannelDescriptor;
use iikiti\CMS\OutboundRegistry\OutboundChannelProviderInterface;
use iikiti\Extension\Communications\Mail\HubEmailSender;
use iikiti\Extension\Communications\Repository\EmailTransportRepository;

final readonly class CommunicationsOutboundChannelProvider implements OutboundChannelProviderInterface
{
	public function __construct(
		private EmailTransportRepository $transportRepository,
	) {
	}

	public function getPluginSlug(): string
	{
		return HubEmailSender::PLUGIN_SLUG;
	}

	public function getRegisteredChannels(?int $siteId = null): array
	{
		$criteria = null !== $siteId ? ['site' => [$siteId, 0]] : [];
		$transports = $this->transportRepository->findBy(
			$criteria,
			['priority' => 'ASC'],
			null,
			null,
			['filterBySite' => false, 'filterByPublished' => false],
		);

		$channels = [];
		foreach ($transports as $transport) {
			$tSiteId = (int) $transport->getSiteId();
			$channels[] = new OutboundChannelDescriptor(
				siteId: $tSiteId,
				channelType: OutboundChannelDescriptor::TYPE_EMAIL_NOTIFICATION,
				pluginSlug: HubEmailSender::PLUGIN_SLUG,
				externalKey: 'transport:'.(string) $transport->getId(),
				name: (string) ($transport->getProperties()->get('name')?->getValue() ?? strtoupper($transport->getProvider()).' Transport #'.$transport->getId()),
				scope: 0 === $tSiteId ? 'global' : 'local',
				enabled: $transport->isEnabled(),
				providerKey: $transport->getProvider(),
				targetSummary: [] !== $transport->getCategories() ? implode(', ', $transport->getCategories()) : 'all',
				adminUrl: '/communications/transports',
			);
		}

		return $channels;
	}
}
