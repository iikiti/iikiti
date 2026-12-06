<?php

declare(strict_types=1);

namespace iikiti\CMS\Web\Delivery;

use iikiti\CMS\Web\Delivery\Attribute\AsDeliveryBlockSerializer;

/**
 * Allowlists `navigation` block props for the Headless Delivery API.
 */
#[AsDeliveryBlockSerializer('navigation')]
final readonly class NavigationDeliveryBlockSerializer implements DeliveryBlockSerializerInterface
{
	/**
	 * @param array<string,mixed> $props
	 *
	 * @return array<string,mixed>
	 */
	#[\Override]
	public function serializeProps(array $props, ?string $locale): array
	{
		$content = is_array($props['content'] ?? null) ? $props['content'] : $props;
		$orientation = 'vertical' === ($content['orientation'] ?? '') ? 'vertical' : 'horizontal';
		$maxDepth = isset($content['maxDepth']) && is_numeric($content['maxDepth']) ?
			max(1, min(6, (int) $content['maxDepth'])) :
			4;

		return [
			'menuSlug' => is_string($content['menuSlug'] ?? null) ? trim($content['menuSlug']) : '',
			'location' => is_string($content['location'] ?? null) ? trim($content['location']) : '',
			'orientation' => $orientation,
			'maxDepth' => $maxDepth,
			'ariaLabel' => is_string($content['ariaLabel'] ?? null) ? trim($content['ariaLabel']) : '',
			'showIcons' => (bool) ($content['showIcons'] ?? false),
		];
	}
}
