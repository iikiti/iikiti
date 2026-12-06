<?php

declare(strict_types=1);

namespace iikiti\Extension\MarketingAttribution\Service;

use iikiti\CMS\Url\UriHelper;

/**
 * Deterministically classifies captured URL attribution parameters and landing
 * referrer into a consolidated human-readable marketing Source.
 */
final readonly class AttributionSourceClassifier
{
	/** @var list<array{key:string,label:string,category:string}> */
	public const BUILTIN_PARAMETERS = [
		['key' => 'utm_source', 'label' => 'UTM Source', 'category' => 'utm'],
		['key' => 'utm_medium', 'label' => 'UTM Medium', 'category' => 'utm'],
		['key' => 'utm_campaign', 'label' => 'UTM Campaign', 'category' => 'utm'],
		['key' => 'utm_term', 'label' => 'UTM Term', 'category' => 'utm'],
		['key' => 'utm_content', 'label' => 'UTM Content', 'category' => 'utm'],
		['key' => 'utm_id', 'label' => 'UTM ID', 'category' => 'utm'],
		['key' => 'gclid', 'label' => 'Google Click ID (gclid)', 'category' => 'click_id'],
		['key' => 'gbraid', 'label' => 'Google App/Web Click ID (gbraid)', 'category' => 'click_id'],
		['key' => 'wbraid', 'label' => 'Google Web-to-App Click ID (wbraid)', 'category' => 'click_id'],
		['key' => 'fbclid', 'label' => 'Meta Click ID (fbclid)', 'category' => 'click_id'],
		['key' => 'msclkid', 'label' => 'Microsoft Ads Click ID (msclkid)', 'category' => 'click_id'],
		['key' => 'ttclid', 'label' => 'TikTok Click ID (ttclid)', 'category' => 'click_id'],
		['key' => 'li_fat_id', 'label' => 'LinkedIn Click ID (li_fat_id)', 'category' => 'click_id'],
		['key' => 'twclid', 'label' => 'X/Twitter Click ID (twclid)', 'category' => 'click_id'],
		['key' => 'epik', 'label' => 'Pinterest Click ID (epik)', 'category' => 'click_id'],
		['key' => 'yclid', 'label' => 'Yandex Click ID (yclid)', 'category' => 'click_id'],
		['key' => 'mc_cid', 'label' => 'Mailchimp Campaign ID (mc_cid)', 'category' => 'campaign'],
		['key' => 'mc_eid', 'label' => 'Mailchimp Email ID (mc_eid)', 'category' => 'campaign'],
		['key' => 'ref', 'label' => 'Referral Code (ref)', 'category' => 'campaign'],
	];

	/**
	 * @param array<string,string> $params
	 */
	public function classify(array $params, ?string $landingReferrer = null, ?string $siteHost = null): string
	{
		$utmSource = strtolower(trim($params['utm_source'] ?? ''));
		$utmMedium = strtolower(trim($params['utm_medium'] ?? ''));
		$isPaidMedium = in_array($utmMedium, ['cpc', 'ppc', 'paid', 'paid_search', 'paid_social', 'display', 'cpm'], true);

		if ('' !== ($params['gclid'] ?? '') || '' !== ($params['gbraid'] ?? '') || '' !== ($params['wbraid'] ?? '') || ('google' === $utmSource && $isPaidMedium)) {
			return 'Google Ads';
		}
		if ('' !== ($params['msclkid'] ?? '') || (in_array($utmSource, ['bing', 'microsoft'], true) && $isPaidMedium)) {
			return 'Microsoft Ads';
		}
		if ('' !== ($params['fbclid'] ?? '') || (in_array($utmSource, ['facebook', 'fb', 'instagram', 'ig', 'meta'], true) && $isPaidMedium)) {
			return 'Meta Ads';
		}
		if ('' !== ($params['li_fat_id'] ?? '') || ('linkedin' === $utmSource && $isPaidMedium)) {
			return 'LinkedIn Ads';
		}
		if ('' !== ($params['ttclid'] ?? '') || ('tiktok' === $utmSource && $isPaidMedium)) {
			return 'TikTok Ads';
		}
		if ('' !== ($params['twclid'] ?? '') || (in_array($utmSource, ['twitter', 'x'], true) && $isPaidMedium)) {
			return 'X Ads';
		}
		if ('' !== ($params['epik'] ?? '') || ('pinterest' === $utmSource && $isPaidMedium)) {
			return 'Pinterest Ads';
		}
		if ('email' === $utmMedium || '' !== ($params['mc_cid'] ?? '') || '' !== ($params['mc_eid'] ?? '')) {
			return 'Email';
		}

		$refHost = null !== $landingReferrer && '' !== trim($landingReferrer) ?
			UriHelper::extractNormalizedHost($landingReferrer) ?? '' :
			'';
		if ('' !== $refHost && null !== $siteHost && strtolower($siteHost) === $refHost) {
			$refHost = '';
		}

		if ('' !== $refHost) {
			foreach ([
				'google.' => 'Google',
				'yandex.' => 'Yandex',
			] as $prefix => $engine) {
				if (str_starts_with($refHost, $prefix) || str_contains($refHost, '.'.$prefix)) {
					return sprintf('Organic Search (%s)', $engine);
				}
			}
			foreach ([
				'bing.com' => 'Bing',
				'duckduckgo.com' => 'DuckDuckGo',
				'yahoo.com' => 'Yahoo',
				'ecosia.org' => 'Ecosia',
			] as $domain => $engine) {
				if ($refHost === $domain || str_ends_with($refHost, '.'.$domain)) {
					return sprintf('Organic Search (%s)', $engine);
				}
			}
			foreach ([
				'facebook.com' => 'Facebook',
				'instagram.com' => 'Instagram',
				'linkedin.com' => 'LinkedIn',
				't.co' => 'X',
				'twitter.com' => 'X',
				'x.com' => 'X',
				'reddit.com' => 'Reddit',
				'youtube.com' => 'YouTube',
				'tiktok.com' => 'TikTok',
				'pinterest.com' => 'Pinterest',
			] as $domain => $network) {
				if ($refHost === $domain || str_ends_with($refHost, '.'.$domain)) {
					return sprintf('Organic Social (%s)', $network);
				}
			}

			return sprintf('Referral (%s)', $refHost);
		}

		if ('' !== $utmSource) {
			return ucfirst($utmSource);
		}

		return [] === array_filter($params, static fn (string $v): bool => '' !== trim($v)) ? 'Direct' : 'Unknown';
	}
}
