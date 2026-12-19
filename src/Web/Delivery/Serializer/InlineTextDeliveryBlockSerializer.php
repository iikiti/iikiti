<?php

declare(strict_types=1);

namespace iikiti\CMS\Web\Delivery\Serializer;

use iikiti\CMS\Web\BlockEditor\BlockType\CoreBlockTypeProvider;
use iikiti\CMS\Web\Delivery\Attribute\AsDeliveryBlockSerializer;
use iikiti\CMS\Web\Delivery\DeliveryBlockSerializerInterface;

/**
 * Allowlists `inline_text` block props and enforces CoreBlockTypeProvider::INLINE_TAGS.
 */
#[AsDeliveryBlockSerializer('inline_text')]
final readonly class InlineTextDeliveryBlockSerializer implements DeliveryBlockSerializerInterface
{
	/**
	 * @param array<string,mixed> $props
	 *
	 * @return array<string,mixed>
	 */
	#[\Override]
	public function serializeProps(array $props, ?string $locale): array
	{
		$rawTag = is_string($props['tag'] ?? null) ? strtolower(trim($props['tag'])) : 'plain';
		$tag = in_array($rawTag, CoreBlockTypeProvider::INLINE_TAGS, true) ? $rawTag : 'plain';

		return [
			'text' => is_string($props['text'] ?? null) ? $props['text'] : '',
			'tag' => $tag,
		];
	}
}
