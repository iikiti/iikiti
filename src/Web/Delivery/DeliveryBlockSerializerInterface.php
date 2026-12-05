<?php

declare(strict_types=1);

namespace iikiti\CMS\Web\Delivery;

/**
 * Allows block types (e.g. forms) to customize their read-only Headless Delivery
 * API serialization while stripping sensitive or internal configuration.
 */
interface DeliveryBlockSerializerInterface
{
	/**
	 * @param array<string,mixed> $props
	 *
	 * @return array<string,mixed>
	 */
	public function serializeProps(array $props, ?string $locale): array;
}
