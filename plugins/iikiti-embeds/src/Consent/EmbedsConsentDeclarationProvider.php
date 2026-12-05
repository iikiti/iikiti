<?php

declare(strict_types=1);

namespace iikiti\Extension\Embeds\Consent;

use iikiti\CMS\Consent\ConsentCategory;
use iikiti\CMS\Consent\ConsentDeclarationProviderInterface;
use iikiti\CMS\Consent\ConsentPluginDeclaration;
use iikiti\CMS\Consent\ServiceDeclaration;

final readonly class EmbedsConsentDeclarationProvider implements ConsentDeclarationProviderInterface
{
	public function getPluginSlug(): string
	{
		return 'iikiti-embeds';
	}

	public function getConsentDeclarations(): ConsentPluginDeclaration
	{
		return new ConsentPluginDeclaration(
			pluginSlug: 'iikiti-embeds',
			services: [
				new ServiceDeclaration(
					serviceKey: 'youtube',
					name: 'YouTube',
					category: ConsentCategory::EMBEDDED_MEDIA,
					domains: ['youtube.com', 'www.youtube.com', 'youtu.be', 'www.youtube-nocookie.com'],
					embedPatterns: ['youtube.com/embed/', 'youtube-nocookie.com/embed/'],
					privacyPolicyUrl: 'https://policies.google.com/privacy',
				),
				new ServiceDeclaration(
					serviceKey: 'vimeo',
					name: 'Vimeo',
					category: ConsentCategory::EMBEDDED_MEDIA,
					domains: ['vimeo.com', 'player.vimeo.com'],
					embedPatterns: ['player.vimeo.com/video/'],
					privacyPolicyUrl: 'https://vimeo.com/privacy',
				),
				new ServiceDeclaration(
					serviceKey: 'twitter',
					name: 'X (Twitter)',
					category: ConsentCategory::EMBEDDED_MEDIA,
					domains: ['twitter.com', 'x.com', 'platform.twitter.com', 'publish.twitter.com'],
					privacyPolicyUrl: 'https://x.com/privacy',
				),
				new ServiceDeclaration(
					serviceKey: 'bluesky',
					name: 'Bluesky',
					category: ConsentCategory::EMBEDDED_MEDIA,
					domains: ['bsky.app', 'embed.bsky.app'],
					privacyPolicyUrl: 'https://bsky.social/about/support/privacy-policy',
				),
				new ServiceDeclaration(
					serviceKey: 'reddit',
					name: 'Reddit',
					category: ConsentCategory::EMBEDDED_MEDIA,
					domains: ['reddit.com', 'www.reddit.com', 'embed.reddit.com'],
					privacyPolicyUrl: 'https://www.reddit.com/policies/privacy-policy',
				),
			],
		);
	}
}
