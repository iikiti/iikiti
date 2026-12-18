<?php

declare(strict_types=1);

namespace iikiti\Extension\EditorialComments\OutboundRegistry;

use iikiti\CMS\OutboundRegistry\OutboundChannelDescriptor;
use iikiti\CMS\OutboundRegistry\OutboundChannelProviderInterface;
use iikiti\CMS\Repository\Object\SiteRepository;
use iikiti\Extension\EditorialComments\EditorialCommentsBundle;
use iikiti\Extension\EditorialComments\Service\EditorialCommentsSettings;

final readonly class EditorialCommentsOutboundChannelProvider implements OutboundChannelProviderInterface
{
	public function __construct(
		private SiteRepository $sites,
		private EditorialCommentsSettings $settings,
	) {
	}

	#[\Override]
	public function getPluginSlug(): string
	{
		return EditorialCommentsBundle::PLUGIN_SLUG;
	}

	#[\Override]
	public function getRegisteredChannels(?int $siteId = null): array
	{
		$siteList = null !== $siteId ?
			array_filter([$this->sites->find($siteId)]) :
			$this->sites->findAll(['filterBySite' => false]);

		$channels = [];
		foreach ($siteList as $site) {
			$sid = $site->getId();
			if (null === $sid) {
				continue;
			}
			$config = $this->settings->forSite($site);
			$channels[] = new OutboundChannelDescriptor(
				siteId: (int) $sid,
				channelType: OutboundChannelDescriptor::TYPE_EMAIL_NOTIFICATION,
				pluginSlug: EditorialCommentsBundle::PLUGIN_SLUG,
				externalKey: 'editorial_comments_mentions_'.(int) $sid,
				name: 'Editorial Comment Mentions & Replies',
				scope: 'local',
				enabled: $config['notify_mentions_email'],
				providerKey: 'smtp',
				targetSummary: 'Mentioned editors & reviewers',
				adminUrl: '#/editorial-comments',
			);
		}

		return $channels;
	}
}
