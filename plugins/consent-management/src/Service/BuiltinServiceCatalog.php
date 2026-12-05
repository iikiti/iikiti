<?php

declare(strict_types=1);

namespace iikiti\Extension\ConsentManagement\Service;

use iikiti\CMS\Consent\ConsentCategory;

/**
 * Curated built-in catalog of common third-party services for blocking,
 * CSP alignment, and leak detection.
 */
final class BuiltinServiceCatalog
{
	/**
	 * @return list<array<string,mixed>>
	 */
	public static function all(): array
	{
		return [
			[
				'serviceKey' => 'ga4',
				'name' => 'Google Analytics 4',
				'category' => ConsentCategory::ANALYTICS,
				'iabVendorId' => 755,
				'iabPurposeIds' => [1, 7, 8, 9, 10],
				'domains' => ['www.googletagmanager.com', 'www.google-analytics.com', 'region1.google-analytics.com'],
				'cookies' => [
					['namePattern' => '_ga', 'duration' => '2y', 'purpose' => 'Analytics visitor identifier'],
					['namePattern' => '_ga_*', 'duration' => '2y', 'purpose' => 'Analytics session state'],
					['namePattern' => '_gid', 'duration' => '24h', 'purpose' => 'Analytics session identifier'],
				],
				'privacyPolicyUrl' => 'https://policies.google.com/privacy',
				'blockingMode' => 'all',
			],
			[
				'serviceKey' => 'google_ads',
				'name' => 'Google Ads',
				'category' => ConsentCategory::MARKETING,
				'iabVendorId' => 755,
				'iabPurposeIds' => [1, 2, 3, 4, 7],
				'domains' => ['googleads.g.doubleclick.net', 'www.googleadservices.com', 'pagead2.googlesyndication.com'],
				'cookies' => [
					['namePattern' => '_gcl_*', 'duration' => '90d', 'purpose' => 'Ad click attribution'],
					['namePattern' => 'IDE', 'duration' => '13m', 'purpose' => 'Ad measurement & personalization'],
				],
				'privacyPolicyUrl' => 'https://policies.google.com/privacy',
				'blockingMode' => 'all',
			],
			[
				'serviceKey' => 'meta_pixel',
				'name' => 'Meta Pixel',
				'category' => ConsentCategory::MARKETING,
				'iabVendorId' => null,
				'iabPurposeIds' => [1, 3, 4, 7],
				'domains' => ['connect.facebook.net', 'www.facebook.com'],
				'cookies' => [
					['namePattern' => '_fbp', 'duration' => '90d', 'purpose' => 'Browser identifier for Meta Ads'],
					['namePattern' => '_fbc', 'duration' => '90d', 'purpose' => 'Click identifier for Meta Ads'],
				],
				'privacyPolicyUrl' => 'https://www.facebook.com/privacy/policy/',
				'blockingMode' => 'all',
			],
			[
				'serviceKey' => 'youtube',
				'name' => 'YouTube',
				'category' => ConsentCategory::EMBEDDED_MEDIA,
				'iabVendorId' => 755,
				'iabPurposeIds' => [1, 3, 4],
				'domains' => ['youtube.com', 'www.youtube.com', 'youtu.be', 'www.youtube-nocookie.com'],
				'embedPatterns' => ['youtube.com/embed/', 'youtube-nocookie.com/embed/'],
				'cookies' => [
					['namePattern' => 'VISITOR_INFO1_LIVE', 'duration' => '6m', 'purpose' => 'YouTube bandwidth/preferences'],
					['namePattern' => 'YSC', 'duration' => 'session', 'purpose' => 'YouTube session'],
				],
				'privacyPolicyUrl' => 'https://policies.google.com/privacy',
				'blockingMode' => 'iframe',
			],
			[
				'serviceKey' => 'vimeo',
				'name' => 'Vimeo',
				'category' => ConsentCategory::EMBEDDED_MEDIA,
				'iabVendorId' => null,
				'iabPurposeIds' => [1],
				'domains' => ['vimeo.com', 'player.vimeo.com'],
				'embedPatterns' => ['player.vimeo.com/video/'],
				'cookies' => [
					['namePattern' => 'vuid', 'duration' => '2y', 'purpose' => 'Vimeo player analytics'],
				],
				'privacyPolicyUrl' => 'https://vimeo.com/privacy',
				'blockingMode' => 'iframe',
			],
			[
				'serviceKey' => 'twitter',
				'name' => 'X (Twitter)',
				'category' => ConsentCategory::EMBEDDED_MEDIA,
				'iabVendorId' => null,
				'iabPurposeIds' => [1],
				'domains' => ['platform.twitter.com', 'publish.twitter.com', 'twitter.com', 'x.com'],
				'cookies' => [],
				'privacyPolicyUrl' => 'https://x.com/privacy',
				'blockingMode' => 'all',
			],
			[
				'serviceKey' => 'bluesky',
				'name' => 'Bluesky',
				'category' => ConsentCategory::EMBEDDED_MEDIA,
				'iabVendorId' => null,
				'iabPurposeIds' => [],
				'domains' => ['embed.bsky.app', 'bsky.app'],
				'cookies' => [],
				'privacyPolicyUrl' => 'https://bsky.social/about/support/privacy-policy',
				'blockingMode' => 'all',
			],
			[
				'serviceKey' => 'reddit',
				'name' => 'Reddit',
				'category' => ConsentCategory::EMBEDDED_MEDIA,
				'iabVendorId' => null,
				'iabPurposeIds' => [],
				'domains' => ['embed.reddit.com', 'www.reddit.com', 'www.redditstatic.com'],
				'cookies' => [],
				'privacyPolicyUrl' => 'https://www.reddit.com/policies/privacy-policy',
				'blockingMode' => 'all',
			],
			[
				'serviceKey' => 'google_maps',
				'name' => 'Google Maps',
				'category' => ConsentCategory::EMBEDDED_MEDIA,
				'iabVendorId' => 755,
				'iabPurposeIds' => [1],
				'domains' => ['maps.google.com', 'maps.googleapis.com'],
				'embedPatterns' => ['www.google.com/maps/embed'],
				'cookies' => [],
				'privacyPolicyUrl' => 'https://policies.google.com/privacy',
				'blockingMode' => 'iframe',
			],
			[
				'serviceKey' => 'spotify',
				'name' => 'Spotify',
				'category' => ConsentCategory::EMBEDDED_MEDIA,
				'iabVendorId' => null,
				'iabPurposeIds' => [1],
				'domains' => ['open.spotify.com'],
				'cookies' => [],
				'privacyPolicyUrl' => 'https://www.spotify.com/legal/privacy-policy/',
				'blockingMode' => 'iframe',
			],
		];
	}
}
