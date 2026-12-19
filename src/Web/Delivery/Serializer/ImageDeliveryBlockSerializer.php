<?php

declare(strict_types=1);

namespace iikiti\CMS\Web\Delivery\Serializer;

use iikiti\CMS\Url\UriHelper;
use iikiti\CMS\Web\Delivery\Attribute\AsDeliveryBlockSerializer;
use iikiti\CMS\Web\Delivery\DeliveryBlockSerializerInterface;

/**
 * Allowlists `image` block props and enforces safe link URL schemes for the
 * Headless Delivery API.
 */
#[AsDeliveryBlockSerializer('image')]
final readonly class ImageDeliveryBlockSerializer implements DeliveryBlockSerializerInterface
{
	private const array ALLOWED_LOADING = ['lazy', 'eager'];
	private const array ALLOWED_PRIORITY = ['auto', 'high', 'low'];

	/**
	 * @param array<string,mixed> $props
	 *
	 * @return array<string,mixed>
	 */
	#[\Override]
	public function serializeProps(array $props, ?string $locale): array
	{
		$rawSource = is_array($props['source'] ?? null) ? $props['source'] : [];
		$sourceType = 'url' === ($rawSource['source'] ?? '') ? 'url' : 'asset';
		$assetId = null;
		if (isset($rawSource['assetId']) && (is_int($rawSource['assetId']) || (is_string($rawSource['assetId']) && ctype_digit($rawSource['assetId'])))) {
			$candidate = (int) $rawSource['assetId'];
			$assetId = $candidate > 0 ? $candidate : null;
		}
		$externalUrl = is_string($rawSource['url'] ?? null) ? self::sanitizeUrl($rawSource['url'], ['http', 'https']) : '';

		$loading = is_string($props['loading'] ?? null) && in_array($props['loading'], self::ALLOWED_LOADING, true) ?
			$props['loading'] :
			'lazy';
		$priority = is_string($props['fetchpriority'] ?? null) && in_array($props['fetchpriority'], self::ALLOWED_PRIORITY, true) ?
			$props['fetchpriority'] :
			'auto';

		$link = is_string($props['link'] ?? null) ? self::sanitizeUrl($props['link'], ['http', 'https', 'mailto', 'tel']) : '';

		return [
			'source' => [
				'source' => $sourceType,
				'assetId' => $assetId,
				'url' => $externalUrl,
			],
			'alt' => is_string($props['alt'] ?? null) ? $props['alt'] : '',
			'decorative' => (bool) ($props['decorative'] ?? false),
			'caption' => is_string($props['caption'] ?? null) ? $props['caption'] : '',
			'link' => $link,
			'sizes' => is_string($props['sizes'] ?? null) && '' !== trim($props['sizes']) ? trim($props['sizes']) : '100vw',
			'loading' => $loading,
			'fetchpriority' => $priority,
		];
	}

	/** @param list<string> $allowedSchemes */
	private static function sanitizeUrl(string $url, array $allowedSchemes): string
	{
		$trimmed = trim($url);
		if ('' === $trimmed || 1 === preg_match('/[\x00-\x1f\x7f\\\\]/', $trimmed)) {
			return '';
		}
		if (str_starts_with($trimmed, '/') && !str_starts_with($trimmed, '//')) {
			return $trimmed;
		}
		if (str_starts_with($trimmed, '#')) {
			return $trimmed;
		}
		$sanitized = UriHelper::sanitizeWebUrl($trimmed, $allowedSchemes);

		return $sanitized ?? '';
	}
}
