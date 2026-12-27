<?php

declare(strict_types=1);

namespace iikiti\Extension\Directory\OutboundRegistry;

use iikiti\CMS\OutboundRegistry\OutboundChannelDescriptor;
use iikiti\CMS\OutboundRegistry\OutboundChannelProviderInterface;
use iikiti\Extension\Directory\DirectoryBundle;

final readonly class DirectoryOutboundChannelProvider implements OutboundChannelProviderInterface
{
	public function getPluginSlug(): string
	{
		return DirectoryBundle::PLUGIN_SLUG;
	}

	public function getRegisteredChannels(?int $siteId = null): array
	{
		return [
			new OutboundChannelDescriptor(
				siteId: $siteId ?? 0,
				channelType: OutboundChannelDescriptor::TYPE_EMAIL_NOTIFICATION,
				pluginSlug: DirectoryBundle::PLUGIN_SLUG,
				externalKey: 'directory.submission_received',
				name: 'Directory Submission Confirmation Email',
				scope: 'global',
				enabled: true,
				providerKey: 'smtp',
				targetSummary: 'Submitter confirmation with draft status and optional owner-edit token',
				adminUrl: '/directory',
			),
		];
	}
}
