<?php

declare(strict_types=1);

namespace iikiti\CMS\Web\Delivery\Serializer;

use iikiti\CMS\Web\Delivery\Attribute\AsDeliveryBlockSerializer;
use iikiti\CMS\Web\Delivery\DeliveryBlockSerializerInterface;
use iikiti\CMS\Web\Icon\IconResolver;

/**
 * Allowlists `icon` block props and attaches resolved safe icon metadata.
 */
#[AsDeliveryBlockSerializer('icon')]
final readonly class IconDeliveryBlockSerializer implements DeliveryBlockSerializerInterface
{
	public function __construct(
		private ?IconResolver $iconResolver = null,
	) {
	}

	/**
	 * @param array<string,mixed> $props
	 *
	 * @return array<string,mixed>
	 */
	#[\Override]
	public function serializeProps(array $props, ?string $locale): array
	{
		$name = is_string($props['name'] ?? null) ? trim($props['name']) : '';
		$renderer = 'font' === ($props['renderer'] ?? '') ? 'font' : 'svg';

		$result = [
			'name' => $name,
			'renderer' => $renderer,
		];

		if ('' !== $name && null !== $this->iconResolver) {
			$resolved = $this->iconResolver->resolve($name);
			if (is_array($resolved)) {
				$result['icon'] = [
					'set' => $resolved['set']->name(),
					'name' => $resolved['name'],
				];
			}
		}

		return $result;
	}
}
