<?php

declare(strict_types=1);

namespace iikiti\CMS\Web\Delivery\Serializer;

use iikiti\CMS\Web\BlockEditor\Sanitize\RichTextSanitizer;
use iikiti\CMS\Web\Delivery\Attribute\AsDeliveryBlockSerializer;
use iikiti\CMS\Web\Delivery\DeliveryBlockSerializerInterface;

/**
 * Allowlists and sanitizes `text` block props for the Headless Delivery API.
 * Fails closed: requires a non-null RichTextSanitizer.
 */
#[AsDeliveryBlockSerializer('text')]
final readonly class TextDeliveryBlockSerializer implements DeliveryBlockSerializerInterface
{
	public function __construct(
		private RichTextSanitizer $sanitizer,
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
		$raw = $props['content'] ?? '';
		$html = is_string($raw) ? $raw : '';

		return ['content' => '' !== $html ? $this->sanitizer->sanitize($html) : ''];
	}
}
