<?php

declare(strict_types=1);

namespace iikiti\CMS\Web\Delivery\Serializer;

use iikiti\CMS\Web\Delivery\Attribute\AsDeliveryBlockSerializer;
use iikiti\CMS\Web\Delivery\DeliveryBlockSerializerInterface;

/**
 * Allowlists `heading` block props and enforces levels 2..6.
 */
#[AsDeliveryBlockSerializer('heading')]
final readonly class HeadingDeliveryBlockSerializer implements DeliveryBlockSerializerInterface
{
	private const array ALLOWED_LEVELS = ['2', '3', '4', '5', '6'];

	/**
	 * @param array<string,mixed> $props
	 *
	 * @return array<string,mixed>
	 */
	#[\Override]
	public function serializeProps(array $props, ?string $locale): array
	{
		$rawLevel = isset($props['level']) && (is_string($props['level']) || is_int($props['level'])) ?
			(string) $props['level'] :
			'2';
		$level = in_array($rawLevel, self::ALLOWED_LEVELS, true) ? $rawLevel : '2';

		return [
			'text' => is_string($props['text'] ?? null) ? $props['text'] : '',
			'level' => $level,
		];
	}
}
